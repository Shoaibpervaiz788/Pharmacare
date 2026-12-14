<?php
require_once __DIR__ . '/includes/functions.php';
require_role([]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $values = [
        'pharmacy_name' => trim((string) ($_POST['pharmacy_name'] ?? '')),
        'pharmacy_address' => trim((string) ($_POST['pharmacy_address'] ?? '')),
        'pharmacy_phone' => trim((string) ($_POST['pharmacy_phone'] ?? '')),
        'currency' => strtoupper(trim((string) ($_POST['currency'] ?? 'PKR'))),
        'tax_rate' => trim((string) ($_POST['tax_rate'] ?? '0')),
        'invoice_footer' => trim((string) ($_POST['invoice_footer'] ?? '')),
        'receipt_format' => (string) ($_POST['receipt_format'] ?? 'standard'),
    ];
    $taxRate = filter_var($values['tax_rate'], FILTER_VALIDATE_FLOAT);
    if ($values['pharmacy_name'] === '' || strlen($values['pharmacy_name']) > 150 ||
        strlen($values['pharmacy_address']) > 255 || strlen($values['pharmacy_phone']) > 40 ||
        strlen($values['invoice_footer']) > 255 ||
        !preg_match('/^[A-Z]{3}$/', $values['currency']) ||
        $taxRate === false || $taxRate < 0 || $taxRate > 100 ||
        !in_array($values['receipt_format'], ['standard', 'compact'], true)) {
        flash('error', 'Check the pharmacy details, tax rate (0–100%), three-letter currency code, and receipt format.');
        redirect('settings.php');
    }
    $values['tax_rate'] = number_format((float) $taxRate, 2, '.', '');

    $logoPath = app_setting('pharmacy_logo_path', '');
    $logo = $_FILES['pharmacy_logo'] ?? null;
    if ($logo && $logo['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($logo['error'] !== UPLOAD_ERR_OK || $logo['size'] > 2 * 1024 * 1024 ||
            !is_uploaded_file($logo['tmp_name'])) {
            flash('error', 'Logo upload failed. Choose an image smaller than 2 MB.');
            redirect('settings.php');
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($logo['tmp_name']);
        $extensions = ['image/jpeg' => '.jpg', 'image/png' => '.png', 'image/webp' => '.webp'];
        if (!isset($extensions[$mime])) {
            flash('error', 'Use a JPEG, PNG, or WebP logo image.');
            redirect('settings.php');
        }

        $uploadDirectory = __DIR__ . '/assets/uploads';
        if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
            flash('error', 'The logo upload directory could not be created.');
            redirect('settings.php');
        }
        $filename = 'pharmacy-' . bin2hex(random_bytes(16)) . $extensions[$mime];
        if (!move_uploaded_file($logo['tmp_name'], $uploadDirectory . '/' . $filename)) {
            flash('error', 'The pharmacy logo could not be saved.');
            redirect('settings.php');
        }
        $logoPath = 'assets/uploads/' . $filename;
    }

    $values['pharmacy_logo_path'] = $logoPath;
    $save = $pdo->prepare(
        'INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $pdo->beginTransaction();
    try {
        foreach ($values as $key => $value) {
            $save->execute([$key, $value]);
        }
        log_activity('settings_updated', 'settings', null, 'Pharmacy settings were updated.');
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
    flash('success', 'Pharmacy settings saved.');
    redirect('settings.php');
}

$pageTitle = 'Settings';
require __DIR__ . '/includes/header.php';
?>
<div class="page-heading">
    <div><span class="eyebrow">Workspace setup</span><h1>Pharmacy settings</h1><p class="page-subtitle">Configure the pharmacy identity and receipt details used across the system.</p></div>
</div>
<section class="form-card">
    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <div class="form-grid">
            <p><label for="pharmacy-name">Pharmacy name</label><input id="pharmacy-name" name="pharmacy_name" maxlength="150" required value="<?= e(app_setting('pharmacy_name', 'PharmaCare')) ?>"></p>
            <p><label for="pharmacy-phone">Phone</label><input id="pharmacy-phone" name="pharmacy_phone" maxlength="40" value="<?= e(app_setting('pharmacy_phone')) ?>"></p>
            <p><label for="pharmacy-address">Address</label><input id="pharmacy-address" name="pharmacy_address" maxlength="255" value="<?= e(app_setting('pharmacy_address')) ?>"></p>
            <p><label for="currency">Currency code</label><input id="currency" name="currency" maxlength="3" pattern="[A-Za-z]{3}" required value="<?= e(app_setting('currency', 'PKR')) ?>"></p>
            <p><label for="tax-rate">Sales tax rate (%)</label><input id="tax-rate" type="number" name="tax_rate" min="0" max="100" step="0.01" required value="<?= e(app_setting('tax_rate', '0')) ?>"><small class="muted">Applied after discounts and saved with each invoice. Enter 0 to disable tax.</small></p>
            <p><label for="receipt-format">Receipt format</label><select id="receipt-format" name="receipt_format">
                <option value="standard" <?= app_setting('receipt_format', 'standard') === 'standard' ? 'selected' : '' ?>>Standard</option>
                <option value="compact" <?= app_setting('receipt_format', 'standard') === 'compact' ? 'selected' : '' ?>>Compact</option>
            </select></p>
            <p><label for="invoice-footer">Invoice footer</label><input id="invoice-footer" name="invoice_footer" maxlength="255" value="<?= e(app_setting('invoice_footer', '')) ?>"></p>
            <p><label for="pharmacy-logo">Pharmacy logo (JPEG, PNG, or WebP; max 2 MB)</label><input id="pharmacy-logo" type="file" name="pharmacy_logo" accept="image/jpeg,image/png,image/webp"></p>
        </div>
        <?php if ($logoPath = app_setting('pharmacy_logo_path')): ?>
            <p class="settings-logo"><span class="muted">Current logo</span><img src="<?= e($logoPath) ?>" alt="Current pharmacy logo"></p>
        <?php endif; ?>
        <button type="submit">Save settings</button>
    </form>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
