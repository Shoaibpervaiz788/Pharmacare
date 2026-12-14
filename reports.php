<?php
require_once __DIR__ . '/includes/functions.php';
require_role(['Manager']);

$today = date('Y-m-d');
$defaultStart = date('Y-m-01');
$start = (string) ($_GET['start'] ?? $defaultStart);
$end = (string) ($_GET['end'] ?? $today);
$validDate = static function (string $date): bool {
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
};
if (!$validDate($start) || !$validDate($end) || $start > $end) {
    http_response_code(400);
    exit('Select a valid report date range.');
}

$rangeSql = 'created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)';
$export = (string) ($_GET['export'] ?? '');
if ($export !== '') {
    $exports = [
        'sales' => [
            'filename' => 'sales.csv',
            'headers' => ['Invoice', 'Date', 'Customer', 'Subtotal', 'Discount', 'Tax rate %', 'Tax', 'Total', 'Cashier'],
            'sql' => 'SELECT s.id, s.created_at, COALESCE(c.name, s.customer_name, "Walk-in") AS customer,
                             s.subtotal, s.discount, s.tax_rate, s.tax_amount, s.total, u.name AS cashier
                      FROM sales s LEFT JOIN customers c ON c.id = s.customer_id
                      JOIN users u ON u.id = s.created_by
                      WHERE s.created_at >= ? AND s.created_at < DATE_ADD(?, INTERVAL 1 DAY)
                      ORDER BY s.created_at DESC',
        ],
        'purchases' => [
            'filename' => 'purchases.csv',
            'headers' => ['Purchase', 'Date', 'Supplier', 'Total', 'Recorded by'],
            'sql' => 'SELECT p.id, p.created_at, supplier.name AS supplier, p.total, user.name AS recorded_by
                      FROM purchases p JOIN suppliers supplier ON supplier.id = p.supplier_id
                      JOIN users user ON user.id = p.created_by
                      WHERE p.created_at >= ? AND p.created_at < DATE_ADD(?, INTERVAL 1 DAY)
                      ORDER BY p.created_at DESC',
        ],
        'inventory' => [
            'filename' => 'inventory.csv',
            'headers' => ['Medicine', 'Batch', 'Quantity', 'Unit cost', 'Expiry date', 'Stock value'],
            'sql' => 'SELECT medicine.name AS medicine, batch.batch_number, batch.quantity,
                             batch.unit_cost, batch.expiry_date,
                             batch.quantity * batch.unit_cost AS stock_value
                      FROM medicine_batches batch JOIN medicines medicine ON medicine.id = batch.medicine_id
                      WHERE medicine.is_active = 1 ORDER BY medicine.name, batch.expiry_date, batch.id',
            'dated' => false,
        ],
        'profit' => [
            'filename' => 'estimated-profit.csv',
            'headers' => ['Date', 'Invoices with cost data', 'Net sales', 'Estimated cost of goods', 'Estimated profit'],
            'sql' => 'SELECT DATE(s.created_at) AS sale_date, COUNT(*) AS invoices,
                             SUM(s.total - s.tax_amount) AS net_sales,
                             SUM(costs.cost_of_goods) AS estimated_cost,
                             SUM(s.total - s.tax_amount - costs.cost_of_goods) AS estimated_profit
                      FROM sales s
                      JOIN (
                          SELECT sale_id, SUM(quantity * unit_cost_at_sale) AS cost_of_goods
                          FROM sale_items
                          GROUP BY sale_id
                          HAVING COUNT(*) = COUNT(unit_cost_at_sale)
                      ) costs ON costs.sale_id = s.id
                      WHERE s.created_at >= ? AND s.created_at < DATE_ADD(?, INTERVAL 1 DAY)
                      GROUP BY DATE(s.created_at) ORDER BY sale_date DESC',
        ],
    ];
    if (!isset($exports[$export])) {
        http_response_code(400);
        exit('Select a valid report export.');
    }
    $exportConfig = $exports[$export];
    $statement = $pdo->prepare($exportConfig['sql']);
    if (($exportConfig['dated'] ?? true) === false) {
        $statement->execute();
    } else {
        $statement->execute([$start, $end]);
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $exportConfig['filename'] . '"');
    header('Cache-Control: no-store');
    $output = fopen('php://output', 'w');
    if ($output === false) {
        throw new RuntimeException('Unable to open the report export stream.');
    }
    fputcsv($output, $exportConfig['headers']);
    while ($row = $statement->fetch(PDO::FETCH_NUM)) {
        $row = array_map(static function ($value) {
            if (is_string($value) && preg_match('/^\s*[=+\-@]/', $value)) {
                return "'" . $value;
            }
            return $value;
        }, $row);
        fputcsv($output, $row);
    }
    fclose($output);
    exit;
}

$statement = $pdo->prepare(
    'SELECT DATE(created_at) AS sale_date, COUNT(*) AS sale_count, SUM(total) AS total
     FROM sales WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
     GROUP BY DATE(created_at) ORDER BY sale_date DESC'
);
$statement->execute([$start, $end]);
$daily = $statement->fetchAll();

$statement = $pdo->prepare(
    'SELECT YEARWEEK(created_at, 3) AS sale_week,
            MIN(DATE(created_at)) AS week_start, MAX(DATE(created_at)) AS week_end,
            COUNT(*) AS sale_count, SUM(total) AS total
     FROM sales WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
     GROUP BY YEARWEEK(created_at, 3) ORDER BY sale_week DESC'
);
$statement->execute([$start, $end]);
$weekly = $statement->fetchAll();

$statement = $pdo->prepare(
    'SELECT DATE_FORMAT(created_at, "%Y-%m") AS sale_month, COUNT(*) AS sale_count, SUM(total) AS total
     FROM sales WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
     GROUP BY DATE_FORMAT(created_at, "%Y-%m") ORDER BY sale_month DESC'
);
$statement->execute([$start, $end]);
$monthly = $statement->fetchAll();

$statement = $pdo->prepare(
    'SELECT YEAR(created_at) AS sale_year, COUNT(*) AS sale_count, SUM(total) AS total
     FROM sales WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
     GROUP BY YEAR(created_at) ORDER BY sale_year DESC'
);
$statement->execute([$start, $end]);
$yearly = $statement->fetchAll();

$statement = $pdo->prepare(
    'SELECT DATE(s.created_at) AS sale_date, COUNT(*) AS invoice_count,
            SUM(s.total - s.tax_amount) AS net_sales, SUM(costs.cost_of_goods) AS cost_of_goods,
            SUM(s.total - s.tax_amount - costs.cost_of_goods) AS estimated_profit
     FROM sales s
     JOIN (
         SELECT sale_id, SUM(quantity * unit_cost_at_sale) AS cost_of_goods
         FROM sale_items
         GROUP BY sale_id
         HAVING COUNT(*) = COUNT(unit_cost_at_sale)
     ) costs ON costs.sale_id = s.id
     WHERE s.created_at >= ? AND s.created_at < DATE_ADD(?, INTERVAL 1 DAY)
     GROUP BY DATE(s.created_at) ORDER BY sale_date DESC'
);
$statement->execute([$start, $end]);
$profitRows = $statement->fetchAll();

$statement = $pdo->prepare(
    'SELECT medicine.name, SUM(item.quantity) AS units_sold,
            SUM(item.line_total - CASE WHEN sale.subtotal > 0
                THEN sale.discount * item.line_total / sale.subtotal ELSE 0 END) AS sales_total
     FROM sale_items item
     JOIN sales sale ON sale.id = item.sale_id
     JOIN medicines medicine ON medicine.id = item.medicine_id
     WHERE sale.created_at >= ? AND sale.created_at < DATE_ADD(?, INTERVAL 1 DAY)
     GROUP BY medicine.id, medicine.name
     ORDER BY units_sold DESC, medicine.name
     LIMIT 10'
);
$statement->execute([$start, $end]);
$topSelling = $statement->fetchAll();

$statement = $pdo->prepare(
    'SELECT supplier.name, COUNT(DISTINCT purchase.id) AS purchase_count,
            SUM(purchase.total) AS total_spend
     FROM purchases purchase
     JOIN suppliers supplier ON supplier.id = purchase.supplier_id
     WHERE purchase.created_at >= ? AND purchase.created_at < DATE_ADD(?, INTERVAL 1 DAY)
     GROUP BY supplier.id, supplier.name ORDER BY total_spend DESC'
);
$statement->execute([$start, $end]);
$supplierRows = $statement->fetchAll();

$inventorySummary = $pdo->query(
    'SELECT COUNT(DISTINCT medicine.id) AS item_count,
            COALESCE(SUM(batch.quantity), 0) AS units,
            COALESCE(SUM(batch.quantity * batch.unit_cost), 0) AS stock_value
     FROM medicines medicine
     LEFT JOIN medicine_batches batch ON batch.medicine_id = medicine.id
     WHERE medicine.is_active = 1'
)->fetch();
$expiryItems = $pdo->query(
    'SELECT medicine.name, batch.batch_number, batch.quantity, batch.expiry_date
     FROM medicine_batches batch
     JOIN medicines medicine ON medicine.id = batch.medicine_id
     WHERE medicine.is_active = 1 AND batch.quantity > 0
       AND batch.expiry_date IS NOT NULL
       AND batch.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)
     ORDER BY batch.expiry_date, medicine.name'
)->fetchAll();

$pageTitle = 'Reports';
require __DIR__ . '/includes/header.php';
?>
<div class="page-heading">
    <div><span class="eyebrow">Business overview</span><h1>Reports</h1><p class="page-subtitle">Sales, estimated profitability, purchasing, and batch inventory for the selected period.</p></div>
    <button class="secondary no-print" type="button" onclick="window.print()">Print / save as PDF</button>
</div>
<section class="panel no-print">
    <form method="get" class="form-grid">
        <p><label for="report-start">Start date</label><input id="report-start" type="date" name="start" value="<?= e($start) ?>" required></p>
        <p><label for="report-end">End date</label><input id="report-end" type="date" name="end" value="<?= e($end) ?>" required></p>
        <p class="form-actions"><span></span><button type="submit">Run reports</button></p>
    </form>
    <div class="report-exports">
        <?php foreach (['sales' => 'Sales Excel / CSV', 'purchases' => 'Purchases Excel / CSV', 'profit' => 'Profit Excel / CSV', 'inventory' => 'Inventory Excel / CSV'] as $type => $label): ?>
            <a class="button secondary" href="reports.php?<?= http_build_query(['start' => $start, 'end' => $end, 'export' => $type]) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </div>
</section>
<section class="card-grid">
    <div class="card">Active medicine types<strong><?= (int) $inventorySummary['item_count'] ?></strong></div>
    <div class="card">Units in stock<strong><?= (int) $inventorySummary['units'] ?></strong></div>
    <div class="card">Inventory value at batch cost<strong><?= e(money($inventorySummary['stock_value'])) ?></strong></div>
</section>
<section class="panel"><h2>Daily sales (<?= e($start) ?> to <?= e($end) ?>)</h2>
    <div class="table-scroll"><table><thead><tr><th>Date</th><th>Transactions</th><th>Total sales</th></tr></thead>
        <tbody><?php foreach ($daily as $row): ?><tr><td><?= e($row['sale_date']) ?></td><td><?= (int) $row['sale_count'] ?></td><td><?= e(money($row['total'])) ?></td></tr><?php endforeach; ?>
        <?php if (!$daily): ?><tr><td colspan="3" class="muted">No sales in this date range.</td></tr><?php endif; ?></tbody>
    </table></div>
</section>
<section class="panel"><h2>Weekly sales</h2>
    <div class="table-scroll"><table><thead><tr><th>Week</th><th>Week dates</th><th>Transactions</th><th>Total collected</th></tr></thead>
        <tbody><?php foreach ($weekly as $row): ?><tr><td><?= e($row['sale_week']) ?></td><td><?= e($row['week_start']) ?> – <?= e($row['week_end']) ?></td><td><?= (int) $row['sale_count'] ?></td><td><?= e(money($row['total'])) ?></td></tr><?php endforeach; ?>
        <?php if (!$weekly): ?><tr><td colspan="4" class="muted">No sales in this date range.</td></tr><?php endif; ?></tbody>
    </table></div>
</section>
<section class="panel"><h2>Monthly sales</h2>
    <div class="table-scroll"><table><thead><tr><th>Month</th><th>Transactions</th><th>Total sales</th></tr></thead>
        <tbody><?php foreach ($monthly as $row): ?><tr><td><?= e($row['sale_month']) ?></td><td><?= (int) $row['sale_count'] ?></td><td><?= e(money($row['total'])) ?></td></tr><?php endforeach; ?>
        <?php if (!$monthly): ?><tr><td colspan="3" class="muted">No sales in this date range.</td></tr><?php endif; ?></tbody>
    </table></div>
</section>
<section class="panel"><h2>Yearly sales</h2>
    <div class="table-scroll"><table><thead><tr><th>Year</th><th>Transactions</th><th>Total collected</th></tr></thead>
        <tbody><?php foreach ($yearly as $row): ?><tr><td><?= (int) $row['sale_year'] ?></td><td><?= (int) $row['sale_count'] ?></td><td><?= e(money($row['total'])) ?></td></tr><?php endforeach; ?>
        <?php if (!$yearly): ?><tr><td colspan="3" class="muted">No sales in this date range.</td></tr><?php endif; ?></tbody>
    </table></div>
</section>
<section class="panel"><h2>Estimated profit by day</h2>
    <p class="muted">Only invoices where every sale line has a recorded batch cost are included; older sales without cost snapshots are omitted.</p>
    <div class="table-scroll"><table><thead><tr><th>Date</th><th>Invoices</th><th>Net sales</th><th>Estimated cost</th><th>Estimated profit</th></tr></thead>
        <tbody><?php foreach ($profitRows as $row): ?><tr><td><?= e($row['sale_date']) ?></td><td><?= (int) $row['invoice_count'] ?></td><td><?= e(money($row['net_sales'])) ?></td><td><?= e(money($row['cost_of_goods'])) ?></td><td><?= e(money($row['estimated_profit'])) ?></td></tr><?php endforeach; ?>
        <?php if (!$profitRows): ?><tr><td colspan="5" class="muted">No sales with complete cost data in this date range.</td></tr><?php endif; ?></tbody>
    </table></div>
</section>
<section class="panel"><h2>Top-selling medicines</h2>
    <div class="table-scroll"><table><thead><tr><th>Medicine</th><th>Units sold</th><th>Sales total</th></tr></thead>
        <tbody><?php foreach ($topSelling as $item): ?><tr><td><?= e($item['name']) ?></td><td><?= (int) $item['units_sold'] ?></td><td><?= e(money($item['sales_total'])) ?></td></tr><?php endforeach; ?>
        <?php if (!$topSelling): ?><tr><td colspan="3" class="muted">No sales in this date range.</td></tr><?php endif; ?></tbody>
    </table></div>
</section>
<section class="panel"><h2>Purchases by supplier</h2>
    <div class="table-scroll"><table><thead><tr><th>Supplier</th><th>Purchases</th><th>Total spend</th></tr></thead>
        <tbody><?php foreach ($supplierRows as $row): ?><tr><td><?= e($row['name']) ?></td><td><?= (int) $row['purchase_count'] ?></td><td><?= e(money($row['total_spend'])) ?></td></tr><?php endforeach; ?>
        <?php if (!$supplierRows): ?><tr><td colspan="3" class="muted">No purchases in this date range.</td></tr><?php endif; ?></tbody>
    </table></div>
</section>
<section class="panel"><h2>Expired and near-expiry batches (within 90 days)</h2>
    <div class="table-scroll"><table><thead><tr><th>Medicine</th><th>Batch</th><th>Quantity</th><th>Expiry date</th><th>Status</th></tr></thead>
        <tbody><?php foreach ($expiryItems as $item): ?><tr>
            <td><?= e($item['name']) ?></td><td><?= e($item['batch_number']) ?></td><td><?= (int) $item['quantity'] ?></td><td><?= e($item['expiry_date']) ?></td>
            <td class="<?= $item['expiry_date'] < $today ? 'danger-text' : '' ?>"><?= $item['expiry_date'] < $today ? 'Expired' : 'Near expiry' ?></td>
        </tr><?php endforeach; ?>
        <?php if (!$expiryItems): ?><tr><td colspan="5" class="muted">No expired or near-expiry batches.</td></tr><?php endif; ?></tbody>
    </table></div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
