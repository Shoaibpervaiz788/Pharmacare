<?php
require_once __DIR__ . '/includes/functions.php';
require_role(['Cashier']);

if (isset($_GET['invoice'])) {
    $invoiceId = (int) $_GET['invoice'];
    $statement = $pdo->prepare(
        'SELECT s.*, u.name AS cashier, p.method AS payment_method
         FROM sales s JOIN users u ON u.id = s.created_by
         LEFT JOIN payments p ON p.sale_id = s.id
         WHERE s.id = ?'
    );
    $statement->execute([$invoiceId]);
    $invoice = $statement->fetch();
    if (!$invoice) {
        http_response_code(404);
        exit('Invoice not found.');
    }
    $statement = $pdo->prepare(
        'SELECT si.quantity, si.unit_price, si.line_total, m.name, m.unit
         FROM sale_items si JOIN medicines m ON m.id = si.medicine_id
         WHERE si.sale_id = ? ORDER BY si.id'
    );
    $statement->execute([$invoiceId]);
    $items = $statement->fetchAll();

    $pageTitle = 'Invoice #' . $invoiceId;
    require __DIR__ . '/includes/header.php';
    ?>
    <div class="page-heading no-print">
        <h1>Invoice #<?= $invoiceId ?></h1>
        <button type="button" onclick="window.print()">Print invoice</button>
    </div>
    <section class="panel receipt-layout receipt-<?= e(app_setting('receipt_format', 'standard')) ?>">
        <?php if ($logo = app_setting('pharmacy_logo_path')): ?><img class="receipt-logo" src="<?= e($logo) ?>" alt=""><?php endif; ?>
        <h1><?= e(app_setting('pharmacy_name', 'PharmaCare')) ?></h1>
        <?php if ($address = app_setting('pharmacy_address')): ?><p><?= e($address) ?></p><?php endif; ?>
        <?php if ($phone = app_setting('pharmacy_phone')): ?><p><?= e($phone) ?></p><?php endif; ?>
        <p>Invoice #<?= $invoiceId ?><br>Issued: <?= e($invoice['created_at']) ?><br>Cashier: <?= e($invoice['cashier']) ?>
            <br>Customer: <?= e($invoice['customer_name'] ?: 'Walk-in') ?></p>
        <table>
            <thead><tr><th>Medicine</th><th>Quantity</th><th>Unit price</th><th>Total</th></tr></thead>
            <tbody><?php foreach ($items as $item): ?>
                <tr><td><?= e($item['name']) ?></td><td><?= (int) $item['quantity'] ?> <?= e($item['unit']) ?></td>
                    <td><?= e(money($item['unit_price'])) ?></td><td><?= e(money($item['line_total'])) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table>
        <p class="right">Subtotal: <?= e(money($invoice['subtotal'])) ?><br>
            Discount: <?= e(money($invoice['discount'])) ?><br>
            Tax (<?= e(number_format((float) $invoice['tax_rate'], 2)) ?>%): <?= e(money($invoice['tax_amount'])) ?><br>
            <strong>Amount paid: <?= e(money($invoice['total'])) ?></strong><br>
            Payment: <?= e($invoice['payment_method'] ?? '—') ?></p>
        <?php if ($footer = app_setting('invoice_footer', '')): ?><p class="invoice-footer"><?= e($footer) ?></p><?php endif; ?>
    </section>
    <?php
    require __DIR__ . '/includes/footer.php';
    exit;
}

$sales = $pdo->query(
    'SELECT s.id, s.customer_name, s.total, s.created_at, u.name AS cashier
     FROM sales s JOIN users u ON u.id = s.created_by ORDER BY s.id DESC LIMIT 100'
)->fetchAll();
$medicines = $pdo->query(
    'SELECT m.id, m.name, m.barcode, m.unit,
            (SELECT COALESCE(SUM(b.quantity), 0)
             FROM medicine_batches AS b
             WHERE b.medicine_id = m.id AND b.quantity > 0
               AND (b.expiry_date IS NULL OR b.expiry_date >= CURDATE())) AS quantity,
            m.unit_price
     FROM medicines AS m
     WHERE m.is_active = 1
       AND EXISTS (
           SELECT 1 FROM medicine_batches AS b
           WHERE b.medicine_id = m.id AND b.quantity > 0
             AND (b.expiry_date IS NULL OR b.expiry_date >= CURDATE())
       )
     ORDER BY m.name'
)->fetchAll();
$customers = $pdo->query('SELECT id, name, phone FROM customers ORDER BY name LIMIT 500')->fetchAll();
$taxRate = (float) app_setting('tax_rate', '0');

$pageTitle = 'Sales and billing';
require __DIR__ . '/includes/header.php';
?>
<div class="page-heading">
    <div><span class="eyebrow">Point of sale</span><h1>Sales and billing</h1><p class="page-subtitle">Create accurate invoices and review recent transactions.</p></div>
</div>
<section class="form-card pos-card">
    <div class="section-heading"><div><span class="eyebrow">New transaction</span><h2>Create a bill</h2></div></div>
    <?php if (!$medicines): ?><p class="muted">No in-stock, unexpired medicines are currently available to sell.</p><?php else: ?>
    <form method="post" action="sale_store.php" data-pos-form data-currency="<?= e(app_setting('currency', 'PKR')) ?>" data-tax-rate="<?= e(number_format($taxRate, 2, '.', '')) ?>">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <div class="form-grid">
            <p><label for="customer-id">Customer record (optional)</label><select id="customer-id" name="customer_id"><option value="">Walk-in customer</option>
                <?php foreach ($customers as $customer): ?>
                    <option value="<?= (int) $customer['id'] ?>"><?= e($customer['name']) ?><?= $customer['phone'] ? ' · ' . e($customer['phone']) : '' ?></option>
                <?php endforeach; ?>
            </select></p>
            <p><label for="customer-name">Walk-in name (optional)</label><input id="customer-name" name="customer_name" maxlength="150"></p>
            <p><label>Payment method</label><select name="payment_method"><option>Cash</option><option>Card</option><option>Mobile</option></select></p>
            <p><label for="sale-discount">Discount amount</label><input id="sale-discount" type="number" step="0.01" min="0" name="discount" value="0.00"></p>
        </div>
        <p><label for="medicine-search">Search medicine or scan barcode</label><input id="medicine-search" type="search" data-medicine-search autocomplete="off" placeholder="Type a medicine name or scan its barcode"></p>
        <div class="table-scroll"><table class="line-items pos-lines" id="sale-lines">
            <thead><tr><th>Medicine</th><th>Quantity</th><th>Line total</th><th></th></tr></thead>
            <tbody><tr data-pos-line>
                <td><select class="pos-medicine-select" name="medicine_id[]" required><option value="">Select medicine</option><?php foreach ($medicines as $medicine): ?>
                    <option value="<?= (int) $medicine['id'] ?>" data-barcode="<?= e($medicine['barcode'] ?? '') ?>" data-price="<?= e($medicine['unit_price']) ?>"><?= e($medicine['name']) ?> — <?= e(money($medicine['unit_price'])) ?> (stock <?= (int) $medicine['quantity'] ?>)</option>
                <?php endforeach; ?></select></td>
                <td><input type="number" name="quantity[]" min="1" value="1" required></td>
                <td data-line-total><?= e(money(0)) ?></td>
                <td><button class="danger" type="button" data-remove-row="#sale-lines tbody tr">Remove</button></td>
            </tr></tbody>
        </table></div>
        <template id="sale-line-template"><tr data-pos-line>
            <td><select class="pos-medicine-select" name="medicine_id[]" required><option value="">Select medicine</option><?php foreach ($medicines as $medicine): ?>
                <option value="<?= (int) $medicine['id'] ?>" data-barcode="<?= e($medicine['barcode'] ?? '') ?>" data-price="<?= e($medicine['unit_price']) ?>"><?= e($medicine['name']) ?> — <?= e(money($medicine['unit_price'])) ?> (stock <?= (int) $medicine['quantity'] ?>)</option>
            <?php endforeach; ?></select></td>
            <td><input type="number" name="quantity[]" min="1" value="1" required></td>
            <td data-line-total><?= e(money(0)) ?></td>
            <td><button class="danger" type="button" data-remove-row="#sale-lines tbody tr">Remove</button></td>
        </tr></template>
        <div class="pos-summary" aria-live="polite">
            <div><span>Subtotal</span><strong data-subtotal><?= e(money(0)) ?></strong></div>
            <div><span>Discount</span><strong data-discount-total><?= e(money(0)) ?></strong></div>
            <div><span>Tax (<?= e(number_format($taxRate, 2)) ?>%)</span><strong data-tax-total><?= e(money(0)) ?></strong></div>
            <div class="pos-grand-total"><span>Grand total</span><strong data-grand-total><?= e(money(0)) ?></strong></div>
        </div>
        <p><button type="button" class="secondary" data-add-row="#sale-lines" data-template="#sale-line-template">Add line</button>
            <button type="submit">Complete sale</button></p>
    </form>
    <?php endif; ?>
</section>
<section class="panel">
    <h2>Recent sales</h2>
    <table><thead><tr><th>Invoice</th><th>Customer</th><th>Cashier</th><th>Date</th><th>Total</th></tr></thead>
        <tbody><?php foreach ($sales as $sale): ?>
            <tr><td><a href="sales.php?invoice=<?= (int) $sale['id'] ?>">#<?= (int) $sale['id'] ?></a></td>
                <td><?= e($sale['customer_name'] ?: 'Walk-in') ?></td><td><?= e($sale['cashier']) ?></td>
                <td><?= e($sale['created_at']) ?></td><td><?= e(money($sale['total'])) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$sales): ?><tr><td colspan="5" class="muted">No sales recorded.</td></tr><?php endif; ?></tbody>
    </table>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
