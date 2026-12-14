<?php
require_once __DIR__ . '/includes/functions.php';
require_login();

$notifications = [];
$addNotification = static function (
    string $type,
    string $title,
    string $message,
    string $createdAt,
    string $url,
    string $tone = 'info'
) use (&$notifications): void {
    $notifications[] = [
        'type' => $type,
        'title' => $title,
        'message' => $message,
        'created_at' => $createdAt,
        'url' => $url,
        'tone' => $tone,
    ];
};

$lowStockItems = $pdo->query(
    'SELECT id, name, quantity, low_stock_threshold, unit
     FROM medicines
     WHERE is_active = 1 AND quantity <= low_stock_threshold
     ORDER BY quantity, name LIMIT 50'
)->fetchAll();
foreach ($lowStockItems as $medicine) {
    $addNotification(
        'Inventory',
        'Low stock',
        $medicine['name'] . ': ' . number_format((int) $medicine['quantity']) . ' ' .
            $medicine['unit'] . ' remaining (reorder level ' .
            number_format((int) $medicine['low_stock_threshold']) . ').',
        date('Y-m-d H:i:s'),
        'inventory.php?q=' . rawurlencode($medicine['name']),
        'warning'
    );
}

$expiryItems = $pdo->query(
    'SELECT medicine.name, batch.batch_number, batch.quantity, batch.expiry_date
     FROM medicine_batches AS batch
     JOIN medicines AS medicine ON medicine.id = batch.medicine_id
     WHERE medicine.is_active = 1 AND batch.quantity > 0
       AND batch.expiry_date IS NOT NULL
       AND batch.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)
     ORDER BY batch.expiry_date, medicine.name LIMIT 100'
)->fetchAll();
foreach ($expiryItems as $batch) {
    $expired = $batch['expiry_date'] < date('Y-m-d');
    $addNotification(
        'Expiry',
        $expired ? 'Expired medicine batch' : 'Medicine nearing expiry',
        $batch['name'] . ' · batch ' . $batch['batch_number'] . ' · ' .
            number_format((int) $batch['quantity']) . ' units · expires ' . $batch['expiry_date'] . '.',
        $batch['expiry_date'] . ' 00:00:00',
        'inventory.php?q=' . rawurlencode($batch['batch_number']),
        $expired ? 'danger' : 'warning'
    );
}

$userRole = current_user()['role'];
if (in_array($userRole, ['Admin', 'Cashier', 'Manager'], true)) {
    $recentSales = $pdo->query(
        'SELECT sale.id, sale.customer_name, sale.total, sale.created_at,
                COALESCE(customer.name, sale.customer_name, \'Walk-in\') AS customer
         FROM sales AS sale
         LEFT JOIN customers AS customer ON customer.id = sale.customer_id
         WHERE sale.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
         ORDER BY sale.created_at DESC LIMIT 30'
    )->fetchAll();
    foreach ($recentSales as $sale) {
        $salesUrl = $userRole === 'Manager'
            ? 'reports.php?start=' . rawurlencode(date('Y-m-d', strtotime($sale['created_at']))) .
                '&end=' . rawurlencode(date('Y-m-d', strtotime($sale['created_at'])))
            : 'sales.php?invoice=' . (int) $sale['id'];
        $addNotification(
            'Sales',
            'Sale #' . (int) $sale['id'] . ' completed',
            $sale['customer'] . ' · ' . money($sale['total']) . '.',
            $sale['created_at'],
            $salesUrl
        );
    }
}

if ($userRole === 'Admin') {
    $recentPurchases = $pdo->query(
        'SELECT purchase.id, purchase.total, purchase.created_at, supplier.name AS supplier
         FROM purchases AS purchase
         JOIN suppliers AS supplier ON supplier.id = purchase.supplier_id
         WHERE purchase.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
         ORDER BY purchase.created_at DESC LIMIT 30'
    )->fetchAll();
    foreach ($recentPurchases as $purchase) {
        $addNotification(
            'Purchases',
            'Purchase #' . (int) $purchase['id'] . ' recorded',
            $purchase['supplier'] . ' · ' . money($purchase['total']) . '.',
            $purchase['created_at'],
            'purchases.php'
        );
    }
}

$recentAdjustments = $pdo->query(
    "SELECT movement.quantity_delta, movement.reason, movement.created_at,
            medicine.name AS medicine, batch.batch_number
     FROM inventory_movements AS movement
     JOIN medicines AS medicine ON medicine.id = movement.medicine_id
     LEFT JOIN medicine_batches AS batch ON batch.id = movement.batch_id
     WHERE movement.movement_type = 'adjustment'
       AND movement.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
     ORDER BY movement.created_at DESC LIMIT 30"
)->fetchAll();
foreach ($recentAdjustments as $movement) {
    $addNotification(
        'Inventory',
        'Inventory adjustment',
        $movement['medicine'] . ' · ' . ($movement['batch_number'] ?: 'batch not set') .
            ' · ' . ((int) $movement['quantity_delta'] > 0 ? '+' : '') .
            (int) $movement['quantity_delta'] . ' units · ' .
            ($movement['reason'] ?: 'No reason provided') . '.',
        $movement['created_at'],
        'inventory.php?q=' . rawurlencode($movement['medicine'])
    );
}

usort(
    $notifications,
    static fn (array $left, array $right): int =>
        strcmp($right['created_at'], $left['created_at'])
);
$notifications = array_slice($notifications, 0, 100);

$pageTitle = 'Notifications';
require __DIR__ . '/includes/header.php';
?>
<div class="page-heading">
    <div><span class="eyebrow">Live inventory and activity</span><h1>Notifications</h1><p class="page-subtitle">Current stock and expiry alerts, plus sales, purchases, and adjustments from the last 24 hours. Counts are live, not unread.</p></div>
    <span class="date-chip"><?= number_format(notification_count()) ?> active</span>
</div>
<section class="notification-list" aria-label="Recent alerts and activity">
    <?php foreach ($notifications as $notification): ?>
        <article class="notification-card notification-<?= e($notification['tone']) ?>">
            <span class="notification-icon" aria-hidden="true"><?= $notification['tone'] === 'danger' ? '!' : ($notification['tone'] === 'warning' ? '!' : '•') ?></span>
            <div class="notification-copy">
                <div class="notification-meta"><span><?= e($notification['type']) ?></span>
                    <?php if ($notification['title'] === 'Low stock'): ?><span>Active now</span>
                    <?php elseif ($notification['type'] === 'Expiry'): ?><time datetime="<?= e(date('Y-m-d', strtotime($notification['created_at']))) ?>">Expiry <?= e(date('d M Y', strtotime($notification['created_at']))) ?></time>
                    <?php else: ?><time datetime="<?= e(date(DATE_ATOM, strtotime($notification['created_at']))) ?>"><?= e(date('d M Y, g:i A', strtotime($notification['created_at']))) ?></time><?php endif; ?>
                </div>
                <h2><?= e($notification['title']) ?></h2>
                <p><?= e($notification['message']) ?></p>
            </div>
            <a class="button secondary" href="<?= e($notification['url']) ?>">Review</a>
        </article>
    <?php endforeach; ?>
    <?php if (!$notifications): ?>
        <div class="panel notification-empty"><span class="notification-empty-icon" aria-hidden="true">✓</span><h2>You’re all caught up</h2><p>No current stock or expiry alerts, and no recent activity to review.</p></div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
