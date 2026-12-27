$ErrorActionPreference = 'Stop'
$serviceDir = $PSScriptRoot
$logPath = Join-Path $serviceDir 'bridge.log'

function Write-BridgeLog {
    param([Parameter(Mandatory = $true)][string]$Message)
    $line = '[{0}] {1}{2}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss zzz'), $Message, [Environment]::NewLine
    [System.IO.File]::AppendAllText($logPath, $line)
}

function Test-BridgePortInUse {
    $client = New-Object System.Net.Sockets.TcpClient
    $connect = $null
    try {
        $connect = $client.BeginConnect('127.0.0.1', 3210, $null, $null)
        if (-not $connect.AsyncWaitHandle.WaitOne(1000)) {
            return $false
        }
        $client.EndConnect($connect)
        return $true
    } catch [System.Net.Sockets.SocketException] {
        return $false
    } finally {
        if ($connect -and $connect.AsyncWaitHandle) {
            $connect.AsyncWaitHandle.Close()
        }
        $client.Close()
    }
}

try {
    Write-BridgeLog 'Startup supervisor entered.'
    $nodePath = Join-Path $env:ProgramFiles 'nodejs\node.exe'
    if (-not (Test-Path -LiteralPath $nodePath) -and ${env:ProgramFiles(x86)}) {
        $nodePath = Join-Path ${env:ProgramFiles(x86)} 'nodejs\node.exe'
    }
    if (-not (Test-Path -LiteralPath $nodePath)) {
        throw 'System-wide Node.js 22.18 or later was not found.'
    }

    $tokenPath = Join-Path $serviceDir '.token'
    $token = [System.IO.File]::ReadAllText($tokenPath).Trim()
    if ($token -notmatch '^[a-fA-F0-9]{64}$') {
        throw 'The private bridge token is missing or invalid.'
    }
    $token = $null

    $serverPath = Join-Path $serviceDir 'server.mjs'
    if (-not (Test-Path -LiteralPath $serverPath -PathType Leaf)) {
        throw 'The private bridge server file is missing.'
    }

    $env:WA_BRIDGE_DIR = $serviceDir
    $env:WA_BRIDGE_PORT = '3210'
    $env:NODE_ENV = 'production'
    Set-Location -LiteralPath $serviceDir
    Write-BridgeLog "Supervisor ready. Node path: $nodePath; working directory: $serviceDir."

    $restartDelay = 5
    $waitingForPort = $false
    while ($true) {
        if (Test-BridgePortInUse) {
            if (-not $waitingForPort) {
                Write-BridgeLog 'Port 3210 is already occupied. Waiting instead of starting a second bridge process.'
                $waitingForPort = $true
            }
            Start-Sleep -Seconds 5
            continue
        }

        if ($waitingForPort) {
            Write-BridgeLog 'Port 3210 is free; starting the managed bridge.'
            $waitingForPort = $false
        }

        Write-BridgeLog "Launching Node bridge. Retry delay after exit: $restartDelay seconds."
        $nodeExitCode = 1
        $previousErrorActionPreference = $ErrorActionPreference
        try {
            $ErrorActionPreference = 'Continue'
            & $nodePath $serverPath *>> $logPath
            $nodeExitCode = $LASTEXITCODE
        } catch {
            Write-BridgeLog "Node launch error: $($_.Exception.Message)"
        } finally {
            $ErrorActionPreference = $previousErrorActionPreference
        }

        Write-BridgeLog "Node bridge exited with code $nodeExitCode. Restarting after $restartDelay seconds."
        Start-Sleep -Seconds $restartDelay
        $restartDelay = [Math]::Min(60, $restartDelay * 2)
    }
} catch {
    try {
        Write-BridgeLog "Startup supervisor failed: $($_.Exception.Message)"
    } catch {
        [Console]::Error.WriteLine("WhatsApp bridge supervisor failed: $($_.Exception.Message)")
    }
    exit 1
}
