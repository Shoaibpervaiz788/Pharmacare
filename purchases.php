<?php
require_once __DIR__ . '/includes/functions.php';
require_role([]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $supplierId = filter_var($_POST['supplier_id'] ?? null, FILTER_VALIDATE_INT);
    $medicineIds = $_POST['medicine_id'] ?? [];
    $quantities = $_POST['quantity'] ?? [];
    $costs = $_POST['unit_cost'] ?? [];
    $batchNumbers = $_POST['batch_number'] ?? [];
    $manufacturingDates = $_POST['manufacturing_date'] ?? [];
    $expiries = $_POST['expiry_date'] ?? [];

    if ($supplierId === false || $supplierId < 1 || !is_array($medicineIds) ||
        !is_array($quantities) || !is_array($costs) || !is_array($batchNumbers) ||
        !is_array($manufacturingDates) || !is_array($expiries) ||
        count($medicineIds) < 1 || count($medicineIds) !== count($quantities) ||
        count($medicineIds) > 100 || count($medicineIds) !== count($costs) ||
        count($medicineIds) !== count($batchNumbers) || count($medicineIds) !== count($manufacturingDates) ||
        count($medicineIds) !== count($expiries)) {
        flash('error', 'Enter a supplier and at least one valid purchase line.');
        redirect('purchases.php');
    }

    $supplierCheck = $pdo->prepare('SELECT id FROM suppliers WHERE id = ? AND is_active = 1');
    $supplierCheck->execute([$supplierId]);
    if (!$supplierCheck->fetch()) {
        flash('error', 'Select an active supplier.');
        redirect('purchases.php');
    }

    $lines = [];
    foreach ($medicineIds as $index => $medicineId) {
        $medicineId = filter_var($medicineId, FILTER_VALIDATE_INT);
        $quantity = filter_var($quantities[$index] ?? null, FILTER_VALIDATE_INT);
        $cost = filter_var($costs[$index] ?? null, FILTER_VALIDATE_FLOAT);
        $batchNumber = trim((string) ($batchNumbers[$index] ?? ''));
        $manufacturingDate = trim((string) ($manufacturingDates[$index] ?? ''));
        $expiry = trim((string) ($expiries[$index] ?? ''));
        $validDate = static function (string $date): bool {
            $parsed = DateTime::createFromFormat('!Y-m-d', $date);
            return $parsed !== false && $parsed->format('Y-m-d') === $date;
        };
        if ($medicineId === false || $medicineId < 1 || $quantity === false || $quantity < 1 ||
            $cost === false || $cost < 0 || $batchNumber === '' || strlen($batchNumber) > 100 ||
            ($manufacturingDate !== '' && !$validDate($manufacturingDate)) ||
            ($expiry !== '' && !$validDate($expiry)) ||
            ($manufacturingDate !== '' && $expiry !== '' && $manufacturingDate > $expiry)) {
            flash('error', 'Each purchase line needs a medicine, positive quantity, valid cost, batch number, and valid dates.');
            redirect('purchases.php');
        }
        $lines[] = [
            'medicine_id' => $medicineId,
            'quantity' => $quantity,
            'cost' => round((float) $cost, 2),
            'batch_number' => $batchNumber,
            'manufacturing_date' => $manufacturingDate ?: null,
            'expiry' => $expiry ?: null,
        ];
    }

    $pdo->beginTransaction();
    try {
        $total = 0.0;
        foreach ($lines as &$line) {
            $check = $pdo->prepare('SELECT id FROM medicines WHERE id = ? AND is_active = 1 FOR UPDATE');
            $check->execute([$line['medicine_id']]);
            if (!$check->fetch()) {
                throw new DomainException('A selected medicine is no longer active.');
            }
            $line['line_total'] = round($line['quantity'] * $line['cost'], 2);
            $total += $line['line_total'];
        }
        unset($line);
        $total = round($total, 2);

        $statement = $pdo->prepare('INSERT INTO purchases (supplier_id, created_by, total) VALUES (?, ?, ?)');
        $statement->execute([$supplierId, current_user()['id'], $total]);
        $purchaseId = (int) $pdo->lastInsertId();
        $insertItem = $pdo->prepare(
            'INSERT INTO purchase_items (purchase_id, medicine_id, quantity, unit_cost, line_total, expiry_date, batch_id)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $insertBatch = $pdo->prepare(
            'INSERT INTO medicine_batches (medicine_id, batch_number, manufacturing_date, expiry_date, unit_cost, quantity)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $insertMovement = $pdo->prepare(
            'INSERT INTO inventory_movements
             (medicine_id, batch_id, movement_type, quantity_delta, reference_type, reference_id, reason, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $syncStock = $pdo->prepare(
            'UPDATE medicines
             SET quantity = (SELECT COALESCE(SUM(quantity), 0) FROM medicine_batches WHERE medicine_id = ?),
                 expiry_date = (SELECT MIN(expiry_date) FROM medicine_batches
                                WHERE medicine_id = ? AND quantity > 0 AND expiry_date IS NOT NULL),
                 purchase_price = ?
             WHERE id = ?'
        );
        foreach ($lines as $line) {
            $insertBatch->execute([
                $line['medicine_id'],
                $line['batch_number'],
                $line['manufacturing_date'],
                $line['expiry'],
                $line['cost'],
                $line['quantity'],
            ]);
            $batchId = (int) $pdo->lastInsertId();
            $insertItem->execute([
                $purchaseId,
                $line['medicine_id'],
                $line['quantity'],
                $line['cost'],
                $line['line_total'],
                $line['expiry'],
                $batchId,
            ]);
            $insertMovement->execute([
                $line['medicine_id'],
                $batchId,
                'purchase',
                $line['quantity'],
                'purchase',
                $purchaseId,
                'Stock received against purchase #' . $purchaseId . '.',
                current_user()['id'],
            ]);
            $syncStock->execute([
                $line['medicine_id'],
                $line['medicine_id'],
                $line['cost'],
                $line['medicine_id'],
            ]);
        }
        log_activity('purchase_created', 'purchase', $purchaseId, 'Purchase recorded with batch-level stock.');
        $pdo->commit();
        flash('success', 'Purchase #' . $purchaseId . ' recorded and stock updated.');
        redirect('purchases.php');
    } catch (DomainException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('error', $exception->getMessage());
        redirect('purchases.php');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

$suppliers = $pdo->query('SELECT id, name FROM suppliers WHERE is_active = 1 ORDER BY name')->fetchAll();
$medicines = $pdo->query('SELECT id, name FROM medicines WHERE is_active = 1 ORDER BY name')->fetchAll();
$purchases = $pdo->query(
    'SELECT p.id, p.total, p.created_at, s.name AS supplier, u.name AS created_by,
            COUNT(pi.id) AS line_count
     FROM purchases p
     JOIN suppliers s ON s.id = p.supplier_id
     JOIN users u ON u.id = p.created_by
     LEFT JOIN purchase_items pi ON pi.purchase_id = p.id
     GROUP BY p.id, p.total, p.created_at, s.name, u.name
     ORDER BY p.id DESC LIMIT 100'
)->fetchAll();

$pageTitle = 'Purchases';
require __DIR__ . '/includes/header.php';
?>
<h1>Purchase management</h1>
<?php if (!$suppliers): ?><div class="notice error">Add an active supplier before recording a purchase.</div><?php else: ?>
<section class="form-card">
    <h2>Record purchase</h2>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <p><label>Supplier</label><select name="supplier_id" required><option value="">Select supplier</option>
            <?php foreach ($suppliers as $supplier): ?><option value="<?= (int) $supplier['id'] ?>"><?= e($supplier['name']) ?></option><?php endforeach; ?>
        </select></p>
        <?php if (!$medicines): ?><p class="muted">Add active medicines before recording purchases.</p><?php else: ?>
        <div class="table-scroll"><table class="line-items" id="purchase-lines"><thead><tr><th>Medicine</th><th>Quantity</th><th>Unit cost</th><th>Batch no.</th><th>Manufactured</th><th>Expiry</th><th></th></tr></thead>
            <tbody><tr>
                <td><select name="medicine_id[]" required><option value="">Select medicine</option><?php foreach ($medicines as $medicine): ?><option value="<?= (int) $medicine['id'] ?>"><?= e($medicine['name']) ?></option><?php endforeach; ?></select></td>
                <td><input type="number" name="quantity[]" min="1" value="1" required></td>
                <td><input type="number" name="unit_cost[]" min="0" step="0.01" required></td>
                <td><input name="batch_number[]" maxlength="100" required></td>
                <td><input type="date" name="manufacturing_date[]"></td>
                <td><input type="date" name="expiry_date[]"></td>
                <td><button type="button" class="danger" data-remove-row="#purchase-lines tbody tr">Remove</button></td>
            </tr></tbody>
        </table></div>
        <template id="purchase-line-template"><tr>
            <td><select name="medicine_id[]" required><option value="">Select medicine</option><?php foreach ($medicines as $medicine): ?><option value="<?= (int) $medicine['id'] ?>"><?= e($medicine['name']) ?></option><?php endforeach; ?></select></td>
            <td><input type="number" name="quantity[]" min="1" value="1" required></td>
            <td><input type="number" name="unit_cost[]" min="0" step="0.01" required></td>
            <td><input name="batch_number[]" maxlength="100" required></td>
            <td><input type="date" name="manufacturing_date[]"></td>
            <td><input type="date" name="expiry_date[]"></td>
            <td><button type="button" class="danger" data-remove-row="#purchase-lines tbody tr">Remove</button></td>
        </tr></template>
        <p><button type="button" class="secondary" data-add-row="#purchase-lines" data-template="#purchase-line-template">Add line</button>
            <button type="submit">Record purchase</button></p>
        <?php endif; ?>
    </form>
</section>
<?php endif; ?>
<section class="panel"><h2>Recent purchases</h2>
    <table><thead><tr><th>Purchase</th><th>Supplier</th><th>Recorded by</th><th>Line items</th><th>Date</th><th>Total</th></tr></thead>
        <tbody><?php foreach ($purchases as $purchase): ?><tr>
            <td>#<?= (int) $purchase['id'] ?></td><td><?= e($purchase['supplier']) ?></td><td><?= e($purchase['created_by']) ?></td>
            <td><?= (int) $purchase['line_count'] ?></td><td><?= e($purchase['created_at']) ?></td><td><?= e(money($purchase['total'])) ?></td>
        </tr><?php endforeach; ?>
        <?php if (!$purchases): ?><tr><td colspan="6" class="muted">No purchases recorded.</td></tr><?php endif; ?></tbody>
    </table>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
