<?php
require __DIR__ . '/lib.php';
require_login();
require_admin();
check_csrf();

$id = (int)get('id', '0');
$isEdit = $id > 0;
$d = [
    'id' => 0,
    'code' => '',
    'name' => '',
    'username' => '',
    'email' => '',
    'cnic' => '',
    'phone' => '',
    'area' => '',
    'status' => 'active',
    'portal_enabled' => 0,
    'cnic_front_image' => '',
    'cnic_back_image' => '',
];

if ($isEdit) {
    $existing = one("SELECT * FROM dealers WHERE id = ?", [$id]);
    if (!$existing) {
        flash('Dealer not found.', 'error');
        redirect('dealers.php');
    }
    $d = array_merge($d, $existing);
}

// Handle Form Submission (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    once_check($isEdit ? "dealer_form.php?id={$id}" : 'dealer_form.php');

    $name = trim(post('name'));
    $portalEnabled = post('portal_enabled') === '1' ? 1 : 0;
    $username = $portalEnabled ? strtolower(trim(post('username'))) : (string)($d['username'] ?? '');
    $email = $portalEnabled ? strtolower(trim(post('email'))) : (string)($d['email'] ?? '');
    $password = $portalEnabled ? (string)($_POST['password'] ?? '') : '';
    $confirmPassword = $portalEnabled ? (string)($_POST['confirm_password'] ?? '') : '';
    $cnic = trim(post('cnic'));
    $phone = trim(post('phone'));
    $area = trim(post('area'));
    $status = in_array(post('status'), ['active', 'inactive'], true) ? post('status') : 'active';
    $needsPortalPassword = !$isEdit
        || (strncmp((string)($d['username'] ?? ''), 'disabled_', 9) === 0);

    $errors = [];

    if ($name === '') {
        $errors[] = 'Dealer name is required.';
    }

    if ($portalEnabled) {
        if ($username === '') {
            $errors[] = 'Login username is required.';
        } elseif (!preg_match('/^[a-zA-Z0-9_.-]{3,30}$/', $username)) {
            $errors[] = 'Username must be 3-30 alphanumeric characters (no spaces).';
        } else {
            $dupDealer = one("SELECT id, name FROM dealers WHERE username = ? AND id <> ?", [$username, $id]);
            $dupUser = one("SELECT id, username FROM users WHERE username = ?", [$username]);
            if ($dupDealer || $dupUser) {
                $errors[] = "Username '{$username}' is already taken by another account.";
            }
        }

        if (!valid_user_email($email)) {
            $errors[] = 'Enter a valid recovery email address.';
        } elseif (one("SELECT id FROM dealers WHERE email = ? AND id <> ?", [$email, $id]) ||
                  one("SELECT id FROM users WHERE email = ?", [$email])) {
            $errors[] = 'This email address is already assigned to another account.';
        }
    }

    if ($portalEnabled) {
        if ($needsPortalPassword && $password === '') {
            $errors[] = 'Password is required to enable dealer portal access.';
        } elseif ($password !== '' && strlen($password) < 6) {
            $errors[] = 'Password must be at least 6 characters.';
        }
        if (($password !== '' || $needsPortalPassword) && $password !== $confirmPassword) {
            $errors[] = 'Passwords do not match.';
        }
    }

    // CNIC validation
    if ($cnic === '') {
        $errors[] = 'CNIC number is required.';
    } else {
        $digits = normalize_pakistan_cnic($cnic);
        if ($digits === '') {
            $errors[] = 'CNIC must contain exactly 13 digits (e.g. 22331-2233449-3).';
        } else {
            $cnic = substr($digits, 0, 5) . '-' . substr($digits, 5, 7) . '-' . substr($digits, 12, 1);
            $dupCnic = one("SELECT id, name FROM dealers WHERE REPLACE(REPLACE(cnic, '-', ''), ' ', '') = ? AND id <> ?", [$digits, $id]);
            if ($dupCnic) {
                $errors[] = "CNIC '{$cnic}' is already registered for dealer '{$dupCnic['name']}'.";
            }
        }
    }

    // Phone validation
    $cleanPhone = normalize_pakistan_mobile($phone);
    if ($cleanPhone === '') $errors[] = 'Contact number must be an 11-digit Pakistani mobile (e.g. 0311-1332222).';
    else $phone = $cleanPhone;

    // Handle File Uploads (CNIC Front and Back)
    $uploadDir = __DIR__ . '/uploads/dealers';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0755, true);
    }

    $frontImagePath = $d['cnic_front_image'];
    $backImagePath = $d['cnic_back_image'];

    // Check if user requested removal of existing image
    if (post('remove_front_image')) {
        $frontImagePath = null;
    }
    if (post('remove_back_image')) {
        $backImagePath = null;
    }

    // Upload helper
    $handleUpload = function($fileKey, &$targetPath, $prefix) use ($uploadDir, &$errors) {
        if (isset($_FILES[$fileKey]) && $_FILES[$fileKey]['error'] === UPLOAD_ERR_OK) {
            $tmp = $_FILES[$fileKey]['tmp_name'];
            $origName = $_FILES[$fileKey]['name'];
            $size = $_FILES[$fileKey]['size'];

            if ($size > 5 * 1024 * 1024) {
                $errors[] = "Uploaded image for {$fileKey} exceeds 5MB limit.";
                return;
            }

            $info = @getimagesize($tmp);
            if ($info === false) {
                $errors[] = "Uploaded file for {$fileKey} is not a valid image.";
                return;
            }

            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $ext = 'jpg';
            }

            $newName = $prefix . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
            $dest = $uploadDir . '/' . $newName;

            if (move_uploaded_file($tmp, $dest)) {
                $targetPath = 'uploads/dealers/' . $newName;
            } else {
                $errors[] = "Failed to save uploaded file for {$fileKey}.";
            }
        }
    };

    $handleUpload('cnic_front_file', $frontImagePath, 'cnic_front');
    $handleUpload('cnic_back_file', $backImagePath, 'cnic_back');

    if (!empty($errors)) {
        foreach ($errors as $err) {
            flash($err, 'error');
        }
        $d = [
            'id' => $id,
            'name' => $name,
            'username' => $username,
            'email' => $email,
            'cnic' => $cnic,
            'phone' => $phone,
            'area' => $area,
            'status' => $status,
            'portal_enabled' => $portalEnabled,
            'cnic_front_image' => $frontImagePath,
            'cnic_back_image' => $backImagePath,
        ];
        $GLOBALS['__once'] = null;
    } else {
        if ($isEdit) {
            if (!$portalEnabled) {
                q("UPDATE dealers SET name=?, cnic=?, phone=?, area=?, cnic_front_image=?, cnic_back_image=?, status=?, portal_enabled=? WHERE id=?",
                  [$name, $cnic, $phone, $area, $frontImagePath, $backImagePath, $status, $portalEnabled, $id]);
            } elseif ($password !== '') {
                $passHash = password_hash($password, PASSWORD_DEFAULT);
                q("UPDATE dealers SET name=?, username=?, email=?, password_hash=?, cnic=?, phone=?, area=?, cnic_front_image=?, cnic_back_image=?, status=?, portal_enabled=? WHERE id=?",
                  [$name, $username, $email, $passHash, $cnic, $phone, $area, $frontImagePath, $backImagePath, $status, $portalEnabled, $id]);
            } else {
                q("UPDATE dealers SET name=?, username=?, email=?, cnic=?, phone=?, area=?, cnic_front_image=?, cnic_back_image=?, status=?, portal_enabled=? WHERE id=?",
                  [$name, $username, $email, $cnic, $phone, $area, $frontImagePath, $backImagePath, $status, $portalEnabled, $id]);
            }
            flash("Dealer '{$name}' updated successfully.", 'success');
            redirect("dealer_view.php?id={$id}");
        } else {
            // Generate next sequential DLR code
            $nextNum = ((int)val("SELECT MAX(id) FROM dealers")) + 1;
            $code = 'DLR-' . str_pad((string)$nextNum, 3, '0', STR_PAD_LEFT);
            // Ensure unique code
            while (one("SELECT 1 FROM dealers WHERE code = ?", [$code])) {
                $nextNum++;
                $code = 'DLR-' . str_pad((string)$nextNum, 3, '0', STR_PAD_LEFT);
            }

            if ($portalEnabled) {
                $passHash = password_hash($password, PASSWORD_DEFAULT);
            } else {
                do {
                    $username = 'disabled_' . bin2hex(random_bytes(8));
                } while (one("SELECT id FROM dealers WHERE username = ?", [$username])
                    || one("SELECT id FROM users WHERE username = ?", [$username]));
                $email = null;
                $passHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
            }
            q("INSERT INTO dealers (code, name, username, email, password_hash, cnic, phone, area, cnic_front_image, cnic_back_image, status, portal_enabled) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
              [$code, $name, $username, $email, $passHash, $cnic, $phone, $area, $frontImagePath, $backImagePath, $status, $portalEnabled]);
            $newId = (int)db()->lastInsertId();

            flash("Dealer '{$name}' registered successfully.", 'success');
            redirect("dealer_rates.php?dealer_id={$newId}");
        }
    }
}

$portalEnabledView = !empty($d['portal_enabled']);
$needsPortalPasswordView = $needsPortalPassword
    ?? (!$isEdit || strncmp((string)($d['username'] ?? ''), 'disabled_', 9) === 0);
$portalUsernameView = strncmp((string)($d['username'] ?? ''), 'disabled_', 9) === 0 ? '' : (string)($d['username'] ?? '');

page_header($isEdit ? 'Edit Dealer' : 'Add New Dealer', 'dealers', 'dealers.php');
?>

<div class="page-head hide-mobile">
  <div>
    <h1><?= $isEdit ? 'Edit Dealer: ' . e($d['name']) : 'Add New Dealer' ?></h1>
    <p class="sub">Configure dealer credentials, identity details and verification documents.</p>
  </div>
  <a class="btn" href="dealers.php"><?= icon('back') ?> Back to Dealers</a>
</div>

<form id="dealerForm" method="post" enctype="multipart/form-data" class="card pad" style="max-width:880px;margin:0 auto">
  <?= csrf_field() ?>
  <?= once_field() ?>

  <!-- Portal access is selected first so credentials are only shown when needed. -->
  <div class="form-section" style="margin-top:0;padding-top:0;border-top:0">
    <h3 style="display:flex;align-items:center;gap:8px">
      <?= icon('user') ?> Dealer Portal Access
    </h3>
    <div class="dealer-mode-options">
      <label class="dealer-mode-option<?= empty($d['portal_enabled']) ? ' selected' : '' ?>">
        <input type="radio" name="portal_enabled" value="0" <?= empty($d['portal_enabled']) ? 'checked' : '' ?> required>
        <span>
          <strong>Portal login disabled — no dealer portal</strong>
          <small>The dealer cannot log in to manage customers through the portal.</small>
        </span>
      </label>
      <label class="dealer-mode-option<?= !empty($d['portal_enabled']) ? ' selected' : '' ?>">
        <input type="radio" name="portal_enabled" value="1" <?= !empty($d['portal_enabled']) ? 'checked' : '' ?>>
        <span>
          <strong>Portal login enabled</strong>
          <small>The dealer can log in and manage their customers.</small>
        </span>
      </label>
    </div>
    <div class="hint">Portal access and billing model are separate. Configure Manual Allocation or Portal Customer Count for this dealer in Master Settings.</div>
  </div>

  <!-- Portal credentials are available only when portal access is enabled. -->
  <div class="form-section" id="portalCredentials" <?= $portalEnabledView ? '' : 'hidden' ?>>
    <h3 style="display:flex;align-items:center;gap:8px">
      <?= icon('user') ?> Login Information
    </h3>
    <div class="grid grid-2" style="gap:0 18px">
      <div class="field">
        <label for="dealer_username">Login Username <span style="color:var(--red)">*</span></label>
        <input type="text" id="dealer_username" name="username" value="<?= e($portalUsernameView) ?>" placeholder="e.g. hammad_telecom" autocapitalize="none" spellcheck="false" required pattern="^[a-zA-Z0-9_.-]{3,30}$" <?= $portalEnabledView ? '' : 'disabled' ?>>
        <div class="hint">Alphanumeric (3-30 characters, no spaces). Used for portal login.</div>
      </div>

      <div class="field">
        <label for="dealer_email">Recovery Email <span style="color:var(--red)">*</span></label>
        <input type="email" id="dealer_email" name="email" value="<?= e($d['email']) ?>" maxlength="254" autocomplete="email" required <?= $portalEnabledView ? '' : 'disabled' ?>>
        <div class="hint">Password reset codes will be sent to this address.</div>
      </div>

      <div class="field">
        <label for="dealer_pass">Password <?= $needsPortalPasswordView ? '<span style="color:var(--red)">*</span>' : '<span class="muted">(Leave blank to keep unchanged)</span>' ?></label>
        <input type="password" id="dealer_pass" name="password" placeholder="••••••••" <?= $needsPortalPasswordView ? 'required' : '' ?> minlength="6" <?= $portalEnabledView ? '' : 'disabled' ?>>
      </div>

      <div class="field">
        <label for="dealer_cpass">Confirm Password <?= $needsPortalPasswordView ? '<span style="color:var(--red)">*</span>' : '' ?></label>
        <input type="password" id="dealer_cpass" name="confirm_password" placeholder="••••••••" <?= $needsPortalPasswordView ? 'required' : '' ?> minlength="6" <?= $portalEnabledView ? '' : 'disabled' ?>>
        <div id="pwMismatchHint" class="hint" style="color:var(--red);display:none">Passwords do not match.</div>
      </div>
    </div>
  </div>

  <!-- Personal Information -->
  <div class="form-section">
    <h3 style="display:flex;align-items:center;gap:8px">
      <?= icon('id') ?> Personal &amp; Contact Information
    </h3>
    <div class="grid grid-2" style="gap:0 18px">
      <div class="field span-2">
        <label for="dealer_name">Dealer Name <span style="color:var(--red)">*</span></label>
        <input type="text" id="dealer_name" name="name" value="<?= e($d['name']) ?>" placeholder="e.g. Hammad Telecom / Ali Networks" required>
        <div class="hint">The business or trading name for this dealer.</div>
      </div>

      <div class="field">
        <label for="dealer_cnic">CNIC Number <span style="color:var(--red)">*</span></label>
        <input type="text" id="dealer_cnic" name="cnic" value="<?= e(format_pakistan_cnic((string)$d['cnic'])) ?>" placeholder="22331-2233449-3" required pattern="[0-9]{5}-[0-9]{7}-[0-9]" maxlength="15" inputmode="numeric" data-format-input="pk-cnic">
        <div class="hint">Enter 13 digits; dashes are added automatically.</div>
      </div>

      <div class="field">
        <label for="dealer_phone">Contact Number <span style="color:var(--red)">*</span></label>
        <input type="tel" id="dealer_phone" name="phone" value="<?= e(format_pakistan_mobile((string)$d['phone'])) ?>" placeholder="0311-1332222" required inputmode="numeric" autocomplete="tel" maxlength="20" pattern="03[0-9]{2}-[0-9]{7}" data-format-input="pk-mobile">
        <div class="hint">Primary mobile / WhatsApp number for communication.</div>
      </div>

      <div class="field span-2">
        <label for="dealer_area">Area / Address</label>
        <input type="text" id="dealer_area" name="area" value="<?= e($d['area']) ?>" placeholder="e.g. Shop #4, Main Commercial Market, Gulshan-e-Iqbal">
      </div>

      <div class="field">
        <label for="dealer_status">Account Status</label>
        <select id="dealer_status" name="status">
          <option value="active" <?= $d['status'] === 'active' ? 'selected' : '' ?>>Active (Can sell &amp; assign packages)</option>
          <option value="inactive" <?= $d['status'] === 'inactive' ? 'selected' : '' ?>>Inactive (Suspended)</option>
        </select>
      </div>
    </div>
  </div>

  <!-- 3. CNIC Documents Upload -->
  <div class="form-section">
    <h3 style="display:flex;align-items:center;gap:8px">
      <?= icon('bill') ?> CNIC Verification Documents
    </h3>
    <p class="small muted" style="margin-top:-6px;margin-bottom:14px">Upload clear photos or scanned copies of the dealer's National Identity Card.</p>

    <div class="grid grid-2" style="gap:18px">
      
      <!-- Front Document -->
      <div>
        <label>CNIC Front Image</label>
        <input type="hidden" name="remove_front_image" id="remove_front_image" value="0">
        <div class="upload-dropzone" id="frontDropzone" onclick="document.getElementById('cnic_front_file').click()">
          <input type="file" id="cnic_front_file" name="cnic_front_file" accept="image/*" style="display:none" onchange="previewUpload(this, 'frontPreview', 'frontPlaceholder', 'frontPreviewImg')">
          <div id="frontPlaceholder" class="dropzone-prompt" style="<?= !empty($d['cnic_front_image']) ? 'display:none' : '' ?>">
            <span class="upload-icon"><?= icon('download') ?></span>
            <div style="font-weight:600;margin-top:6px">Click to upload CNIC Front</div>
            <div class="small muted">PNG, JPG, JPEG up to 5MB</div>
          </div>
          <div id="frontPreview" class="dropzone-preview" style="<?= empty($d['cnic_front_image']) ? 'display:none' : '' ?>">
            <img src="<?= !empty($d['cnic_front_image']) ? 'dealer_document.php?id=' . (int)$id . '&side=front' : '' ?>" alt="CNIC Front" id="frontPreviewImg">
            <button type="button" class="remove-upload-btn" onclick="removeUpload(event, 'cnic_front_file', 'frontPreview', 'frontPlaceholder', 'remove_front_image')" title="Remove">&times;</button>
          </div>
        </div>
      </div>

      <!-- Back Document -->
      <div>
        <label>CNIC Back Image</label>
        <input type="hidden" name="remove_back_image" id="remove_back_image" value="0">
        <div class="upload-dropzone" id="backDropzone" onclick="document.getElementById('cnic_back_file').click()">
          <input type="file" id="cnic_back_file" name="cnic_back_file" accept="image/*" style="display:none" onchange="previewUpload(this, 'backPreview', 'backPlaceholder', 'backPreviewImg')">
          <div id="backPlaceholder" class="dropzone-prompt" style="<?= !empty($d['cnic_back_image']) ? 'display:none' : '' ?>">
            <span class="upload-icon"><?= icon('download') ?></span>
            <div style="font-weight:600;margin-top:6px">Click to upload CNIC Back</div>
            <div class="small muted">PNG, JPG, JPEG up to 5MB</div>
          </div>
          <div id="backPreview" class="dropzone-preview" style="<?= empty($d['cnic_back_image']) ? 'display:none' : '' ?>">
            <img src="<?= !empty($d['cnic_back_image']) ? 'dealer_document.php?id=' . (int)$id . '&side=back' : '' ?>" alt="CNIC Back" id="backPreviewImg">
            <button type="button" class="remove-upload-btn" onclick="removeUpload(event, 'cnic_back_file', 'backPreview', 'backPlaceholder', 'remove_back_image')" title="Remove">&times;</button>
          </div>
        </div>
      </div>

    </div>
  </div>

  <!-- Form Actions -->
  <div class="form-actions" style="margin-top:24px;border-top:1px solid var(--line-2);padding-top:18px">
    <button type="submit" class="btn primary" id="saveDealerBtn">
      <?= icon('check') ?> <?= $isEdit ? 'Update Dealer' : 'Save Dealer' ?>
    </button>
    <a href="dealers.php" class="btn">Cancel</a>
  </div>

</form>

<style>
.upload-dropzone {
  border: 2px dashed #cbd5e1;
  border-radius: 12px;
  background: #f8fafc;
  padding: 22px 14px;
  text-align: center;
  cursor: pointer;
  transition: all 0.2s ease;
  min-height: 160px;
  display: flex;
  align-items: center;
  justify-content: center;
  position: relative;
  overflow: hidden;
}
.upload-dropzone:hover {
  border-color: var(--brand);
  background: #f0fdfa;
}
.upload-dropzone .upload-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 44px;
  height: 44px;
  border-radius: 50%;
  background: #e2e8f0;
  color: var(--muted);
}
.dropzone-preview {
  width: 100%;
  height: 100%;
  position: relative;
}
.dropzone-preview img {
  max-width: 100%;
  max-height: 150px;
  border-radius: 8px;
  object-fit: contain;
  box-shadow: 0 2px 8px rgba(0,0,0,0.1);
}
.remove-upload-btn {
  position: absolute;
  top: 4px;
  right: 4px;
  background: rgba(220, 38, 38, 0.9);
  color: #fff;
  border: none;
  border-radius: 50%;
  width: 26px;
  height: 26px;
  display: grid;
  place-items: center;
  font-size: 16px;
  line-height: 1;
  cursor: pointer;
  box-shadow: 0 2px 4px rgba(0,0,0,0.2);
}
.remove-upload-btn:hover {
  background: #b91c1c;
}
.dealer-mode-options {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
}
.dealer-mode-option {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 13px;
  border: 1px solid var(--line);
  border-radius: 10px;
  cursor: pointer;
  background: #fff;
}
.dealer-mode-option.selected {
  border-color: var(--brand);
  background: var(--brand-soft, #eff6ff);
}
.dealer-mode-option input { margin: 3px 0 0; flex: 0 0 auto; }
.dealer-mode-option strong, .dealer-mode-option small { display: block; }
.dealer-mode-option strong { font-size: 13px; }
.dealer-mode-option small { margin-top: 4px; color: var(--muted); line-height: 1.45; }
@media(max-width:650px) {
  .dealer-mode-options { grid-template-columns: 1fr; }
}
</style>

<script>
const portalCredentials = document.getElementById('portalCredentials');
const portalAccessInputs = document.querySelectorAll('input[name="portal_enabled"]');

function updatePortalCredentials() {
  const enabled = document.querySelector('input[name="portal_enabled"]:checked').value === '1';
  portalCredentials.hidden = !enabled;
  portalCredentials.querySelectorAll('input').forEach(function(input) {
    input.disabled = !enabled;
  });
}

portalAccessInputs.forEach(function(input) {
  input.addEventListener('change', function() {
    document.querySelectorAll('.dealer-mode-option').forEach(function(option) {
      option.classList.toggle('selected', option.querySelector('input').checked);
    });
    updatePortalCredentials();
  });
});
updatePortalCredentials();

// Image preview handler
function previewUpload(input, previewId, promptId, imgId) {
  if (input.files && input.files[0]) {
    const file = input.files[0];
    if (file.size > 5 * 1024 * 1024) {
      alert('Selected file is too large! Maximum image size allowed is 5MB.');
      input.value = '';
      return;
    }
    const reader = new FileReader();
    reader.onload = function(e) {
      document.getElementById(imgId).src = e.target.result;
      document.getElementById(promptId).style.display = 'none';
      document.getElementById(previewId).style.display = 'block';
    };
    reader.readAsDataURL(file);
  }
}

// Remove image preview
function removeUpload(e, inputId, previewId, promptId, removeFlagId) {
  e.stopPropagation();
  const input = document.getElementById(inputId);
  if (input) input.value = '';
  document.getElementById(previewId).style.display = 'none';
  document.getElementById(promptId).style.display = 'block';
  if (removeFlagId) {
    document.getElementById(removeFlagId).value = '1';
  }
}

// Real-time password confirmation check
const p1 = document.getElementById('dealer_pass');
const p2 = document.getElementById('dealer_cpass');
const mismatchHint = document.getElementById('pwMismatchHint');

function checkPasswordMatch() {
  if (p2.value !== '' && p1.value !== p2.value) {
    mismatchHint.style.display = 'block';
  } else {
    mismatchHint.style.display = 'none';
  }
}
p1.addEventListener('input', checkPasswordMatch);
p2.addEventListener('input', checkPasswordMatch);
</script>

<?php page_footer(); ?>
