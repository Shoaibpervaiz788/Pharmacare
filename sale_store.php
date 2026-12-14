<?php
require_once __DIR__ . '/includes/functions.php';
require_role(['Cashier']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('sales.php');
}
verify_csrf();

$medicineIds = $_POST['medicine_id'] ?? [];
$quantities = $_POST['quantity'] ?? [];
$customer = trim((string) ($_POST['customer_name'] ?? ''));
$customerIdInput = trim((string) ($_POST['customer_id'] ?? ''));
$customerId = $customerIdInput === '' ? null : filter_var($customerIdInput, FILTER_VALIDATE_INT);
$discount = filter_var($_POST['discount'] ?? '0', FILTER_VALIDATE_FLOAT);
$method = (string) ($_POST['payment_method'] ?? '');

if (!is_array($medicineIds) || !is_array($quantities) || count($medicineIds) === 0 ||
    count($medicineIds) > 100 || count($medicineIds) !== count($quantities) ||
    ($customerIdInput !== '' && ($customerId === false || $customerId < 1)) ||
    $discount === false || $discount < 0 || strlen($customer) > 150 ||
    !in_array($method, ['Cash', 'Card', 'Mobile'], true)) {
    flash('error', 'Check the sale details and try again.');
    redirect('sales.php');
}

$customerId = $customerId === false ? null : $customerId;
if ($customerId !== null) {
    $customerQuery = $pdo->prepare('SELECT name FROM customers WHERE id = ?');
    $customerQuery->execute([$customerId]);
    $registeredCustomer = $customerQuery->fetchColumn();
    if ($registeredCustomer === false) {
        flash('error', 'Select a valid customer record.');
        redirect('sales.php');
    }
    $customer = (string) $registeredCustomer;
}

$lines = [];
foreach ($medicineIds as $index => $medicineId) {
    $medicineId = filter_var($medicineId, FILTER_VALIDATE_INT);
    $quantity = filter_var($quantities[$index] ?? null, FILTER_VALIDATE_INT);
    if ($medicineId === false || $medicineId < 1 || $quantity === false || $quantity < 1) {
        flash('error', 'Each sale line must have a valid medicine and positive quantity.');
        redirect('sales.php');
    }
    $lines[] = ['medicine_id' => $medicineId, 'quantity' => $quantity];
}

$pdo->beginTransaction();
try {
    $lockMedicine = $pdo->prepare(
        'SELECT id, name, unit_price FROM medicines
         WHERE id = ? AND is_active = 1
         FOR UPDATE'
    );
    $lockBatches = $pdo->prepare(
        'SELECT id, unit_cost, quantity
         FROM medicine_batches
         WHERE medicine_id = ? AND quantity > 0
           AND (expiry_date IS NULL OR expiry_date >= CURDATE())
         ORDER BY (expiry_date IS NULL), expiry_date, id
         FOR UPDATE'
    );
    $decrementBatch = $pdo->prepare(
        'UPDATE medicine_batches SET quantity = quantity - ? WHERE id = ? AND quantity >= ?'
    );
    $saleLines = [];
    $affectedMedicines = [];
    $subtotal = 0.0;
    foreach ($lines as $line) {
        $lockMedicine->execute([$line['medicine_id']]);
        $medicine = $lockMedicine->fetch();
        if (!$medicine) {
            throw new DomainException('A selected medicine is unavailable, expired, or has insufficient stock.');
        }
        $lockBatches->execute([$medicine['id']]);
        $remaining = $line['quantity'];
        foreach ($lockBatches->fetchAll() as $batch) {
            if ($remaining === 0) {
                break;
            }
            $allocated = min($remaining, (int) $batch['quantity']);
            if ($allocated < 1) {
                continue;
            }
            $decrementBatch->execute([$allocated, $batch['id'], $allocated]);
            if ($decrementBatch->rowCount() !== 1) {
                throw new DomainException('Stock changed while the sale was being prepared. Please try again.');
            }
            $lineTotal = round((float) $medicine['unit_price'] * $allocated, 2);
            $subtotal += $lineTotal;
            $saleLines[] = [
                'medicine_id' => (int) $medicine['id'],
                'batch_id' => (int) $batch['id'],
                'quantity' => $allocated,
                'unit_price' => (float) $medicine['unit_price'],
                'unit_cost' => (float) $batch['unit_cost'],
                'line_total' => $lineTotal,
            ];
            $remaining -= $allocated;
        }
        if ($remaining > 0) {
            throw new DomainException('A selected medicine is expired or has insufficient unexpired stock.');
        }
        $affectedMedicines[(int) $medicine['id']] = true;
    }

    $subtotal = round($subtotal, 2);
    $discount = round((float) $discount, 2);
    if ($discount > $subtotal) {
        throw new DomainException('Discount cannot exceed the sale subtotal.');
    }
    $total = round($subtotal - $discount, 2);
    $taxRate = (float) app_setting('tax_rate', '0');
    $taxAmount = calculate_tax_amount($total, $taxRate);
    $total = round($total + $taxAmount, 2);
    $statement = $pdo->prepare(
        'INSERT INTO sales (customer_id, customer_name, created_by, subtotal, discount, tax_rate, tax_amount, total)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $statement->execute([
        $customerId, $customer ?: null, current_user()['id'],
        $subtotal, $discount, $taxRate, $taxAmount, $total,
    ]);
    $saleId = (int) $pdo->lastInsertId();

    $insertItem = $pdo->prepare(
        'INSERT INTO sale_items (sale_id, medicine_id, quantity, unit_price, line_total, batch_id, unit_cost_at_sale)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $insertMovement = $pdo->prepare(
        'INSERT INTO inventory_movements
         (medicine_id, batch_id, movement_type, quantity_delta, reference_type, reference_id, reason, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($saleLines as $line) {
        $insertItem->execute([
            $saleId,
            $line['medicine_id'],
            $line['quantity'],
            $line['unit_price'],
            $line['line_total'],
            $line['batch_id'],
            $line['unit_cost'],
        ]);
        $insertMovement->execute([
            $line['medicine_id'],
            $line['batch_id'],
            'sale',
            -$line['quantity'],
            'sale',
            $saleId,
            'Stock sold on invoice #' . $saleId . '.',
            current_user()['id'],
        ]);
    }
    $payment = $pdo->prepare('INSERT INTO payments (sale_id, amount, method) VALUES (?, ?, ?)');
    $payment->execute([$saleId, $total, $method]);
    $syncStock = $pdo->prepare(
        'UPDATE medicines
         SET quantity = (SELECT COALESCE(SUM(quantity), 0) FROM medicine_batches WHERE medicine_id = ?),
             expiry_date = (SELECT MIN(expiry_date) FROM medicine_batches
                            WHERE medicine_id = ? AND quantity > 0 AND expiry_date IS NOT NULL)
         WHERE id = ?'
    );
    foreach (array_keys($affectedMedicines) as $medicineId) {
        $syncStock->execute([$medicineId, $medicineId, $medicineId]);
    }
    log_activity('sale_created', 'sale', $saleId, 'Sale completed with FEFO batch allocation.');
    $pdo->commit();
    redirect('sales.php?invoice=' . $saleId);
} catch (DomainException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('error', $exception->getMessage());
    redirect('sales.php');
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $exception;
}
