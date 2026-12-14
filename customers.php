<?php
require_once __DIR__ . '/includes/functions.php';
require_role(['Cashier', 'Manager']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $customerId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
    $name = trim((string) ($_POST['name'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $address = trim((string) ($_POST['address'] ?? ''));

    if ($name === '' || strlen($name) > 150 || strlen($phone) > 40 ||
        strlen($email) > 190 || strlen($address) > 255 ||
        ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) ||
        ($action === 'update' && ($customerId === false || $customerId < 1))) {
        flash('error', 'Enter a customer name and valid contact details.');
        redirect('customers.php');
    }

    if ($action === 'update') {
        $statement = $pdo->prepare(
            'UPDATE customers SET name = ?, phone = ?, email = ?, address = ? WHERE id = ?'
        );
        $statement->execute([$name, $phone ?: null, $email ?: null, $address ?: null, $customerId]);
        if ($statement->rowCount() === 0) {
            $exists = $pdo->prepare('SELECT id FROM customers WHERE id = ?');
            $exists->execute([$customerId]);
            if (!$exists->fetchColumn()) {
                flash('error', 'Customer record not found.');
                redirect('customers.php');
            }
        }
        log_activity('customer_updated', 'customer', (int) $customerId);
        flash('success', 'Customer details updated.');
    } elseif ($action === 'create') {
        $statement = $pdo->prepare(
            'INSERT INTO customers (name, phone, email, address) VALUES (?, ?, ?, ?)'
        );
        $statement->execute([$name, $phone ?: null, $email ?: null, $address ?: null]);
        $customerId = (int) $pdo->lastInsertId();
        log_activity('customer_created', 'customer', $customerId);
        flash('success', 'Customer added.');
    } else {
        flash('error', 'Invalid customer action.');
    }
    redirect('customers.php');
}

$search = trim((string) ($_GET['q'] ?? ''));
$term = '%' . $search . '%';
$statement = $pdo->prepare(
    'SELECT customer.id, customer.name, customer.phone, customer.email, customer.address,
            customer.created_at, COUNT(sale.id) AS sale_count,
            COALESCE(SUM(sale.total), 0) AS total_spent
     FROM customers AS customer
     LEFT JOIN sales AS sale ON sale.customer_id = customer.id
     WHERE customer.name LIKE ? OR COALESCE(customer.phone, \'\') LIKE ?
        OR COALESCE(customer.email, \'\') LIKE ?
     GROUP BY customer.id, customer.name, customer.phone, customer.email,
              customer.address, customer.created_at
     ORDER BY customer.name
     LIMIT 250'
);
$statement->execute([$term, $term, $term]);
$customers = $statement->fetchAll();

$editCustomer = null;
if (isset($_GET['edit'])) {
    $statement = $pdo->prepare('SELECT * FROM customers WHERE id = ?');
    $statement->execute([(int) $_GET['edit']]);
    $editCustomer = $statement->fetch() ?: null;
}

$historyCustomer = null;
$history = [];
if (isset($_GET['history'])) {
    $statement = $pdo->prepare('SELECT id, name FROM customers WHERE id = ?');
    $statement->execute([(int) $_GET['history']]);
    $historyCustomer = $statement->fetch() ?: null;
    if ($historyCustomer) {
        $statement = $pdo->prepare(
            'SELECT id, customer_name, total, created_at
             FROM sales WHERE customer_id = ? ORDER BY id DESC LIMIT 100'
        );
        $statement->execute([$historyCustomer['id']]);
        $history = $statement->fetchAll();
    }
}

$pageTitle = 'Customers';
require __DIR__ . '/includes/header.php';
?>
<div class="page-heading">
    <div><span class="eyebrow">Customer relationships</span><h1>Customers</h1><p class="page-subtitle">Maintain customer details and review their purchase history. Walk-in sales remain available.</p></div>
</div>
<section class="form-card">
    <h2><?= $editCustomer ? 'Update customer' : 'Add customer' ?></h2>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="<?= $editCustomer ? 'update' : 'create' ?>">
        <?php if ($editCustomer): ?><input type="hidden" name="id" value="<?= (int) $editCustomer['id'] ?>"><?php endif; ?>
        <div class="form-grid">
            <p><label for="customer-name">Name</label><input id="customer-name" name="name" maxlength="150" required value="<?= e($editCustomer['name'] ?? '') ?>"></p>
            <p><label for="customer-phone">Phone</label><input id="customer-phone" name="phone" maxlength="40" value="<?= e($editCustomer['phone'] ?? '') ?>"></p>
            <p><label for="customer-email">Email</label><input id="customer-email" type="email" name="email" maxlength="190" value="<?= e($editCustomer['email'] ?? '') ?>"></p>
            <p><label for="customer-address">Address</label><input id="customer-address" name="address" maxlength="255" value="<?= e($editCustomer['address'] ?? '') ?>"></p>
        </div>
        <div class="actions">
            <button type="submit"><?= $editCustomer ? 'Save customer' : 'Add customer' ?></button>
            <?php if ($editCustomer): ?><a class="button secondary" href="customers.php">Cancel</a><?php endif; ?>
        </div>
    </form>
</section>
<?php if (isset($_GET['history'])): ?>
<section class="panel">
    <div class="section-heading">
        <div><span class="eyebrow">Purchase history</span><h2><?= e($historyCustomer['name'] ?? 'Customer not found') ?></h2></div>
    </div>
    <?php if ($historyCustomer): ?>
        <table>
            <thead><tr><th>Invoice</th><th>Date</th><th>Customer name on sale</th><th>Total</th></tr></thead>
            <tbody><?php foreach ($history as $sale): ?>
                <tr><td>#<?= (int) $sale['id'] ?></td><td><?= e($sale['created_at']) ?></td><td><?= e($sale['customer_name'] ?: 'Walk-in') ?></td><td><?= e(money($sale['total'])) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$history): ?><tr><td colspan="4" class="muted">No linked sales for this customer yet.</td></tr><?php endif; ?></tbody>
        </table>
    <?php endif; ?>
</section>
<?php endif; ?>
<section class="panel">
    <div class="section-heading"><div><span class="eyebrow">Directory</span><h2>Customer records</h2></div></div>
    <form method="get" class="actions customer-search">
        <label class="sr-only" for="customer-search">Search customers</label>
        <input id="customer-search" type="search" name="q" placeholder="Search name, phone, or email" value="<?= e($search) ?>">
        <button type="submit">Search</button>
        <?php if ($search !== ''): ?><a href="customers.php">Clear</a><?php endif; ?>
    </form>
    <div class="table-scroll"><table>
        <thead><tr><th>Name</th><th>Phone</th><th>Email</th><th>Purchases</th><th>Total spent</th><th>Actions</th></tr></thead>
        <tbody><?php foreach ($customers as $customer): ?>
            <tr>
                <td><strong><?= e($customer['name']) ?></strong></td><td><?= e($customer['phone'] ?: '—') ?></td>
                <td><?= e($customer['email'] ?: '—') ?></td><td><?= number_format((int) $customer['sale_count']) ?></td>
                <td><?= e(money($customer['total_spent'])) ?></td>
                <td class="actions"><a href="customers.php?edit=<?= (int) $customer['id'] ?>">Edit</a><a href="customers.php?history=<?= (int) $customer['id'] ?>">History</a></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$customers): ?><tr><td colspan="6" class="muted">No customers found.</td></tr><?php endif; ?></tbody>
    </table></div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
