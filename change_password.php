<?php
require_once __DIR__ . '/includes/functions.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $currentPassword = $_POST['current_password'] ?? null;
    $newPassword = $_POST['new_password'] ?? null;
    $confirmPassword = $_POST['confirm_password'] ?? null;
    if (!is_string($currentPassword) || !is_string($newPassword) || !is_string($confirmPassword)) {
        flash('error', 'Please submit valid password values.');
        redirect('change_password.php');
    }

    $userId = (int) current_user()['id'];
    $statement = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? AND is_active = 1');
    $statement->execute([$userId]);
    $passwordHash = $statement->fetchColumn();

    if (!is_string($passwordHash) || !password_verify($currentPassword, $passwordHash)) {
        flash('error', 'Your current password is incorrect.');
        redirect('change_password.php');
    }
    if (preg_match('/^.{8,}$/us', $newPassword) !== 1 || strlen($newPassword) > 72) {
        flash('error', 'Choose a password with at least 8 characters and no more than 72 bytes.');
        redirect('change_password.php');
    }
    if ($newPassword !== $confirmPassword) {
        flash('error', 'The new password and confirmation do not match.');
        redirect('change_password.php');
    }
    if (password_verify($newPassword, $passwordHash)) {
        flash('error', 'Choose a new password different from your current password.');
        redirect('change_password.php');
    }

    $statement = $pdo->prepare(
        'UPDATE users SET password_hash = ? WHERE id = ? AND password_hash = ? AND is_active = 1'
    );
    $statement->execute([password_hash($newPassword, PASSWORD_DEFAULT), $userId, $passwordHash]);
    if ($statement->rowCount() !== 1) {
        flash('error', 'Your password could not be updated. Please try again.');
        redirect('change_password.php');
    }

    session_regenerate_id(true);
    log_activity('password_changed', 'user', $userId);
    flash('success', 'Your password has been changed.');
    redirect('change_password.php');
}

$pageTitle = 'Change password';
require __DIR__ . '/includes/header.php';
?>
<div class="page-heading">
    <div><span class="eyebrow">Account security</span><h1>Change password</h1><p class="page-subtitle">Update your sign-in password securely.</p></div>
</div>
<section class="form-card change-password-card">
    <span class="eyebrow">Verify it is you</span>
    <h2>Set a new password</h2>
    <p class="auth-hint">Enter your current password first. Your new password must be at least 8 characters and no more than 72 bytes.</p>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <p><label for="current-password">Current password</label><input id="current-password" type="password" name="current_password" required autocomplete="current-password"></p>
        <p><label for="new-password">New password</label><input id="new-password" type="password" name="new_password" required minlength="8" maxlength="72" autocomplete="new-password"></p>
        <p><label for="confirm-password">Confirm new password</label><input id="confirm-password" type="password" name="confirm_password" required minlength="8" maxlength="72" autocomplete="new-password"></p>
        <button type="submit">Update password</button>
    </form>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
