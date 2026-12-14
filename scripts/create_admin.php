<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this script from the command line.\n");
}

require __DIR__ . '/../config/database.php';

fwrite(STDOUT, "Admin name: ");
$name = trim((string) fgets(STDIN));
fwrite(STDOUT, "Admin email: ");
$email = trim((string) fgets(STDIN));
fwrite(STDOUT, "Admin password: ");
$password = trim((string) fgets(STDIN));

if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
    fwrite(STDERR, "Provide a name, valid email, and password.\n");
    exit(1);
}

$statement = $pdo->prepare(
    'INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, ?)'
);
$statement->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), 'Admin']);
fwrite(STDOUT, "Admin account created.\n");
