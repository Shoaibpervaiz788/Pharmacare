<?php
require_once __DIR__ . '/includes/functions.php';

if (current_user()) {
    redirect('dashboard.php');
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $statement = $pdo->prepare('SELECT id, name, email, password_hash, role FROM users WHERE email = ? AND is_active = 1');
    $statement->execute([$email]);
    $user = $statement->fetch();

    if ($user && password_verify($password, $user['password_hash'])) {
        session_regenerate_id(true);
        unset($user['password_hash']);
        $_SESSION['user'] = $user;
        log_activity('user_login', 'user', (int) $user['id']);
        redirect('dashboard.php');
    }

    $error = 'Email or password is incorrect.';
}

$pageTitle = 'Sign in';
require __DIR__ . '/includes/header.php';
?>
<section class="auth-layout">
    <div class="auth-visual">
        <img class="auth-photo" src="assets/pharmacy-interior.jpg" alt="Bright, modern pharmacy with medicine shelves">
        <div class="auth-visual-shade"></div>
        <div class="auth-visual-content">
            <span class="auth-tag"><span aria-hidden="true">+</span> PHARMACY OPERATIONS</span>
            <div>
                <h1>Thoughtful care.<br>Well-run pharmacy.</h1>
                <p>Bring your team, inventory, and daily work together in one calm, clear workspace.</p>
            </div>
            <div class="auth-visual-foot"><span class="auth-check" aria-hidden="true">&#10003;</span><span><strong>Everything in its place</strong><small>Stock, sales, and team access at a glance.</small></span></div>
        </div>
    </div>
    <div class="auth-form-panel">
        <div class="auth-card">
            <div class="auth-lock" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3m-4 5v2"/></svg></div>
            <span class="eyebrow">Welcome back</span>
            <h2>Sign in to PharmaCare</h2>
            <p class="auth-hint">Use your staff account to access your workspace.</p>
            <?php if ($error): ?><div class="notice error"><?= e($error) ?></div><?php endif; ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <p><label for="email">Work email</label><input id="email" name="email" type="email" placeholder="name@pharmacy.com" required autocomplete="username"></p>
                <p><label for="password">Password</label><input id="password" name="password" type="password" placeholder="Enter your password" required autocomplete="current-password"></p>
                <button type="submit" class="auth-submit">Sign in <span aria-hidden="true">&rarr;</span></button>
            </form>
            <p class="auth-security"><span aria-hidden="true">●</span> Secure access for authorized pharmacy staff</p>
            <div class="auth-admin-note">Need an account? Ask your pharmacy administrator to set one up.</div>
        </div>
    </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
