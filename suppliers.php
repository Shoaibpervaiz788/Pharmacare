<?php
require_once __DIR__ . '/includes/functions.php';
require_role([]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $id = (int) ($_POST['id'] ?? 0);

    if ($action === 'deactivate') {
        $statement = $pdo->prepare('UPDATE suppliers SET is_active = 0 WHERE id = ?');
        $statement->execute([$id]);
        log_activity('supplier_deactivated', 'supplier', $id);
        flash('success', 'Supplier deactivated.');
        redirect('suppliers.php');
    }

    $name = trim((string) ($_POST['name'] ?? ''));
    $contact = trim((string) ($_POST['contact_person'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $address = trim((string) ($_POST['address'] ?? ''));
    if ($name === '' || strlen($name) > 150 || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))) {
        flash('error', 'Enter a supplier name and a valid email address if provided.');
        redirect('suppliers.php');
    }

    if ($action === 'update' && $id > 0) {
        $statement = $pdo->prepare(
            'UPDATE suppliers SET name = ?, contact_person = ?, phone = ?, email = ?, address = ? WHERE id = ?'
        );
        $statement->execute([$name, $contact ?: null, $phone ?: null, $email ?: null, $address ?: null, $id]);
        log_activity('supplier_updated', 'supplier', $id);
        flash('success', 'Supplier updated.');
    } elseif ($action === 'create') {
        $statement = $pdo->prepare(
            'INSERT INTO suppliers (name, contact_person, phone, email, address) VALUES (?, ?, ?, ?, ?)'
        );
        $statement->execute([$name, $contact ?: null, $phone ?: null, $email ?: null, $address ?: null]);
        log_activity('supplier_created', 'supplier', (int) $pdo->lastInsertId());
        flash('success', 'Supplier added.');
    }
    redirect('suppliers.php');
}

$suppliers = $pdo->query('SELECT * FROM suppliers ORDER BY is_active DESC, name')->fetchAll();
$editSupplier = null;
if (isset($_GET['edit'])) {
    $statement = $pdo->prepare('SELECT * FROM suppliers WHERE id = ? AND is_active = 1');
    $statement->execute([(int) $_GET['edit']]);
    $editSupplier = $statement->fetch() ?: null;
}

$pageTitle = 'Suppliers';
require __DIR__ . '/includes/header.php';
?>
<h1>Supplier management</h1>
<section class="form-card">
    <h2><?= $editSupplier ? 'Update supplier' : 'Add supplier' ?></h2>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="<?= $editSupplier ? 'update' : 'create' ?>">
        <?php if ($editSupplier): ?><input type="hidden" name="id" value="<?= (int) $editSupplier['id'] ?>"><?php endif; ?>
        <div class="form-grid">
            <p><label>Supplier name</label><input name="name" required maxlength="150" value="<?= e($editSupplier['name'] ?? '') ?>"></p>
            <p><label>Contact person</label><input name="contact_person" value="<?= e($editSupplier['contact_person'] ?? '') ?>"></p>
            <p><label>Phone</label><input name="phone" value="<?= e($editSupplier['phone'] ?? '') ?>"></p>
            <p><label>Email</label><input type="email" name="email" value="<?= e($editSupplier['email'] ?? '') ?>"></p>
            <p><label>Address</label><input name="address" value="<?= e($editSupplier['address'] ?? '') ?>"></p>
        </div>
        <button type="submit"><?= $editSupplier ? 'Save changes' : 'Add supplier' ?></button>
        <?php if ($editSupplier): ?> <a class="button secondary" href="suppliers.php">Cancel</a><?php endif; ?>
    </form>
</section>
<section class="panel"><table>
    <thead><tr><th>Name</th><th>Contact</th><th>Phone</th><th>Email</th><th>Address</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody><?php foreach ($suppliers as $supplier): ?><tr>
        <td><?= e($supplier['name']) ?></td><td><?= e($supplier['contact_person'] ?? '—') ?></td><td><?= e($supplier['phone'] ?? '—') ?></td>
        <td><?= e($supplier['email'] ?? '—') ?></td><td><?= e($supplier['address'] ?? '—') ?></td><td><?= $supplier['is_active'] ? 'Active' : 'Inactive' ?></td>
        <td><?php if ($supplier['is_active']): ?><div class="actions"><a href="suppliers.php?edit=<?= (int) $supplier['id'] ?>">Edit</a>
            <form method="post" onsubmit="return confirm('Deactivate this supplier?')">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="deactivate"><input type="hidden" name="id" value="<?= (int) $supplier['id'] ?>">
                <button class="danger" type="submit">Deactivate</button>
            </form></div><?php endif; ?></td>
    </tr><?php endforeach; ?>
    <?php if (!$suppliers): ?><tr><td colspan="7" class="muted">No suppliers recorded.</td></tr><?php endif; ?></tbody>
</table></section>
<?php require __DIR__ . '/includes/footer.php'; ?>
