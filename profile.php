<?php
require __DIR__ . '/lib.php';
require_login();
require_roles(['super_admin', 'admin']);
check_csrf();

$userId = (int)$_SESSION['user_id'];
$formError = '';
$maxProfilePhotoBytes = 5 * 1024 * 1024;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    once_check('profile.php');
    $action = post('action');

    if ($action === 'save_profile') {
        $fullName = trim(post('full_name'));
        $username = strtolower(trim(post('username')));
        $email = strtolower(trim(post('email')));

        if ($fullName === '' || mb_strlen($fullName, 'UTF-8') > 100) {
            $formError = 'Full name is required and must be 100 characters or fewer.';
        } elseif (!valid_user_username($username)) {
            $formError = 'Username must be 3-30 characters (a-z, 0-9, _ .).';
        } elseif (!valid_user_email($email)) {
            $formError = 'Enter a valid email address (maximum 254 characters).';
        } elseif (one("SELECT id FROM users WHERE username = ? AND id <> ?", [$username, $userId])) {
            $formError = 'This username is already in use.';
        } elseif (one("SELECT id FROM users WHERE email = ? AND id <> ?", [$email, $userId])) {
            $formError = 'This email address is already in use.';
        } elseif (one("SELECT id FROM dealers WHERE email = ?", [$email])) {
            $formError = 'This email address is already assigned to a dealer.';
        } else {
            try {
                q("UPDATE users SET full_name = ?, username = ?, email = ? WHERE id = ?", [$fullName, $username, $email, $userId]);
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== 1062) throw $e;
                $formError = 'This username or email address is already in use.';
            }
            if ($formError === '') {
                $_SESSION['full_name'] = $fullName;
                $_SESSION['username'] = $username;
                flash('Profile updated.');
                redirect('profile.php');
            }
        }
    } elseif ($action === 'upload_profile_photo') {
        $upload = $_FILES['profile_photo'] ?? null;
        if (!is_array($upload) || !isset($upload['error']) || !is_scalar($upload['error'])) {
            $formError = 'Choose a profile photo to upload.';
        } elseif ((int)$upload['error'] !== UPLOAD_ERR_OK) {
            $formError = match ((int)$upload['error']) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The photo exceeds the 5 MB upload limit.',
                UPLOAD_ERR_PARTIAL => 'The photo upload was incomplete. Please try again.',
                UPLOAD_ERR_NO_FILE => 'Choose a profile photo to upload.',
                UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'The server could not save the uploaded photo.',
                UPLOAD_ERR_EXTENSION => 'The server stopped the photo upload.',
                default => 'The photo upload failed. Please try again.',
            };
        } else {
            $tmpValue = $upload['tmp_name'] ?? null;
            $tmp = is_string($tmpValue) ? $tmpValue : '';
            $actualSize = $tmp !== '' && is_uploaded_file($tmp) ? filesize($tmp) : false;
            if ($actualSize === false) {
                $formError = 'The uploaded file could not be verified.';
            } elseif ($actualSize < 1 || $actualSize > $maxProfilePhotoBytes) {
                $formError = 'Choose an image no larger than 5 MB.';
            } elseif (!class_exists('finfo') || !function_exists('getimagesize')) {
                $formError = 'Image validation is unavailable on this server.';
            } else {
                $imageInfo = @getimagesize($tmp);
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
                $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                if (!$imageInfo || !isset($extensions[$mime]) || ($imageInfo['mime'] ?? '') !== $mime) {
                    $formError = 'Use a valid JPG, PNG, or WEBP image.';
                } else {
                    $uploadDir = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'profile_photos';
                    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
                        $formError = 'The profile photo directory could not be created.';
                    } elseif (is_link($uploadDir) || !is_writable($uploadDir)) {
                        $formError = 'The profile photo directory is not available for secure uploads.';
                    } else {
                        $oldPhoto = one("SELECT profile_photo FROM users WHERE id = ?", [$userId]);
                        $oldPhotoPath = $oldPhoto['profile_photo'] ?? null;
                        do {
                            $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
                            $target = $uploadDir . DIRECTORY_SEPARATOR . $filename;
                        } while (file_exists($target));

                        if (!move_uploaded_file($tmp, $target)) {
                            $formError = 'The uploaded photo could not be saved.';
                        } else {
                            $newPhotoPath = 'uploads/profile_photos/' . $filename;
                            try {
                                q("UPDATE users SET profile_photo = ? WHERE id = ?", [$newPhotoPath, $userId]);
                            } catch (Throwable $e) {
                                if (!unlink($target)) error_log('Could not remove an unreferenced profile photo after a database error.');
                                throw $e;
                            }
                            $oldPhotoFile = profile_photo_file($oldPhotoPath);
                            if ($oldPhotoFile !== null && !unlink($oldPhotoFile)) {
                                error_log('Could not remove the previous profile photo after replacement.');
                            }
                            flash('Profile photo updated.');
                            redirect('profile.php');
                        }
                    }
                }
            }
        }
    } elseif ($action === 'remove_profile_photo') {
        $oldPhoto = one("SELECT profile_photo FROM users WHERE id = ?", [$userId]);
        $oldPhotoPath = $oldPhoto['profile_photo'] ?? null;
        if (!$oldPhotoPath) {
            $formError = 'There is no profile photo to remove.';
        } else {
            q("UPDATE users SET profile_photo = NULL WHERE id = ?", [$userId]);
            $oldPhotoFile = profile_photo_file($oldPhotoPath);
            if ($oldPhotoFile !== null && !unlink($oldPhotoFile)) {
                error_log('Could not remove the profile photo file after it was detached from the account.');
            }
            flash('Profile photo removed.');
            redirect('profile.php');
        }
    } elseif ($action === 'change_password') {
        $current = (string)($_POST['current_password'] ?? '');
        $new = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        $user = one("SELECT password_hash FROM users WHERE id = ?", [$userId]);
        if (!$user || !password_verify($current, $user['password_hash'])) {
            $formError = 'Current password is incorrect.';
        } elseif (strlen($new) < 6) {
            $formError = 'New password must be at least 6 characters.';
        } elseif ($new !== $confirm) {
            $formError = 'The new passwords do not match.';
        } else {
            q("UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?", [password_hash($new, PASSWORD_DEFAULT), $userId]);
            flash('Password changed.');
            redirect('profile.php');
        }
    } else {
        $formError = 'Unknown profile action.';
    }
}

$profile = one("SELECT username, role, full_name, email, profile_photo, created_at FROM users WHERE id = ?", [$userId]);
if (!$profile) {
    http_response_code(404);
    exit('Account not found.');
}
$displayName = trim((string)($profile['full_name'] ?: $profile['username']));
$roleLabel = $profile['role'] === 'super_admin' ? 'Super Admin' : 'Admin';
$roleClass = $profile['role'] === 'super_admin' ? 'super-admin' : 'client-admin';
page_header('My Profile', 'profile');
?>
<main class="profile-page">
  <section class="profile-hero" aria-labelledby="profile-title">
    <div class="profile-identity">
      <?= user_avatar_markup($displayName, $profile['profile_photo'] ?? null, 'profile-avatar') ?>
      <div class="profile-identity-copy">
        <div class="profile-eyebrow">ACCOUNT SETTINGS</div>
        <h1 id="profile-title"><?= e($displayName) ?></h1>
        <div class="profile-identity-meta">
          <span>@<?= e($profile['username']) ?></span>
          <span class="profile-role <?= e($roleClass) ?>"><?= icon('user') ?><?= e($roleLabel) ?></span>
        </div>
      </div>
    </div>
    <div class="profile-account-meta">
      <div><span>Member since</span><strong><?= $profile['created_at'] ? e(date('d M Y', strtotime($profile['created_at']))) : '—' ?></strong></div>
    </div>
  </section>

  <?php if ($formError !== ''): ?>
    <div class="profile-alert" role="alert" aria-live="polite">
      <span class="profile-alert-icon" aria-hidden="true">!</span>
      <div><strong>Unable to save changes</strong><span><?= e($formError) ?></span></div>
    </div>
  <?php endif; ?>

  <div class="profile-grid">
    <form class="profile-card" method="post">
      <?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="save_profile">
      <div class="profile-card-heading">
        <span class="profile-section-icon"><?= icon('user') ?></span>
        <div><h2>Profile information</h2><p>Keep your account details up to date.</p></div>
      </div>
      <div class="profile-form-fields">
        <div class="profile-field">
          <label for="profile_role">Account role</label>
          <div class="profile-readonly-wrap"><input id="profile_role" type="text" value="<?= e($roleLabel) ?>" readonly aria-readonly="true"><span class="profile-readonly-mark"><?= icon('check') ?></span></div>
          <small>Your role is managed by the system administrator.</small>
        </div>
        <div class="profile-field">
          <label for="profile_full_name">Full Name</label>
          <input id="profile_full_name" type="text" name="full_name" maxlength="100" required autocomplete="name" value="<?= e(post('full_name', $profile['full_name'] ?? '')) ?>">
        </div>
        <div class="profile-field">
          <label for="profile_username">Username</label>
          <div class="profile-input-wrap"><span aria-hidden="true">@</span><input id="profile_username" type="text" name="username" minlength="3" maxlength="30" required autocomplete="username" value="<?= e(post('username', $profile['username'])) ?>"></div>
          <small>Use 3–30 letters, numbers, dots, or underscores.</small>
        </div>
        <div class="profile-field">
          <label for="profile_email">Email address</label>
          <input id="profile_email" type="email" name="email" maxlength="254" required autocomplete="email" value="<?= e(post('email', $profile['email'] ?? '')) ?>">
        </div>
      </div>
      <div class="profile-card-actions">
        <button class="btn primary profile-submit"><?= icon('check') ?><span>Save profile</span></button>
      </div>
    </form>

    <section class="profile-card profile-photo-card" aria-labelledby="profile-photo-heading">
      <div class="profile-card-heading">
        <span class="profile-section-icon photo"><?= icon('user') ?></span>
        <div><h2 id="profile-photo-heading">Profile photo</h2><p>Change or remove the photo shown with your account.</p></div>
      </div>
      <div class="profile-photo-current">
        <?= user_avatar_markup($displayName, $profile['profile_photo'] ?? null, 'profile-photo-preview') ?>
        <div><strong><?= e($displayName) ?></strong><span>JPG, PNG, or WEBP · Maximum 5 MB</span></div>
      </div>
      <form method="post" enctype="multipart/form-data" class="profile-photo-upload">
        <?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="upload_profile_photo">
        <div class="profile-field">
          <label for="profile_photo">Choose a photo</label>
          <input id="profile_photo" class="profile-photo-input" type="file" name="profile_photo" accept="image/jpeg,image/png,image/webp" required>
        </div>
        <div class="profile-card-actions">
          <button class="btn primary profile-submit"><?= icon('check') ?><span>Upload photo</span></button>
        </div>
      </form>
      <?php if (!empty($profile['profile_photo'])): ?>
        <form method="post" class="profile-photo-remove">
          <?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="remove_profile_photo">
          <button class="btn profile-photo-remove-button" type="submit"><?= icon('close') ?><span>Remove photo</span></button>
        </form>
      <?php endif; ?>
    </section>

    <form class="profile-card" method="post">
      <?= csrf_field() ?><?= once_field() ?><input type="hidden" name="action" value="change_password">
      <div class="profile-card-heading">
        <span class="profile-section-icon password"><?= icon('edit') ?></span>
        <div><h2>Change password</h2><p>Choose a strong password you have not used before.</p></div>
      </div>
      <div class="profile-form-fields">
        <div class="profile-field">
          <label for="current_password">Current password</label>
          <div class="profile-password-wrap">
            <input id="current_password" type="password" name="current_password" required autocomplete="current-password">
            <button type="button" class="profile-password-toggle" data-password-toggle="current_password" aria-label="Show current password" aria-pressed="false">Show</button>
          </div>
        </div>
        <div class="profile-field">
          <label for="new_password">New password</label>
          <div class="profile-password-wrap">
            <input id="new_password" type="password" name="new_password" required minlength="6" autocomplete="new-password">
            <button type="button" class="profile-password-toggle" data-password-toggle="new_password" aria-label="Show new password" aria-pressed="false">Show</button>
          </div>
          <small>Use at least 6 characters.</small>
        </div>
        <div class="profile-field">
          <label for="confirm_password">Confirm new password</label>
          <div class="profile-password-wrap">
            <input id="confirm_password" type="password" name="confirm_password" required minlength="6" autocomplete="new-password">
            <button type="button" class="profile-password-toggle" data-password-toggle="confirm_password" aria-label="Show confirmation password" aria-pressed="false">Show</button>
          </div>
        </div>
      </div>
      <div class="profile-card-actions">
        <button class="btn primary profile-submit"><?= icon('check') ?><span>Update password</span></button>
      </div>
    </form>
  </div>
</main>
<?php page_footer('<script>(function(){document.querySelectorAll("[data-password-toggle]").forEach(function(button){button.addEventListener("click",function(){var input=document.getElementById(button.getAttribute("data-password-toggle"));if(!input)return;var show=input.type==="password";input.type=show?"text":"password";button.textContent=show?"Hide":"Show";button.setAttribute("aria-label",(show?"Hide ":"Show ")+input.labels[0].textContent.toLowerCase());button.setAttribute("aria-pressed",show?"true":"false");});});})();</script>'); ?>
