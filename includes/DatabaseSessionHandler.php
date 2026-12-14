<?php
declare(strict_types=1);

final class DatabaseSessionHandler implements SessionHandlerInterface
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $expiresBefore = time() - (int) ini_get('session.gc_maxlifetime');
        $statement = $this->pdo->prepare(
            'SELECT payload FROM php_sessions WHERE id = ? AND last_activity >= ?'
        );
        $statement->execute([$id, $expiresBefore]);
        $payload = $statement->fetchColumn();

        return $payload === false ? '' : (string) $payload;
    }

    public function write(string $id, string $data): bool
    {
        $now = time();
        $statement = $this->pdo->prepare(
            'INSERT INTO php_sessions (id, payload, last_activity) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE payload = ?, last_activity = ?'
        );

        return $statement->execute([$id, $data, $now, $data, $now]);
    }

    public function destroy(string $id): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM php_sessions WHERE id = ?');
        return $statement->execute([$id]);
    }

    public function gc(int $maxLifetime): int|false
    {
        $statement = $this->pdo->prepare('DELETE FROM php_sessions WHERE last_activity < ?');
        $statement->execute([time() - $maxLifetime]);

        return $statement->rowCount();
    }
}
