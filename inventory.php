<?php
require_once __DIR__ . '/includes/functions.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_role(['Pharmacist']);
    verify_csrf();
    $medicineId = filter_var($_POST['medicine_id'] ?? null, FILTER_VALIDATE_INT);
    $batchIdInput = trim((string) ($_POST['batch_id'] ?? ''));
    $batchId = $batchIdInput === '' ? null : filter_var($batchIdInput, FILTER_VALIDATE_INT);
    $quantityChange = filter_var($_POST['quantity_change'] ?? null, FILTER_VALIDATE_INT);
    $batchNumber = trim((string) ($_POST['batch_number'] ?? ''));
    $manufacturingDate = trim((string) ($_POST['manufacturing_date'] ?? ''));
    $expiryDate = trim((string) ($_POST['expiry_date'] ?? ''));
    $reason = trim((string) ($_POST['reason'] ?? ''));
    $validDate = static function (string $date): bool {
        $parsed = DateTime::createFromFormat('!Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    };

    if ($medicineId === false || $medicineId < 1 || $quantityChange === false || $quantityChange === 0 ||
        ($batchIdInput !== '' && ($batchId === false || $batchId < 1)) ||
        strlen($reason) < 3 || strlen($reason) > 255 ||
        ($manufacturingDate !== '' && !$validDate($manufacturingDate)) ||
        ($expiryDate !== '' && !$validDate($expiryDate)) ||
        ($manufacturingDate !== '' && $expiryDate !== '' && $manufacturingDate > $expiryDate) ||
        ($quantityChange > 0 && ($batchNumber === '' || strlen($batchNumber) > 100 || $batchId !== null)) ||
        ($quantityChange < 0 && $batchId === null)) {
        flash('error', 'Enter a medicine, non-zero quantity change, reason, and valid batch details.');
        redirect('inventory.php');
    }

    $pdo->beginTransaction();
    try {
        $medicineQuery = $pdo->prepare(
            'SELECT id, purchase_price FROM medicines WHERE id = ? AND is_active = 1 FOR UPDATE'
        );
        $medicineQuery->execute([$medicineId]);
        $medicine = $medicineQuery->fetch();
        if (!$medicine) {
            throw new DomainException('Select an active medicine.');
        }

        if ($quantityChange > 0) {
            if ($expiryDate !== '' && $expiryDate < date('Y-m-d')) {
                throw new DomainException('New stock cannot be added with an expiry date in the past.');
            }
            $batchInsert = $pdo->prepare(
                'INSERT INTO medicine_batches
                 (medicine_id, batch_number, manufacturing_date, expiry_date, unit_cost, quantity)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $batchInsert->execute([
                $medicineId,
                $batchNumber,
                $manufacturingDate ?: null,
                $expiryDate ?: null,
                $medicine['purchase_price'],
                $quantityChange,
            ]);
            $batchId = (int) $pdo->lastInsertId();
        } else {
            $batchQuery = $pdo->prepare(
                'SELECT id, quantity FROM medicine_batches
                 WHERE id = ? AND medicine_id = ? FOR UPDATE'
            );
            $batchQuery->execute([$batchId, $medicineId]);
            $batch = $batchQuery->fetch();
            if (!$batch || (int) $batch['quantity'] < abs($quantityChange)) {
                throw new DomainException('The selected batch does not have enough stock for this reduction.');
            }
            $batchUpdate = $pdo->prepare(
                'UPDATE medicine_batches SET quantity = quantity - ? WHERE id = ? AND quantity >= ?'
            );
            $reduction = abs($quantityChange);
            $batchUpdate->execute([$reduction, $batchId, $reduction]);
            if ($batchUpdate->rowCount() !== 1) {
                throw new DomainException('Stock changed during the adjustment. Please try again.');
            }
        }

        $movement = $pdo->prepare(
            'INSERT INTO inventory_movements
             (medicine_id, batch_id, movement_type, quantity_delta, reference_type, reason, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $movement->execute([
            $medicineId,
            $batchId,
            'adjustment',
            $quantityChange,
            'manual_adjustment',
            $reason,
            current_user()['id'],
        ]);
        $syncStock = $pdo->prepare(
            'UPDATE medicines
             SET quantity = (SELECT COALESCE(SUM(quantity), 0) FROM medicine_batches WHERE medicine_id = ?),
                 expiry_date = (SELECT MIN(expiry_date) FROM medicine_batches
                                WHERE medicine_id = ? AND quantity > 0 AND expiry_date IS NOT NULL)
             WHERE id = ?'
        );
        $syncStock->execute([$medicineId, $medicineId, $medicineId]);
        log_activity('inventory_adjusted', 'medicine', $medicineId, $reason);
        $pdo->commit();
        flash('success', 'Inventory adjustment recorded.');
    } catch (DomainException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('error', $exception->getMessage());
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
    redirect('inventory.php');
}

$medicines = $pdo->query(
    'SELECT id, name, unit, quantity FROM medicines WHERE is_active = 1 ORDER BY name'
)->fetchAll();
$search = trim((string) ($_GET['q'] ?? ''));
$searchTerm = '%' . $search . '%';
$batchQuery = $pdo->prepare(
    'SELECT b.id, b.medicine_id, b.batch_number, b.manufacturing_date, b.expiry_date,
            b.quantity, b.unit_cost, m.name, m.sku, m.barcode, m.unit,
            m.low_stock_threshold, m.quantity AS total_quantity
     FROM medicine_batches AS b
     JOIN medicines AS m ON m.id = b.medicine_id
     WHERE m.is_active = 1
       AND (m.name LIKE ? OR COALESCE(m.sku, \'\') LIKE ?
            OR COALESCE(m.barcode, \'\') LIKE ? OR b.batch_number LIKE ?)
     ORDER BY (b.expiry_date IS NULL), b.expiry_date, m.name, b.id'
);
$batchQuery->execute([$searchTerm, $searchTerm, $searchTerm, $searchTerm]);
$batches = $batchQuery->fetchAll();
$movementQuery = $pdo->prepare(
    'SELECT movement.movement_type, movement.quantity_delta, movement.reason,
            movement.reference_type, movement.reference_id, movement.created_at,
            medicine.name AS medicine_name, batch.batch_number, user.name AS staff_name
     FROM inventory_movements AS movement
     JOIN medicines AS medicine ON medicine.id = movement.medicine_id
     LEFT JOIN medicine_batches AS batch ON batch.id = movement.batch_id
     LEFT JOIN users AS user ON user.id = movement.created_by
     WHERE medicine.name LIKE ? OR COALESCE(medicine.sku, \'\') LIKE ?
        OR COALESCE(medicine.barcode, \'\') LIKE ? OR COALESCE(batch.batch_number, \'\') LIKE ?
     ORDER BY movement.id DESC
     LIMIT 50'
);
$movementQuery->execute([$searchTerm, $searchTerm, $searchTerm, $searchTerm]);
$movements = $movementQuery->fetchAll();

$pageTitle = 'Inventory';
require __DIR__ . '/includes/header.php';
?>
<div class="page-heading">
    <div><span class="eyebrow">Stock control</span><h1>Inventory</h1><p class="page-subtitle">Track batch quantities, expiry dates, and every stock movement.</p></div>
</div>
<?php if (in_array(current_user()['role'], ['Admin', 'Pharmacist'], true)): ?>
<section class="panel">
    <div class="section-heading"><div><span class="eyebrow">Manual stock correction</span><h2>Adjust inventory</h2></div></div>
    <p class="muted">Use a positive quantity to receive a separately tracked batch, or a negative quantity to reduce a selected batch.</p>
    <form method="post" class="form-grid">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <p><label for="adjust-medicine">Medicine</label><select id="adjust-medicine" name="medicine_id" required><option value="">Select medicine</option>
            <?php foreach ($medicines as $medicine): ?><option value="<?= (int) $medicine['id'] ?>"><?= e($medicine['name']) ?> (<?= (int) $medicine['quantity'] ?> <?= e($medicine['unit']) ?>)</option><?php endforeach; ?>
        </select></p>
        <p><label for="adjust-quantity">Quantity change (+ or -)</label><input id="adjust-quantity" type="number" name="quantity_change" step="1" required></p>
        <p><label for="adjust-batch">Existing batch (for reductions)</label><select id="adjust-batch" name="batch_id"><option value="">Create new batch for addition</option>
            <?php foreach ($batches as $batch): ?>
                <option value="<?= (int) $batch['id'] ?>"><?= e($batch['name']) ?> · <?= e($batch['batch_number']) ?> · <?= (int) $batch['quantity'] ?> <?= e($batch['unit']) ?></option>
            <?php endforeach; ?>
        </select></p>
        <p><label for="adjust-batch-number">New batch number (for additions)</label><input id="adjust-batch-number" name="batch_number" maxlength="100"></p>
        <p><label for="adjust-manufacturing">Manufacturing date (optional)</label><input id="adjust-manufacturing" type="date" name="manufacturing_date"></p>
        <p><label for="adjust-expiry">Expiry date (optional)</label><input id="adjust-expiry" type="date" name="expiry_date"></p>
        <p><label for="adjust-reason">Reason</label><input id="adjust-reason" name="reason" maxlength="255" required></p>
        <p class="form-actions"><span></span><button type="submit">Save adjustment</button></p>
    </form>
</section>
<?php endif; ?>
<section class="panel">
    <div class="section-heading"><div><span class="eyebrow">Batch-level stock</span><h2>Current inventory</h2></div></div>
    <form method="get" class="actions inventory-search">
        <label class="sr-only" for="inventory-search">Search inventory by medicine, SKU, barcode, or batch</label>
        <input id="inventory-search" type="search" name="q" placeholder="Search medicine, SKU, barcode, or batch" value="<?= e($search) ?>">
        <button type="submit">Search</button>
        <?php if ($search !== ''): ?><a class="button secondary" href="inventory.php">Clear</a><?php endif; ?>
    </form>
    <div class="table-scroll"><table>
        <thead><tr><th>Medicine</th><th>SKU / barcode</th><th>Batch</th><th>Manufactured</th><th>Expires</th><th>Batch units</th><th>Medicine total</th><th>Unit cost</th><th>Status</th></tr></thead>
        <tbody><?php foreach ($batches as $batch):
            $expiry = $batch['expiry_date'];
            $expired = $expiry && $expiry < date('Y-m-d');
            $nearExpiry = $expiry && !$expired && $expiry <= date('Y-m-d', strtotime('+90 days'));
            $low = (int) $batch['total_quantity'] <= (int) $batch['low_stock_threshold'];
        ?>
            <tr>
                <td><?= e($batch['name']) ?> <span class="muted">(<?= e($batch['unit']) ?>)</span></td>
                <td><?= e($batch['sku'] ?: ($batch['barcode'] ?: '—')) ?></td>
                <td><?= e($batch['batch_number']) ?></td>
                <td><?= e($batch['manufacturing_date'] ?: '—') ?></td>
                <td><?= e($expiry ?: 'Not set') ?></td>
                <td><?= number_format((int) $batch['quantity']) ?></td>
                <td><?= number_format((int) $batch['total_quantity']) ?></td>
                <td><?= e(money($batch['unit_cost'])) ?></td>
                <td><?php if ($expired): ?><span class="status-badge is-inactive">Expired</span>
                    <?php elseif ($nearExpiry): ?><span class="status-badge is-inactive">Near expiry</span>
                    <?php elseif ($low): ?><span class="status-badge is-inactive">Low stock</span>
                    <?php else: ?><span class="status-badge is-active">In stock</span><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$batches): ?><tr><td colspan="9" class="muted"><?= $search !== '' ? 'No inventory matches this search.' : 'No inventory batches found.' ?></td></tr><?php endif; ?></tbody>
    </table></div>
</section>
<section class="panel">
    <div class="section-heading"><div><span class="eyebrow">Audit trail</span><h2>Recent stock movements</h2></div></div>
    <div class="table-scroll"><table>
        <thead><tr><th>Type</th><th>Medicine</th><th>Batch</th><th>Change</th><th>Reference</th><th>Reason</th><th>Staff</th><th>Date</th></tr></thead>
        <tbody><?php foreach ($movements as $movement): ?>
            <tr>
                <td><?= e(ucfirst($movement['movement_type'])) ?></td>
                <td><?= e($movement['medicine_name']) ?></td>
                <td><?= e($movement['batch_number'] ?: '—') ?></td>
                <td class="<?= (int) $movement['quantity_delta'] < 0 ? 'danger-text' : '' ?>"><?= (int) $movement['quantity_delta'] ?></td>
                <td><?= e($movement['reference_type'] ? $movement['reference_type'] . ' #' . ($movement['reference_id'] ?? '') : '—') ?></td>
                <td><?= e($movement['reason'] ?: '—') ?></td>
                <td><?= e($movement['staff_name'] ?: 'System') ?></td>
                <td><?= e($movement['created_at']) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$movements): ?><tr><td colspan="8" class="muted"><?= $search !== '' ? 'No matching stock movements found.' : 'No stock movements recorded.' ?></td></tr><?php endif; ?></tbody>
    </table></div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
