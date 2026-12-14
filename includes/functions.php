<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    $sessionDriver = getenv('SESSION_DRIVER') ?: 'files';
    if (!in_array($sessionDriver, ['files', 'database'], true)) {
        throw new RuntimeException('Unsupported SESSION_DRIVER. Use "files" or "database".');
    }

    if ($sessionDriver === 'database') {
        require_once __DIR__ . '/DatabaseSessionHandler.php';
        if (!session_set_save_handler(new DatabaseSessionHandler($pdo), true)) {
            throw new RuntimeException('Could not initialize the database session handler.');
        }
    }

    $forwardedProtocol = (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '');
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => (getenv('VERCEL') === '1') || $forwardedProtocol === 'https' ||
            (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    ]);
    session_start();

    $idleTimeout = 1800;
    if (isset($_SESSION['last_activity']) && time() - (int) $_SESSION['last_activity'] > $idleTimeout) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['flash']['error'] = 'Your session expired. Please sign in again.';
    }
    $_SESSION['last_activity'] = time();
}

function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function require_login(): void
{
    if (!current_user()) {
        header('Location: login.php');
        exit;
    }
}

function require_role(array $roles): void
{
    require_login();
    $user = current_user();
    if ($user['role'] !== 'Admin' && !in_array($user['role'], $roles, true)) {
        http_response_code(403);
        exit('You do not have permission to access this page.');
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf(): void
{
    $submitted = $_POST['csrf_token'] ?? '';
    if (!is_string($submitted) || !hash_equals(csrf_token(), $submitted)) {
        http_response_code(400);
        exit('Invalid form token. Please reload the page and try again.');
    }
}

function flash(string $key, ?string $message = null): ?string
{
    if ($message !== null) {
        $_SESSION['flash'][$key] = $message;
        return null;
    }

    $stored = $_SESSION['flash'][$key] ?? null;
    unset($_SESSION['flash'][$key]);
    return $stored;
}

function redirect(string $location): void
{
    header('Location: ' . $location);
    exit;
}

function money($amount): string
{
    return app_setting('currency', 'PKR') . ' ' . number_format((float) $amount, 2);
}

function calculate_tax_amount(float $taxableAmount, float $taxRate): float
{
    return round(max(0, $taxableAmount) * max(0, $taxRate) / 100, 2);
}

function app_setting(string $key, string $default = ''): string
{
    static $settings = [];
    if (array_key_exists($key, $settings)) {
        return $settings[$key];
    }

    global $pdo;
    $statement = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
    $statement->execute([$key]);
    $value = $statement->fetchColumn();
    $settings[$key] = $value === false ? $default : (string) $value;
    return $settings[$key];
}

function log_activity(string $action, string $entityType, ?int $entityId = null, ?string $details = null): void
{
    global $pdo;
    $user = current_user();
    $statement = $pdo->prepare(
        'INSERT INTO activity_logs (user_id, action, entity_type, entity_id, details)
         VALUES (?, ?, ?, ?, ?)'
    );
    $statement->execute([$user['id'] ?? null, $action, $entityType, $entityId, $details]);
}

function notification_count(): int
{
    static $count = null;
    if ($count !== null) {
        return $count;
    }

    $user = current_user();
    if ($user === null) {
        return 0;
    }

    global $pdo;
    $count = (int) $pdo->query(
        'SELECT
            (SELECT COUNT(*) FROM medicines
             WHERE is_active = 1 AND quantity <= low_stock_threshold) +
            (SELECT COUNT(*) FROM medicine_batches
             WHERE quantity > 0 AND expiry_date < CURDATE()) +
            (SELECT COUNT(*) FROM medicine_batches
             WHERE quantity > 0 AND expiry_date >= CURDATE()
               AND expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY))'
    )->fetchColumn();

    if (in_array($user['role'], ['Admin', 'Cashier', 'Manager'], true)) {
        $count += (int) $pdo->query(
            'SELECT COUNT(*) FROM sales
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)'
        )->fetchColumn();
    }
    if ($user['role'] === 'Admin') {
        $count += (int) $pdo->query(
            'SELECT COUNT(*) FROM purchases
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)'
        )->fetchColumn();
    }
    $count += (int) $pdo->query(
        "SELECT COUNT(*) FROM inventory_movements
         WHERE movement_type = 'adjustment'
           AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)"
    )->fetchColumn();

    return $count;
}
