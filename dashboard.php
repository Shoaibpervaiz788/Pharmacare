<?php
require_once __DIR__ . '/includes/functions.php';
require_login();

$monthStart = date('Y-m-01');
$nextMonth = date('Y-m-01', strtotime('+1 month', strtotime($monthStart)));
$chartStart = date('Y-m-01', strtotime('-5 months', strtotime($monthStart)));
$weekStart = date('Y-m-d', strtotime('-6 days'));

$stats = [
    'medicines' => (int) $pdo->query('SELECT COUNT(*) FROM medicines WHERE is_active = 1')->fetchColumn(),
    'stock_units' => (int) $pdo->query('SELECT COALESCE(SUM(quantity), 0) FROM medicines WHERE is_active = 1')->fetchColumn(),
    'low_stock' => (int) $pdo->query(
        'SELECT COUNT(*) FROM medicines WHERE is_active = 1 AND quantity <= low_stock_threshold'
    )->fetchColumn(),
    'expired' => (int) $pdo->query(
        'SELECT COUNT(DISTINCT medicine_id) FROM medicine_batches
         WHERE quantity > 0 AND expiry_date < CURDATE()'
    )->fetchColumn(),
    'near_expiry' => (int) $pdo->query(
        'SELECT COUNT(DISTINCT medicine_id) FROM medicine_batches
         WHERE quantity > 0 AND expiry_date >= CURDATE()
           AND expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)'
    )->fetchColumn(),
    'suppliers' => (int) $pdo->query('SELECT COUNT(*) FROM suppliers WHERE is_active = 1')->fetchColumn(),
    'customers' => (int) $pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn(),
];

$statement = $pdo->prepare(
    'SELECT COALESCE(SUM(total - tax_amount), 0)
     FROM sales
     WHERE created_at >= CURDATE() AND created_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)'
);
$statement->execute();
$stats['today_sales'] = (float) $statement->fetchColumn();

$statement = $pdo->prepare(
    'SELECT COALESCE(SUM(total - tax_amount), 0)
     FROM sales
     WHERE created_at >= ? AND created_at < ?'
);
$statement->execute([$monthStart, $nextMonth]);
$stats['monthly_revenue'] = (float) $statement->fetchColumn();

$statement = $pdo->prepare(
    'SELECT COALESCE(SUM(
         sale_item.line_total - sale_item.quantity * sale_item.unit_cost_at_sale -
         CASE WHEN sale.subtotal > 0
              THEN sale.discount * sale_item.line_total / sale.subtotal
              ELSE 0 END
     ), 0)
     FROM sales AS sale
     JOIN sale_items AS sale_item ON sale_item.sale_id = sale.id
     WHERE sale.created_at >= ? AND sale.created_at < ?
       AND sale_item.unit_cost_at_sale IS NOT NULL'
);
$statement->execute([$monthStart, $nextMonth]);
$stats['estimated_profit'] = (float) $statement->fetchColumn();

$statement = $pdo->prepare(
    'SELECT DATE_FORMAT(created_at, "%Y-%m") AS month_key,
            SUM(total - tax_amount) AS revenue
     FROM sales
     WHERE created_at >= ? AND created_at < ?
     GROUP BY DATE_FORMAT(created_at, "%Y-%m")'
);
$statement->execute([$chartStart, $nextMonth]);
$revenueByMonth = [];
foreach ($statement->fetchAll() as $row) {
    $revenueByMonth[$row['month_key']] = (float) $row['revenue'];
}

$statement = $pdo->prepare(
    'SELECT DATE_FORMAT(sale.created_at, "%Y-%m") AS month_key,
            SUM(
                sale_item.line_total - sale_item.quantity * sale_item.unit_cost_at_sale -
                CASE WHEN sale.subtotal > 0
                     THEN sale.discount * sale_item.line_total / sale.subtotal
                     ELSE 0 END
            ) AS profit
     FROM sales AS sale
     JOIN sale_items AS sale_item ON sale_item.sale_id = sale.id
     WHERE sale.created_at >= ? AND sale.created_at < ?
       AND sale_item.unit_cost_at_sale IS NOT NULL
     GROUP BY DATE_FORMAT(sale.created_at, "%Y-%m")'
);
$statement->execute([$chartStart, $nextMonth]);
$profitByMonth = [];
foreach ($statement->fetchAll() as $row) {
    $profitByMonth[$row['month_key']] = (float) $row['profit'];
}

$chartData = [];
$maxRevenue = 0.0;
$maxProfit = 0.0;
for ($offset = 5; $offset >= 0; $offset--) {
    $timestamp = strtotime('-' . $offset . ' months', strtotime($monthStart));
    $monthKey = date('Y-m', $timestamp);
    $revenue = $revenueByMonth[$monthKey] ?? 0.0;
    $profit = $profitByMonth[$monthKey] ?? 0.0;
    $chartData[] = ['label' => date('M', $timestamp), 'revenue' => $revenue, 'profit' => $profit];
    $maxRevenue = max($maxRevenue, $revenue);
    $maxProfit = max($maxProfit, $profit);
}
$maxRevenue = max($maxRevenue, 1.0);
$maxProfit = max($maxProfit, 1.0);

$statement = $pdo->prepare(
    'SELECT DATE(created_at) AS sale_day, SUM(total - tax_amount) AS revenue
     FROM sales
     WHERE created_at >= ? AND created_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
     GROUP BY DATE(created_at)'
);
$statement->execute([$weekStart]);
$dailyRevenue = [];
foreach ($statement->fetchAll() as $row) {
    $dailyRevenue[$row['sale_day']] = (float) $row['revenue'];
}
$weeklySales = [];
$maxDailySales = 0.0;
$weeklyRevenue = 0.0;
for ($offset = 6; $offset >= 0; $offset--) {
    $day = date('Y-m-d', strtotime('-' . $offset . ' days'));
    $revenue = $dailyRevenue[$day] ?? 0.0;
    $weeklySales[] = ['label' => date('D', strtotime($day)), 'date' => $day, 'revenue' => $revenue];
    $weeklyRevenue += $revenue;
    $maxDailySales = max($maxDailySales, $revenue);
}
$maxDailySales = max($maxDailySales, 1.0);

$recentSales = $pdo->query(
    'SELECT s.id, s.customer_name, s.total, s.created_at, u.name AS cashier
     FROM sales s JOIN users u ON u.id = s.created_by
     ORDER BY s.id DESC LIMIT 8'
)->fetchAll();
$lowStockItems = $pdo->query(
    'SELECT name, quantity, low_stock_threshold, unit
     FROM medicines
     WHERE is_active = 1 AND quantity <= low_stock_threshold
     ORDER BY quantity ASC, name
     LIMIT 6'
)->fetchAll();
$expiryItems = $pdo->query(
    'SELECT m.name, b.batch_number, b.quantity, b.expiry_date, m.unit
     FROM medicine_batches AS b
     JOIN medicines AS m ON m.id = b.medicine_id
     WHERE m.is_active = 1 AND b.quantity > 0 AND b.expiry_date IS NOT NULL
       AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)
     ORDER BY b.expiry_date, m.name
     LIMIT 6'
)->fetchAll();
$topMedicines = $pdo->query(
    'SELECT m.name, m.unit, SUM(si.quantity) AS units_sold,
            SUM(si.line_total - CASE WHEN s.subtotal > 0
                THEN s.discount * si.line_total / s.subtotal ELSE 0 END) AS revenue
     FROM sale_items AS si
     JOIN medicines AS m ON m.id = si.medicine_id
     JOIN sales AS s ON s.id = si.sale_id
     WHERE s.created_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
     GROUP BY m.id, m.name, m.unit
     ORDER BY units_sold DESC, m.name
     LIMIT 5'
)->fetchAll();

$statCards = [
    ['label' => 'Total medicines', 'value' => number_format($stats['medicines']), 'note' => 'Active catalog items', 'tone' => 'blue', 'icon' => 'm10 3H7a4 4 0 0 0-4 4v3h18V7a4 4 0 0 0-4-4h-3v18h3a4 4 0 0 0 4-4v-3H3v3a4 4 0 0 0 4 4h3z'],
    ['label' => 'Stock units', 'value' => number_format($stats['stock_units']), 'note' => 'Units across active stock', 'tone' => 'blue', 'icon' => 'm3 7 9-4 9 4-9 4-9-4Zm0 0v10l9 4 9-4V7M12 11v10'],
    ['label' => "Today's revenue", 'value' => money($stats['today_sales']), 'note' => 'Before sales tax', 'tone' => 'teal', 'icon' => 'M12 2v20m5-15.5C17 4.6 14.8 3.5 12 3.5c-3 0-5.2 1.4-5.2 3.7 0 5.4 10.4 2.7 10.4 8.3 0 2.4-2.2 4-5.3 4-2.8 0-5.2-1.1-5.9-3.3'],
    ['label' => 'Monthly revenue', 'value' => money($stats['monthly_revenue']), 'note' => date('F Y'), 'tone' => 'blue', 'icon' => 'M4 19V5m0 14h16M8 15l3-4 3 2 5-7'],
    ['label' => 'Estimated profit', 'value' => money($stats['estimated_profit']), 'note' => 'Only sales with recorded batch cost', 'tone' => 'teal', 'icon' => 'M12 2v20m5-15.5C17 4.6 14.8 3.5 12 3.5c-3 0-5.2 1.4-5.2 3.7 0 5.4 10.4 2.7 10.4 8.3 0 2.4-2.2 4-5.3 4-2.8 0-5.2-1.1-5.9-3.3'],
    ['label' => 'Low-stock medicines', 'value' => number_format($stats['low_stock']), 'note' => 'At or below reorder level', 'tone' => 'amber', 'icon' => 'M12 3 2.8 19a1.4 1.4 0 0 0 1.2 2h16a1.4 1.4 0 0 0 1.2-2L12 3zM12 9v5m0 3h.01'],
    ['label' => 'Medicines with expired stock', 'value' => number_format($stats['expired']), 'note' => 'Remove expired batches from sale', 'tone' => 'red', 'icon' => 'M8 3h8v3a4 4 0 0 1-8 0V3zm8 18H8v-3a4 4 0 0 1 8 0v3zM5 3l14 18'],
    ['label' => 'Near-expiry medicines', 'value' => number_format($stats['near_expiry']), 'note' => 'Expiry within 90 days', 'tone' => 'amber', 'icon' => 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18Zm0 5v4l3 2'],
    ['label' => 'Active suppliers', 'value' => number_format($stats['suppliers']), 'note' => 'Available for purchasing', 'tone' => 'blue', 'icon' => 'M3 6h12v12H3zM15 10h4l3 3v5h-7zM7.5 19a2 2 0 1 0 0 .01M18.5 19a2 2 0 1 0 0 .01'],
    ['label' => 'Customers', 'value' => number_format($stats['customers']), 'note' => 'Registered customer records', 'tone' => 'blue', 'icon' => 'M9 8a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 13v-2a7 7 0 0 1 14 0v2m1-13a4 4 0 0 1 0 8m2 2a5 5 0 0 1 3 5'],
];

$pageTitle = 'Dashboard';
require __DIR__ . '/includes/header.php';
?>
<div class="page-heading">
    <div>
        <span class="eyebrow">Pharmacy overview</span>
        <h1>Good day, <?= e(explode(' ', trim(current_user()['name']))[0]) ?></h1>
        <p class="page-subtitle">A clear view of your pharmacy’s operations for today.</p>
    </div>
    <span class="date-chip"><?= e(date('l, d M Y')) ?></span>
</div>
<section class="welcome-panel">
    <div class="welcome-copy">
        <span class="welcome-kicker">Your pharmacy, at a glance</span>
        <h2>Better care starts with a clear view.</h2>
        <p>Manage inventory, review important stock alerts, and keep daily sales moving — all from one place.</p>
        <div class="welcome-actions">
            <?php if (in_array(current_user()['role'], ['Admin', 'Cashier'], true)): ?>
                <a class="button welcome-primary" href="sales.php">Create a sale <span aria-hidden="true">&rarr;</span></a>
            <?php endif; ?>
            <a class="button welcome-secondary" href="inventory.php">View inventory</a>
        </div>
    </div>
    <div class="welcome-photo">
        <img src="assets/pharmacy-interior.jpg" alt="Bright, modern pharmacy with medicine shelves">
        <div class="welcome-photo-caption"><span aria-hidden="true">+</span><span><strong>Care, organized.</strong><small>Your pharmacy workspace</small></span></div>
    </div>
</section>
<section class="card-grid dashboard-stats" aria-label="Pharmacy statistics">
    <?php foreach ($statCards as $card): ?>
        <article class="card stat-card stat-<?= e($card['tone']) ?>">
            <div class="stat-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="<?= e($card['icon']) ?>"/></svg></div>
            <div class="stat-content"><span><?= e($card['label']) ?></span><strong><?= e($card['value']) ?></strong><small><?= e($card['note']) ?></small></div>
        </article>
    <?php endforeach; ?>
</section>
<section class="dashboard-chart-grid" aria-label="Sales and profit trends">
    <section class="panel chart-panel">
        <div class="section-heading">
            <div><span class="eyebrow">Last seven days</span><h2>Weekly sales</h2></div>
            <strong class="chart-total"><?= e(money($weeklyRevenue)) ?></strong>
        </div>
        <div class="chart-bars weekly-chart-bars">
            <?php foreach ($weeklySales as $point):
                $height = max(0, min(100, (int) round($point['revenue'] / $maxDailySales * 100)));
            ?>
                <div class="chart-column" title="<?= e($point['date'] . ': ' . money($point['revenue'])) ?>">
                    <span class="chart-value"><?= e(number_format($point['revenue'], 0)) ?></span>
                    <div class="chart-bar-track"><span class="chart-bar chart-bar-revenue" style="--bar-height: <?= $height ?>%"></span></div>
                    <span class="chart-month"><?= e($point['label']) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php foreach ([
        ['title' => 'Monthly revenue', 'key' => 'revenue', 'maximum' => $maxRevenue, 'tone' => 'revenue'],
        ['title' => 'Estimated gross profit', 'key' => 'profit', 'maximum' => $maxProfit, 'tone' => 'profit'],
    ] as $chart): ?>
        <section class="panel chart-panel">
            <div class="section-heading"><div><span class="eyebrow">Last six months</span><h2><?= e($chart['title']) ?></h2></div></div>
            <div class="chart-bars">
                <?php foreach ($chartData as $point):
                    $height = max(0, min(100, (int) round($point[$chart['key']] / $chart['maximum'] * 100)));
                ?>
                    <div class="chart-column">
                        <span class="chart-value"><?= e(money($point[$chart['key']])) ?></span>
                        <div class="chart-bar-track"><span class="chart-bar chart-bar-<?= e($chart['tone']) ?>" style="--bar-height: <?= $height ?>%"></span></div>
                        <span class="chart-month"><?= e($point['label']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
</section>
<section class="dashboard-list-grid">
    <section class="panel">
        <div class="section-heading"><div><span class="eyebrow">Action needed</span><h2>Low-stock alerts</h2></div><a class="text-link" href="inventory.php">View inventory</a></div>
        <table>
            <thead><tr><th>Medicine</th><th>Stock</th><th>Threshold</th></tr></thead>
            <tbody><?php foreach ($lowStockItems as $item): ?>
                <tr><td><?= e($item['name']) ?></td><td class="danger-text"><?= number_format((int) $item['quantity']) ?> <?= e($item['unit']) ?></td><td><?= number_format((int) $item['low_stock_threshold']) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$lowStockItems): ?><tr><td colspan="3" class="muted">No medicines are below their stock threshold.</td></tr><?php endif; ?></tbody>
        </table>
    </section>
    <section class="panel">
        <div class="section-heading"><div><span class="eyebrow">Expiry monitoring</span><h2>Expiry alerts</h2></div><a class="text-link" href="inventory.php">Review batches</a></div>
        <table>
            <thead><tr><th>Medicine</th><th>Batch</th><th>Units</th><th>Expiry</th></tr></thead>
            <tbody><?php foreach ($expiryItems as $item): ?>
                <tr><td><?= e($item['name']) ?></td><td><?= e($item['batch_number']) ?></td><td><?= number_format((int) $item['quantity']) ?> <?= e($item['unit']) ?></td>
                    <td class="<?= $item['expiry_date'] < date('Y-m-d') ? 'danger-text' : '' ?>"><?= e($item['expiry_date']) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$expiryItems): ?><tr><td colspan="4" class="muted">No batches are expired or near expiry.</td></tr><?php endif; ?></tbody>
        </table>
    </section>
</section>
<section class="dashboard-list-grid">
    <section class="panel">
        <div class="section-heading"><div><span class="eyebrow">Latest activity</span><h2>Recent sales</h2></div>
            <?php if (in_array(current_user()['role'], ['Admin', 'Cashier'], true)): ?><a class="text-link" href="sales.php">View sales</a><?php endif; ?>
        </div>
        <div class="table-scroll"><table class="dashboard-sales-table">
            <thead><tr><th>Invoice</th><th>Customer</th><th>Cashier</th><th>Date</th><th>Total</th></tr></thead>
            <tbody><?php foreach ($recentSales as $sale): ?>
                <tr>
                    <td><span class="invoice-number"><?php if (in_array(current_user()['role'], ['Admin', 'Cashier'], true)): ?>
                        <a href="sales.php?invoice=<?= (int) $sale['id'] ?>">#<?= (int) $sale['id'] ?></a>
                        <?php else: ?>#<?= (int) $sale['id'] ?><?php endif; ?></span></td>
                    <td><?= e($sale['customer_name'] ?: 'Walk-in') ?></td><td><?= e($sale['cashier']) ?></td>
                    <td><?= e(date('d M Y, g:i A', strtotime($sale['created_at']))) ?></td><td class="sale-total"><?= e(money($sale['total'])) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$recentSales): ?><tr><td colspan="5" class="muted">No sales recorded yet.</td></tr><?php endif; ?></tbody>
        </table></div>
    </section>
    <section class="panel">
        <div class="section-heading"><div><span class="eyebrow">Popular items</span><h2>Top-selling medicines</h2></div></div>
        <table>
            <thead><tr><th>Medicine</th><th>Units sold</th><th>Revenue</th></tr></thead>
            <tbody><?php foreach ($topMedicines as $item): ?>
                <tr><td><?= e($item['name']) ?></td><td><?= number_format((int) $item['units_sold']) ?> <?= e($item['unit']) ?></td><td><?= e(money($item['revenue'])) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$topMedicines): ?><tr><td colspan="3" class="muted">No completed sales in the last 30 days.</td></tr><?php endif; ?></tbody>
        </table>
    </section>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
