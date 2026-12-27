param(
    [Parameter(Mandatory = $true)]
    [string]$AppRoot
)

$ErrorActionPreference = 'Stop'
$taskName = 'ISP Billing WhatsApp Bridge'
if ([string]::IsNullOrWhiteSpace($AppRoot)) {
    throw 'The application root path was not provided.'
}
if ($AppRoot.Contains('"')) {
    throw 'The application root path contains an invalid quote character.'
}
$appRootPath = [System.IO.Path]::GetFullPath($AppRoot)
if (-not (Test-Path -LiteralPath $appRootPath -PathType Container)) {
    throw "The application root directory does not exist: $appRootPath"
}
$appRootPath = (Get-Item -LiteralPath $appRootPath).FullName
$privateParent = Split-Path -Parent (Split-Path -Parent $appRootPath)
$serviceDir = Join-Path $privateParent 'wa-service'
$templateDir = Join-Path $appRootPath 'wa-bridge'

$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$userName = $identity.Name
$principal = New-Object Security.Principal.WindowsPrincipal($identity)
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Run setup_whatsapp_bridge.bat once using right-click > Run as administrator.'
}

$nodePath = Join-Path $env:ProgramFiles 'nodejs\node.exe'
if (-not (Test-Path -LiteralPath $nodePath) -and ${env:ProgramFiles(x86)}) {
    $nodePath = Join-Path ${env:ProgramFiles(x86)} 'nodejs\node.exe'
}
if (-not (Test-Path -LiteralPath $nodePath)) {
    throw 'System-wide Node.js 22.18 or later is required. Install the Node.js LTS release for all users, then double-click this setup again.'
}
$nodeVersionText = (& $nodePath --version 2>$null | Select-Object -First 1)
if ($nodeVersionText -notmatch '^v(\d+)\.(\d+)\.(\d+)$') {
    throw 'The installed Node.js version could not be verified.'
}
$nodeVersion = [version]("$($Matches[1]).$($Matches[2]).$($Matches[3])")
if ($nodeVersion -lt [version]'22.18.0') {
    throw 'Node.js 22.18 or later is required by the WhatsApp bridge dependencies and durable SQLite session store.'
}

$npmPath = Join-Path (Split-Path -Parent $nodePath) 'npm.cmd'
if (-not (Test-Path -LiteralPath $npmPath)) {
    throw 'npm.cmd was not found beside Node.js. Repair the system-wide Node.js installation.'
}
if (-not (Test-Path -LiteralPath $templateDir)) {
    throw 'The bundled WhatsApp bridge source folder is missing.'
}

$apacheAccounts = @()
$apacheServices = Get-CimInstance Win32_Service -ErrorAction SilentlyContinue |
    Where-Object { $_.PathName -match '(?i)httpd\.exe' }
foreach ($apacheService in $apacheServices) {
    $apacheAccount = [string]$apacheService.StartName
    if ($apacheAccount -and $apacheAccount -notin @('LocalSystem', 'NT AUTHORITY\SYSTEM')) {
        $apacheAccounts += $apacheAccount
    }
}
$apacheProcesses = Get-CimInstance Win32_Process -Filter "Name = 'httpd.exe'" -ErrorAction SilentlyContinue
foreach ($apacheProcess in $apacheProcesses) {
    $processOwner = Invoke-CimMethod -InputObject $apacheProcess -MethodName GetOwner
    if ($processOwner.ReturnValue -ne 0 -or -not $processOwner.User) {
        throw "Could not determine the Windows account running Apache (PID $($apacheProcess.ProcessId))."
    }
    $apacheAccount = if ($processOwner.Domain) { "$($processOwner.Domain)\$($processOwner.User)" } else { [string]$processOwner.User }
    if ($apacheAccount -notin @('LocalSystem', 'NT AUTHORITY\SYSTEM')) {
        $apacheAccounts += $apacheAccount
    }
}
$apacheAccounts = @($apacheAccounts | Sort-Object -Unique)

function Invoke-BridgeCommand {
    param(
        [Parameter(Mandatory = $true)]
        [string]$FilePath,
        [Parameter(Mandatory = $true)]
        [string[]]$Arguments
    )

    $previousErrorActionPreference = $ErrorActionPreference
    try {
        $ErrorActionPreference = 'Continue'
        $output = & $FilePath @Arguments 2>&1
        $exitCode = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previousErrorActionPreference
    }

    [pscustomobject]@{
        ExitCode = $exitCode
        Output = ($output -join ' ')
    }
}

New-Item -ItemType Directory -Path $serviceDir -Force | Out-Null
$directoryAcl = Invoke-BridgeCommand -FilePath 'icacls.exe' -Arguments @(
    $serviceDir, '/inheritance:r', '/grant:r',
    "${userName}:(OI)(CI)F", 'NT AUTHORITY\SYSTEM:(OI)(CI)F'
)
if ($directoryAcl.ExitCode -ne 0) {
    throw "Could not restrict permissions on the private bridge directory. $($directoryAcl.Output)"
}
New-Item -ItemType Directory -Path (Join-Path $serviceDir 'accounts') -Force | Out-Null

foreach ($fileName in @('server.mjs', 'package.json', 'package-lock.json', 'start.ps1')) {
    $destination = Join-Path $serviceDir $fileName
    if (Test-Path -LiteralPath $destination -PathType Leaf) {
        $fileAcl = Invoke-BridgeCommand -FilePath 'icacls.exe' -Arguments @(
            $destination, '/grant:r', "${userName}:F", 'NT AUTHORITY\SYSTEM:F'
        )
        if ($fileAcl.ExitCode -ne 0) {
            $takeOwnership = Invoke-BridgeCommand -FilePath 'takeown.exe' -Arguments @(
                '/F', $destination, '/A'
            )
            if ($takeOwnership.ExitCode -ne 0) {
                throw "Could not take ownership of the existing bridge file '$destination'. $($takeOwnership.Output)"
            }
            $fileAcl = Invoke-BridgeCommand -FilePath 'icacls.exe' -Arguments @(
                $destination, '/grant:r', "${userName}:F", 'NT AUTHORITY\SYSTEM:F'
            )
            if ($fileAcl.ExitCode -ne 0) {
                throw "Could not grant private bridge file permissions for '$destination'. $($fileAcl.Output)"
            }
        }
    }
    Copy-Item -LiteralPath (Join-Path $templateDir $fileName) -Destination $serviceDir -Force
}

$tokenPath = Join-Path $serviceDir '.token'
if (Test-Path -LiteralPath $tokenPath) {
    $tokenAcl = Invoke-BridgeCommand -FilePath 'icacls.exe' -Arguments @(
        $tokenPath, '/grant:r', "${userName}:F", 'NT AUTHORITY\SYSTEM:F'
    )
    if ($tokenAcl.ExitCode -ne 0) {
        $takeOwnership = Invoke-BridgeCommand -FilePath 'takeown.exe' -Arguments @(
            '/F', $tokenPath, '/A'
        )
        if ($takeOwnership.ExitCode -ne 0) {
            throw "Could not take ownership of the existing private bridge token. $($takeOwnership.Output)"
        }
        $tokenAcl = Invoke-BridgeCommand -FilePath 'icacls.exe' -Arguments @(
            $tokenPath, '/grant:r', "${userName}:F", 'NT AUTHORITY\SYSTEM:F'
        )
        if ($tokenAcl.ExitCode -ne 0) {
            throw "Could not grant private bridge token access to the setup account. $($tokenAcl.Output)"
        }
    }
    $existingToken = (Get-Content -LiteralPath $tokenPath -Raw).Trim()
    if ($existingToken -notmatch '^[a-fA-F0-9]{64}$') {
        throw 'The existing private WhatsApp bridge token is invalid; it was not overwritten.'
    }
} else {
    $random = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    $bytes = New-Object byte[] 32
    $random.GetBytes($bytes)
    $token = [System.BitConverter]::ToString($bytes).Replace('-', '').ToLowerInvariant()
    $random.Dispose()
    [System.IO.File]::WriteAllText($tokenPath, $token, [System.Text.Encoding]::ASCII)
    $token = $null
}

$apacheAccountErrors = @()
foreach ($apacheAccount in $apacheAccounts) {
    $directoryGrant = Invoke-BridgeCommand -FilePath 'icacls.exe' -Arguments @(
        $serviceDir, '/grant', "${apacheAccount}:(RX)"
    )
    if ($directoryGrant.ExitCode -ne 0) {
        $apacheAccountErrors += "$apacheAccount (directory): $($directoryGrant.Output)"
        continue
    }
    $tokenGrant = Invoke-BridgeCommand -FilePath 'icacls.exe' -Arguments @(
        $tokenPath, '/grant', "${apacheAccount}:R"
    )
    if ($tokenGrant.ExitCode -ne 0) {
        $apacheAccountErrors += "$apacheAccount (token): $($tokenGrant.Output)"
    }
}
if ($apacheAccountErrors.Count -gt 0) {
    throw "Could not grant Apache's Windows account read access to the private bridge token. $($apacheAccountErrors -join ' ')"
}

$nodeModulesDir = Join-Path $serviceDir 'node_modules'
if (Test-Path -LiteralPath $nodeModulesDir -PathType Container) {
    $nodeModulesAcl = Invoke-BridgeCommand -FilePath 'icacls.exe' -Arguments @(
        $nodeModulesDir, '/inheritance:e', '/grant:r',
        "${userName}:(OI)(CI)F", 'NT AUTHORITY\SYSTEM:(OI)(CI)F', '/T'
    )
    if ($nodeModulesAcl.ExitCode -ne 0) {
        $takeOwnership = Invoke-BridgeCommand -FilePath 'takeown.exe' -Arguments @(
            '/F', $nodeModulesDir, '/R', '/A', '/D', 'Y'
        )
        if ($takeOwnership.ExitCode -ne 0) {
            throw "Could not repair ownership of the private Node.js dependencies. $($takeOwnership.Output)"
        }
        $nodeModulesAcl = Invoke-BridgeCommand -FilePath 'icacls.exe' -Arguments @(
            $nodeModulesDir, '/inheritance:e', '/grant:r',
            "${userName}:(OI)(CI)F", 'NT AUTHORITY\SYSTEM:(OI)(CI)F', '/T'
        )
        if ($nodeModulesAcl.ExitCode -ne 0) {
            throw "Could not grant setup and bridge access to the private Node.js dependencies. $($nodeModulesAcl.Output)"
        }
    }
}

Push-Location -LiteralPath $serviceDir
try {
    $dependencyCheck = Invoke-BridgeCommand -FilePath $nodePath -Arguments @(
        '-e', "import('baileys').then(()=>process.exit(0)).catch(()=>process.exit(1))"
    )
    if ($dependencyCheck.ExitCode -eq 0) {
        Write-Host 'Bridge dependencies load successfully; existing installed files were preserved.'
    } else {
        & $npmPath install --omit=dev --no-audit --no-fund
        if ($LASTEXITCODE -ne 0) {
            throw "Bridge dependencies could not be installed. Check Node.js/npm and outbound HTTPS access. $($dependencyCheck.Output)"
        }
    }
} finally {
    Pop-Location
}

$startScript = Join-Path $serviceDir 'start.ps1'
$powershellPath = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
$action = New-ScheduledTaskAction `
    -Execute $powershellPath `
    -Argument "-NoLogo -NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -File `"$startScript`"" `
    -WorkingDirectory $serviceDir
$trigger = New-ScheduledTaskTrigger -AtStartup
$settings = New-ScheduledTaskSettingsSet `
    -ExecutionTimeLimit ([TimeSpan]::Zero) `
    -RestartCount 999 `
    -RestartInterval (New-TimeSpan -Minutes 1) `
    -MultipleInstances IgnoreNew `
    -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries `
    -StartWhenAvailable
$taskPrincipal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
$task = New-ScheduledTask -Action $action -Trigger $trigger -Settings $settings -Principal $taskPrincipal
Register-ScheduledTask -TaskName $taskName -InputObject $task -Force | Out-Null
Start-ScheduledTask -TaskName $taskName

$registeredTask = Get-ScheduledTask -TaskName $taskName -ErrorAction Stop
$registeredAction = $registeredTask.Actions | Select-Object -First 1
if ($registeredTask.Principal.UserId -notin @('SYSTEM', 'NT AUTHORITY\SYSTEM') -or
    $registeredAction.Execute -ne $powershellPath -or
    $registeredAction.WorkingDirectory.TrimEnd('\') -ne $serviceDir.TrimEnd('\') -or
    $registeredAction.Arguments -notmatch [regex]::Escape($startScript) -or
    $registeredAction.Arguments -notmatch '-WindowStyle Hidden') {
    throw "The scheduled task '$taskName' was registered with an unexpected action or execution account."
}

$healthy = $false
$taskState = 'Unknown'
for ($attempt = 0; $attempt -lt 30; $attempt++) {
    try {
        $taskState = (Get-ScheduledTask -TaskName $taskName -ErrorAction Stop).State
        $headers = @{ Authorization = 'Bearer ' + (Get-Content -LiteralPath $tokenPath -Raw).Trim() }
        $status = Invoke-RestMethod -Uri 'http://127.0.0.1:3210/health' -Headers $headers -TimeoutSec 2
        if ($taskState -eq 'Running' -and $status -and $status.state -eq 'ready') {
            $healthy = $true
            break
        }
    } catch {
        Start-Sleep -Seconds 1
    }
}
if (-not $healthy) {
    throw "The scheduled task state is '$taskState' and the bridge did not become healthy. Check Task Scheduler '$taskName' and the private bridge log."
}

Write-Host 'WhatsApp bridge is installed and running as a Windows startup task.'
Write-Host 'The bridge token was provisioned privately; it is not displayed or sent to the browser.'
Write-Host 'Open Settings > Connect WhatsApp to scan the QR code.'
