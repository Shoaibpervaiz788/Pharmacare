<?php
require_once __DIR__ . '/includes/functions.php';
require_role([]);

$roles = ['Admin', 'Pharmacist', 'Cashier', 'Manager'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);

    if ($action === 'toggle' && $id > 0) {
        if ($id === (int) current_user()['id']) {
            flash('error', 'You cannot deactivate your own account.');
            redirect('users.php');
        }
        $statement = $pdo->prepare('SELECT role, is_active FROM users WHERE id = ?');
        $statement->execute([$id]);
        $target = $statement->fetch();
        if (!$target) {
            flash('error', 'User not found.');
            redirect('users.php');
        }
        $willDeactivate = (bool) $target['is_active'];
        if ($willDeactivate && $target['role'] === 'Admin') {
            $activeAdmins = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'Admin' AND is_active = 1")->fetchColumn();
            if ($activeAdmins <= 1) {
                flash('error', 'At least one active administrator must remain.');
                redirect('users.php');
            }
        }
        $statement = $pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?');
        $statement->execute([$willDeactivate ? 0 : 1, $id]);
        log_activity($willDeactivate ? 'user_deactivated' : 'user_activated', 'user', $id);
        flash('success', $willDeactivate ? 'User deactivated.' : 'User activated.');
        redirect('users.php');
    }

    $name = trim((string) ($_POST['name'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $role = (string) ($_POST['role'] ?? '');
    $password = (string) ($_POST['password'] ?? '');
    if ($name === '' || strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        !in_array($role, $roles, true) ||
        (($action === 'create' || $password !== '') && $password === '')) {
        flash('error', 'Enter a name, valid email, allowed role, and password.');
        redirect('users.php');
    }

    if ($action === 'update' && $id > 0) {
        if ($id === (int) current_user()['id'] && $role !== 'Admin') {
            flash('error', 'You cannot remove your own administrator role.');
            redirect('users.php');
        }
        $oldUserQuery = $pdo->prepare('SELECT role FROM users WHERE id = ?');
        $oldUserQuery->execute([$id]);
        $oldRole = $oldUserQuery->fetchColumn();
        if ($oldRole === 'Admin' && $role !== 'Admin') {
            $activeAdmins = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'Admin' AND is_active = 1")->fetchColumn();
            if ($activeAdmins <= 1) {
                flash('error', 'At least one active administrator must remain.');
                redirect('users.php');
            }
        }
        if ($password !== '') {
            $statement = $pdo->prepare('UPDATE users SET name = ?, email = ?, role = ?, password_hash = ? WHERE id = ?');
            $statement->execute([$name, $email, $role, password_hash($password, PASSWORD_DEFAULT), $id]);
        } else {
            $statement = $pdo->prepare('UPDATE users SET name = ?, email = ?, role = ? WHERE id = ?');
            $statement->execute([$name, $email, $role, $id]);
        }
        if ($id === (int) current_user()['id']) {
            $_SESSION['user']['name'] = $name;
            $_SESSION['user']['email'] = $email;
        }
        log_activity('user_updated', 'user', $id);
        flash('success', 'User updated.');
    } elseif ($action === 'create') {
        $statement = $pdo->prepare(
            'INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, ?)'
        );
        $statement->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $role]);
        log_activity('user_created', 'user', (int) $pdo->lastInsertId());
        flash('success', 'User account created.');
    }
    redirect('users.php');
}

$users = $pdo->query('SELECT id, name, email, role, is_active, created_at FROM users ORDER BY name')->fetchAll();
$editUser = null;
if (isset($_GET['edit'])) {
    $statement = $pdo->prepare('SELECT id, name, email, role FROM users WHERE id = ?');
    $statement->execute([(int) $_GET['edit']]);
    $editUser = $statement->fetch() ?: null;
}

$pageTitle = 'User management';
require __DIR__ . '/includes/header.php';
?>
<div class="page-heading">
    <div><span class="eyebrow">Team &amp; access</span><h1>User management</h1><p class="page-subtitle">Create staff accounts and manage access to your pharmacy workspace.</p></div>
    <span class="date-chip">Admin managed</span>
</div>
<section class="form-card user-form-card">
    <div class="user-form-visual">
        <img src="assets/pharmacy-interior.jpg" alt="Modern pharmacy interior">
        <div class="user-form-visual-copy"><span>TEAM ACCESS</span><h2>Build your trusted team.</h2><p>Give each staff member the right access for their role.</p></div>
    </div>
    <div class="user-form-content">
        <span class="eyebrow"><?= $editUser ? 'Update staff access' : 'Secure account setup' ?></span>
        <h2><?= $editUser ? 'Update user' : 'Create a staff account' ?></h2>
        <p class="auth-hint">Only administrators can add or update staff accounts.</p>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="<?= $editUser ? 'update' : 'create' ?>">
            <?php if ($editUser): ?><input type="hidden" name="id" value="<?= (int) $editUser['id'] ?>"><?php endif; ?>
            <div class="form-grid">
                <p><label for="user-name">Full name</label><input id="user-name" name="name" maxlength="120" placeholder="Staff member name" required value="<?= e($editUser['name'] ?? '') ?>"></p>
                <p><label for="user-email">Work email</label><input id="user-email" type="email" name="email" placeholder="name@pharmacy.com" required value="<?= e($editUser['email'] ?? '') ?>"></p>
                <p><label for="user-role">Access role</label><select id="user-role" name="role" required><?php foreach ($roles as $role): ?>
                    <option value="<?= e($role) ?>" <?= ($editUser['role'] ?? 'Cashier') === $role ? 'selected' : '' ?>><?= e($role) ?></option>
                <?php endforeach; ?></select></p>
                <p><label for="user-password">Temporary password <?= $editUser ? '(optional)' : '' ?></label><input id="user-password" type="password" name="password" placeholder="<?= $editUser ? 'Leave blank to keep current' : 'Set an initial password' ?>" <?= $editUser ? '' : 'required' ?> autocomplete="new-password"></p>
            </div>
            <div class="actions user-form-actions">
                <button type="submit"><?= $editUser ? 'Save changes' : 'Create account' ?></button>
                <?php if ($editUser): ?><a class="button secondary" href="users.php">Cancel</a><?php endif; ?>
            </div>
        </form>
    </div>
</section>
<section class="panel">
    <div class="section-heading">
        <div><span class="eyebrow">Account directory</span><h2>Team members</h2></div>
        <span class="date-chip"><?= number_format(count($users)) ?> total</span>
    </div>
    <table>
    <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Created</th><th>Actions</th></tr></thead>
    <tbody><?php foreach ($users as $user): ?><tr>
        <td><strong><?= e($user['name']) ?></strong></td><td><?= e($user['email']) ?></td><td><span class="role-badge"><?= e($user['role']) ?></span></td>
        <td><span class="status-badge <?= $user['is_active'] ? 'is-active' : 'is-inactive' ?>"><?= $user['is_active'] ? 'Active' : 'Inactive' ?></span></td><td><?= e($user['created_at']) ?></td>
        <td><div class="actions"><a href="users.php?edit=<?= (int) $user['id'] ?>">Edit</a>
            <?php if ((int) $user['id'] !== (int) current_user()['id']): ?>
            <form method="post" onsubmit="return confirm('Change this account status?')">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $user['id'] ?>">
                <button class="<?= $user['is_active'] ? 'danger' : '' ?>" type="submit"><?= $user['is_active'] ? 'Deactivate' : 'Activate' ?></button>
            </form><?php endif; ?>
        </div></td>
    </tr><?php endforeach; ?></tbody>
</table></section>
<?php require __DIR__ . '/includes/footer.php'; ?>
