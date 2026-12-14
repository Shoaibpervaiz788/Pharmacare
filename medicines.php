<?php
require_once __DIR__ . '/includes/functions.php';
require_role(['Pharmacist']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $id = (int) ($_POST['id'] ?? 0);

    if ($action === 'deactivate') {
        $statement = $pdo->prepare('UPDATE medicines SET is_active = 0 WHERE id = ?');
        $statement->execute([$id]);
        log_activity('medicine_deactivated', 'medicine', $id);
        flash('success', 'Medicine deactivated.');
        redirect('medicines.php');
    }
    if (!in_array($action, ['create', 'update'], true) ||
        ($action === 'update' && $id < 1)) {
        flash('error', 'Invalid medicine action.');
        redirect('medicines.php');
    }

    $name = trim((string) ($_POST['name'] ?? ''));
    $genericName = trim((string) ($_POST['generic_name'] ?? ''));
    $brandName = trim((string) ($_POST['brand_name'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));
    $categoryId = ($_POST['category_id'] ?? '') !== '' ? (int) $_POST['category_id'] : null;
    $sku = trim((string) ($_POST['sku'] ?? ''));
    $barcode = trim((string) ($_POST['barcode'] ?? ''));
    $unit = trim((string) ($_POST['unit'] ?? 'unit'));
    $purchasePrice = filter_var($_POST['purchase_price'] ?? null, FILTER_VALIDATE_FLOAT);
    $unitPrice = filter_var($_POST['unit_price'] ?? null, FILTER_VALIDATE_FLOAT);
    $threshold = filter_var($_POST['low_stock_threshold'] ?? null, FILTER_VALIDATE_INT);
    $manufacturingDate = trim((string) ($_POST['manufacturing_date'] ?? ''));
    $quantity = $action === 'create' ? filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT) : 0;
    $batchNumber = trim((string) ($_POST['batch_number'] ?? ''));
    $expiryDate = trim((string) ($_POST['expiry_date'] ?? ''));
    $validDate = static function (string $date): bool {
        $parsed = DateTime::createFromFormat('!Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    };

    if ($name === '' || $unit === '' || $purchasePrice === false || $unitPrice === false ||
        strlen($name) > 150 || strlen($sku) > 80 || strlen($barcode) > 100 ||
        strlen($genericName) > 150 || strlen($brandName) > 150 ||
        strlen($description) > 5000 ||
        $purchasePrice < 0 || $unitPrice < 0 || $threshold === false || $threshold < 0 ||
        ($action === 'create' && ($quantity === false || $quantity < 0)) ||
        ($manufacturingDate !== '' && !$validDate($manufacturingDate)) ||
        ($action === 'create' && $quantity > 0 && ($batchNumber === '' || strlen($batchNumber) > 100)) ||
        ($action === 'create' && $expiryDate !== '' && !$validDate($expiryDate)) ||
        ($manufacturingDate !== '' && $expiryDate !== '' && $manufacturingDate > $expiryDate)) {
        flash('error', 'Enter valid medicine details, prices, stock threshold, and batch dates.');
        redirect('medicines.php');
    }

    $uploadedImagePath = null;
    $uploadedImageAbsolutePath = null;
    $image = $_FILES['image'] ?? null;
    if ($image && $image['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($image['error'] !== UPLOAD_ERR_OK || $image['size'] > 3 * 1024 * 1024 ||
            !is_uploaded_file($image['tmp_name'])) {
            flash('error', 'Medicine image upload failed. Choose an image smaller than 3 MB.');
            redirect('medicines.php');
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($image['tmp_name']);
        $imageInfo = getimagesize($image['tmp_name']);
        $extensions = ['image/jpeg' => '.jpg', 'image/png' => '.png', 'image/webp' => '.webp'];
        if (!isset($extensions[$mime]) || $imageInfo === false ||
            ($imageInfo['mime'] ?? '') !== $mime ||
            $imageInfo[0] > 5000 || $imageInfo[1] > 5000) {
            flash('error', 'Use a valid JPEG, PNG, or WebP image up to 5000 × 5000 pixels.');
            redirect('medicines.php');
        }

        $uploadDirectory = __DIR__ . '/assets/uploads/medicines';
        if (!is_dir($uploadDirectory) &&
            !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
            throw new RuntimeException('The medicine image directory could not be created.');
        }
        $filename = 'medicine-' . bin2hex(random_bytes(16)) . $extensions[$mime];
        $uploadedImageAbsolutePath = $uploadDirectory . '/' . $filename;
        if (!move_uploaded_file($image['tmp_name'], $uploadedImageAbsolutePath)) {
            throw new RuntimeException('The medicine image could not be saved.');
        }
        $uploadedImagePath = 'assets/uploads/medicines/' . $filename;
    }

    $generateSku = static function (int $medicineId) use ($pdo): string {
        $baseSku = 'MED-' . str_pad((string) $medicineId, 6, '0', STR_PAD_LEFT);
        $candidate = $baseSku;
        $suffix = 1;
        $check = $pdo->prepare('SELECT 1 FROM medicines WHERE sku = ? AND id <> ? LIMIT 1');
        do {
            $check->execute([$candidate, $medicineId]);
            if ($check->fetchColumn() === false) {
                return $candidate;
            }
            $candidate = $baseSku . '-' . $suffix++;
        } while (true);
    };

    if ($action === 'update' && $id > 0) {
        $sku = $sku ?: $generateSku($id);
        $sql = 'UPDATE medicines SET name = ?, generic_name = ?, brand_name = ?, description = ?,
                category_id = ?, sku = ?, barcode = ?, unit = ?, purchase_price = ?, unit_price = ?,
                low_stock_threshold = ?';
        $values = [
            $name, $genericName ?: null, $brandName ?: null, $description ?: null,
            $categoryId, $sku ?: null, $barcode ?: null, $unit,
            $purchasePrice, $unitPrice, $threshold,
        ];
        if ($uploadedImagePath !== null) {
            $sql .= ', image_path = ?';
            $values[] = $uploadedImagePath;
        }
        $sql .= ' WHERE id = ? AND is_active = 1';
        $values[] = $id;
        $statement = $pdo->prepare($sql);
        $statement->execute($values);
        log_activity('medicine_updated', 'medicine', $id);
        flash('success', 'Medicine updated.');
    } elseif ($action === 'create') {
        $statement = $pdo->prepare(
            'INSERT INTO medicines
             (name, generic_name, brand_name, description, image_path, category_id, sku, barcode,
              unit, purchase_price, unit_price, quantity, low_stock_threshold,
              manufacturing_date, expiry_date)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            $name, $genericName ?: null, $brandName ?: null, $description ?: null,
            $uploadedImagePath, $categoryId, $sku ?: null, $barcode ?: null, $unit,
            $purchasePrice, $unitPrice, $quantity, $threshold,
            $manufacturingDate ?: null, $expiryDate ?: null,
        ]);
        $medicineId = (int) $pdo->lastInsertId();
        if ($sku === '') {
            $sku = $generateSku($medicineId);
            $updateSku = $pdo->prepare('UPDATE medicines SET sku = ? WHERE id = ?');
            $updateSku->execute([$sku, $medicineId]);
        }
        if ($quantity > 0) {
            $batch = $pdo->prepare(
                'INSERT INTO medicine_batches
                 (medicine_id, batch_number, manufacturing_date, expiry_date, unit_cost, quantity)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $batch->execute([
                $medicineId,
                $batchNumber,
                $manufacturingDate ?: null,
                $expiryDate ?: null,
                $purchasePrice,
                $quantity,
            ]);
            $movement = $pdo->prepare(
                'INSERT INTO inventory_movements
                 (medicine_id, batch_id, movement_type, quantity_delta, reference_type, reference_id, reason, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $movement->execute([
                $medicineId,
                (int) $pdo->lastInsertId(),
                'opening',
                $quantity,
                'medicine',
                $medicineId,
                'Initial stock entered with medicine setup.',
                current_user()['id'],
            ]);
        }
        log_activity('medicine_created', 'medicine', $medicineId);
        flash('success', 'Medicine added.');
    }
    if ($uploadedImageAbsolutePath !== null && is_file($uploadedImageAbsolutePath)) {
        $savedImage = $pdo->prepare('SELECT image_path FROM medicines WHERE id = ?');
        $savedImage->execute([$action === 'update' ? $id : $medicineId]);
        if ($savedImage->fetchColumn() !== $uploadedImagePath) {
            unlink($uploadedImageAbsolutePath);
        }
    }
    redirect('medicines.php');
}

$search = trim((string) ($_GET['q'] ?? ''));
$categoryFilter = filter_var($_GET['category_id'] ?? '', FILTER_VALIDATE_INT);
$categoryFilter = $categoryFilter === false ? 0 : $categoryFilter;
$statement = $pdo->prepare(
    'SELECT m.*, c.name AS category FROM medicines m
     LEFT JOIN categories c ON c.id = m.category_id
     WHERE m.is_active = 1
       AND (? = 0 OR m.category_id = ?)
       AND (m.name LIKE ? OR COALESCE(m.generic_name, \'\') LIKE ?
            OR COALESCE(m.brand_name, \'\') LIKE ? OR COALESCE(c.name, \'\') LIKE ?
            OR COALESCE(m.sku, \'\') LIKE ? OR COALESCE(m.barcode, \'\') LIKE ?)
     ORDER BY m.name'
);
$term = '%' . $search . '%';
$statement->execute([
    $categoryFilter, $categoryFilter,
    $term, $term, $term, $term, $term, $term,
]);
$medicines = $statement->fetchAll();
$categories = $pdo->query('SELECT id, name FROM categories ORDER BY name')->fetchAll();
$viewMedicine = null;
if (isset($_GET['view'])) {
    $statement = $pdo->prepare(
        'SELECT m.*, c.name AS category
         FROM medicines m LEFT JOIN categories c ON c.id = m.category_id
         WHERE m.id = ? AND m.is_active = 1'
    );
    $statement->execute([(int) $_GET['view']]);
    $viewMedicine = $statement->fetch() ?: null;
    if ($viewMedicine) {
        $statement = $pdo->prepare(
            'SELECT batch_number, manufacturing_date, expiry_date, quantity, unit_cost
             FROM medicine_batches WHERE medicine_id = ? ORDER BY (expiry_date IS NULL), expiry_date, id'
        );
        $statement->execute([$viewMedicine['id']]);
        $viewMedicine['batches'] = $statement->fetchAll();
    }
}
$editMedicine = null;
if (isset($_GET['edit'])) {
    $statement = $pdo->prepare('SELECT * FROM medicines WHERE id = ? AND is_active = 1');
    $statement->execute([(int) $_GET['edit']]);
    $editMedicine = $statement->fetch() ?: null;
}

$pageTitle = 'Medicines';
require __DIR__ . '/includes/header.php';
?>
<h1>Medicine management</h1>
<section class="form-card">
    <h2><?= $editMedicine ? 'Update medicine' : 'Add medicine' ?></h2>
    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="<?= $editMedicine ? 'update' : 'create' ?>">
        <?php if ($editMedicine): ?><input type="hidden" name="id" value="<?= (int) $editMedicine['id'] ?>"><?php endif; ?>
        <div class="form-grid">
            <p><label for="medicine-name">Name</label><input id="medicine-name" name="name" maxlength="150" required value="<?= e($editMedicine['name'] ?? '') ?>"></p>
            <p><label for="medicine-generic">Generic name</label><input id="medicine-generic" name="generic_name" maxlength="150" value="<?= e($editMedicine['generic_name'] ?? '') ?>"></p>
            <p><label for="medicine-brand">Brand name</label><input id="medicine-brand" name="brand_name" maxlength="150" value="<?= e($editMedicine['brand_name'] ?? '') ?>"></p>
            <p><label for="medicine-category">Category</label><select id="medicine-category" name="category_id"><option value="">Uncategorized</option>
                <?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>" <?= (int) ($editMedicine['category_id'] ?? 0) === (int) $category['id'] ? 'selected' : '' ?>><?= e($category['name']) ?></option><?php endforeach; ?>
            </select></p>
            <p><label for="medicine-sku">SKU</label><input id="medicine-sku" name="sku" maxlength="80" placeholder="Leave blank to generate automatically" value="<?= e($editMedicine['sku'] ?? '') ?>"><small class="muted">If left blank, a unique SKU is assigned when you save.</small></p>
            <p><label for="medicine-barcode">Barcode</label><input id="medicine-barcode" name="barcode" maxlength="100" value="<?= e($editMedicine['barcode'] ?? '') ?>"></p>
            <p><label for="medicine-image">Medicine image (JPEG, PNG, or WebP; max 3 MB)</label><input id="medicine-image" type="file" name="image" accept="image/jpeg,image/png,image/webp"><?php if (!empty($editMedicine['image_path'])): ?><img class="medicine-thumbnail medicine-form-image" src="<?= e($editMedicine['image_path']) ?>" alt="Current medicine image"><?php endif; ?></p>
            <p class="form-grid-full"><label for="medicine-description">Description</label><textarea id="medicine-description" name="description" rows="3" maxlength="5000"><?= e($editMedicine['description'] ?? '') ?></textarea></p>
            <p><label for="medicine-unit">Unit</label><input id="medicine-unit" name="unit" maxlength="40" required value="<?= e($editMedicine['unit'] ?? 'unit') ?>"></p>
            <p><label for="purchase-price">Purchase price per unit</label><input id="purchase-price" type="number" step="0.01" min="0" name="purchase_price" required value="<?= e($editMedicine['purchase_price'] ?? '0.00') ?>"></p>
            <p><label for="selling-price">Selling price per unit</label><input id="selling-price" type="number" step="0.01" min="0" name="unit_price" required value="<?= e($editMedicine['unit_price'] ?? '0.00') ?>"></p>
            <p><label for="stock-threshold">Low-stock threshold</label><input id="stock-threshold" type="number" min="0" name="low_stock_threshold" required value="<?= e($editMedicine['low_stock_threshold'] ?? '10') ?>"></p>
            <?php if ($editMedicine): ?>
                <p><label>Stock units</label><input value="<?= (int) $editMedicine['quantity'] ?>" readonly></p>
                <p><label>Earliest batch expiry</label><input value="<?= e($editMedicine['expiry_date'] ?? 'Not set') ?>" readonly></p>
                <p class="muted">Stock quantities and expiry dates are batch-managed in Inventory and Purchases.</p>
            <?php else: ?>
                <p><label for="initial-stock">Initial stock units</label><input id="initial-stock" type="number" min="0" name="quantity" required value="0"></p>
                <p><label for="batch-number">Initial batch number</label><input id="batch-number" name="batch_number" maxlength="100"></p>
                <p><label for="manufacturing-date">Manufacturing date</label><input id="manufacturing-date" type="date" name="manufacturing_date"></p>
                <p><label for="expiry-date">Expiry date</label><input id="expiry-date" type="date" name="expiry_date"></p>
            <?php endif; ?>
        </div>
        <button type="submit"><?= $editMedicine ? 'Save changes' : 'Add medicine' ?></button>
        <?php if ($editMedicine): ?> <a class="button secondary" href="medicines.php">Cancel</a><?php endif; ?>
    </form>
</section>
<section class="panel">
    <form method="get" class="actions medicine-filters">
        <input type="search" name="q" placeholder="Search name, generic, brand, barcode, or SKU" value="<?= e($search) ?>">
        <select name="category_id" aria-label="Filter by category"><option value="0">All categories</option><?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>" <?= $categoryFilter === (int) $category['id'] ? 'selected' : '' ?>><?= e($category['name']) ?></option><?php endforeach; ?></select>
        <button type="submit">Filter</button>
    </form>
    <table>
        <thead><tr><th>Medicine</th><th>Category</th><th>SKU / barcode</th><th>Stock</th><th>Price</th><th>Earliest expiry</th><th>Actions</th></tr></thead>
        <tbody><?php foreach ($medicines as $medicine): ?>
            <tr>
                <td class="medicine-name-cell"><?php if (!empty($medicine['image_path'])): ?><img class="medicine-thumbnail" src="<?= e($medicine['image_path']) ?>" alt=""><?php endif; ?><span><strong><?= e($medicine['name']) ?></strong><?php if ($medicine['generic_name'] || $medicine['brand_name']): ?><small><?= e(implode(' · ', array_filter([$medicine['generic_name'], $medicine['brand_name']]))) ?></small><?php endif; ?></span></td><td><?= e($medicine['category'] ?? '—') ?></td><td><?= e($medicine['sku'] ?: ($medicine['barcode'] ?? '—')) ?></td>
                <td><?= (int) $medicine['quantity'] ?> <?= e($medicine['unit']) ?></td><td><?= e(money($medicine['unit_price'])) ?></td><td><?= e($medicine['expiry_date'] ?? '—') ?></td>
                <td class="actions"><a href="medicines.php?view=<?= (int) $medicine['id'] ?>">Details</a><a href="medicines.php?edit=<?= (int) $medicine['id'] ?>">Edit</a>
                    <form method="post" onsubmit="return confirm('Deactivate this medicine?')">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="deactivate"><input type="hidden" name="id" value="<?= (int) $medicine['id'] ?>">
                        <button class="danger" type="submit">Deactivate</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$medicines): ?><tr><td colspan="7" class="muted">No active medicines found.</td></tr><?php endif; ?></tbody>
    </table>
</section>
<?php if ($viewMedicine): ?>
<section class="panel medicine-detail">
    <div class="section-heading"><div><span class="eyebrow">Medicine details</span><h2><?= e($viewMedicine['name']) ?></h2></div><a class="button secondary" href="medicines.php">Close</a></div>
    <?php if (!empty($viewMedicine['image_path'])): ?><img class="medicine-detail-image" src="<?= e($viewMedicine['image_path']) ?>" alt="<?= e($viewMedicine['name']) ?>"><?php endif; ?>
    <dl class="medicine-details">
        <div><dt>Generic name</dt><dd><?= e($viewMedicine['generic_name'] ?: '—') ?></dd></div>
        <div><dt>Brand</dt><dd><?= e($viewMedicine['brand_name'] ?: '—') ?></dd></div>
        <div><dt>Category</dt><dd><?= e($viewMedicine['category'] ?: '—') ?></dd></div>
        <div><dt>Barcode</dt><dd><?= e($viewMedicine['barcode'] ?: '—') ?></dd></div>
        <div><dt>Purchase price</dt><dd><?= e(money($viewMedicine['purchase_price'])) ?></dd></div>
        <div><dt>Selling price</dt><dd><?= e(money($viewMedicine['unit_price'])) ?></dd></div>
        <div><dt>Stock</dt><dd><?= number_format((int) $viewMedicine['quantity']) ?> <?= e($viewMedicine['unit']) ?></dd></div>
        <div><dt>Minimum stock</dt><dd><?= number_format((int) $viewMedicine['low_stock_threshold']) ?></dd></div>
        <div><dt>Description</dt><dd><?= nl2br(e($viewMedicine['description'] ?: '—')) ?></dd></div>
    </dl>
    <h3>Batch history</h3>
    <div class="table-scroll"><table><thead><tr><th>Batch</th><th>Manufactured</th><th>Expires</th><th>Quantity</th><th>Unit cost</th></tr></thead>
        <tbody><?php foreach ($viewMedicine['batches'] as $batch): ?><tr><td><?= e($batch['batch_number']) ?></td><td><?= e($batch['manufacturing_date'] ?: '—') ?></td><td><?= e($batch['expiry_date'] ?: '—') ?></td><td><?= number_format((int) $batch['quantity']) ?> <?= e($viewMedicine['unit']) ?></td><td><?= e(money($batch['unit_cost'])) ?></td></tr><?php endforeach; ?><?php if (!$viewMedicine['batches']): ?><tr><td colspan="5" class="muted">No batch records found.</td></tr><?php endif; ?></tbody>
    </table></div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
