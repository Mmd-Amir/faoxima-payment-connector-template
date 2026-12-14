<?php
declare(strict_types=1);

namespace FaoximaPay;

use PDO;

final class Db
{
    private static ?PDO $pdo = null;

    public static function connect(array $db): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            (string) ($db['host'] ?? 'localhost'),
            (int) ($db['port'] ?? 3306),
            (string) ($db['name'] ?? '')
        );
        return new PDO($dsn, (string) ($db['user'] ?? ''), (string) ($db['pass'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            self::$pdo = self::connect((array) Config::get('db', []));
        }
        return self::$pdo;
    }

    public static function migrate(PDO $pdo): void
    {
        foreach (self::schema() as $sql) {
            $pdo->exec($sql);
        }
    }

    public static function schema(): array
    {
        $table = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        return [
            'CREATE TABLE IF NOT EXISTS fxp_payments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                order_ref VARCHAR(64) NOT NULL,
                idem_key VARCHAR(128) NOT NULL,
                request_hash CHAR(64) NOT NULL,
                payment_id VARCHAR(128) NULL,
                payment_url VARCHAR(500) NULL,
                amount BIGINT UNSIGNED NOT NULL,
                currency VARCHAR(8) NOT NULL,
                return_url VARCHAR(1000) NOT NULL,
                notify_url VARCHAR(1000) NOT NULL DEFAULT \'\',
                description VARCHAR(255) NOT NULL DEFAULT \'\',
                status VARCHAR(16) NOT NULL DEFAULT \'creating\',
                transaction_ref VARCHAR(128) NULL,
                expires_at INT UNSIGNED NULL,
                created_at INT UNSIGNED NOT NULL,
                updated_at INT UNSIGNED NOT NULL,
                UNIQUE KEY uq_fxp_order (order_ref),
                UNIQUE KEY uq_fxp_idem (idem_key),
                UNIQUE KEY uq_fxp_payment (payment_id),
                KEY idx_fxp_created (created_at)
            )' . $table,
            'CREATE TABLE IF NOT EXISTS fxp_notifications (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                event_id VARCHAR(40) NOT NULL,
                order_ref VARCHAR(64) NOT NULL,
                notify_url VARCHAR(1000) NOT NULL,
                body TEXT NOT NULL,
                state VARCHAR(16) NOT NULL DEFAULT \'pending\',
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                next_attempt_at INT UNSIGNED NOT NULL DEFAULT 0,
                last_http INT NOT NULL DEFAULT 0,
                last_error VARCHAR(64) NOT NULL DEFAULT \'\',
                created_at INT UNSIGNED NOT NULL,
                delivered_at INT UNSIGNED NOT NULL DEFAULT 0,
                UNIQUE KEY uq_fxp_event (event_id),
                KEY idx_fxp_due (state, next_attempt_at),
                KEY idx_fxp_note_order (order_ref)
            )' . $table,
            'CREATE TABLE IF NOT EXISTS fxp_activity (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                order_ref VARCHAR(64) NOT NULL DEFAULT \'\',
                kind VARCHAR(32) NOT NULL,
                detail VARCHAR(255) NOT NULL DEFAULT \'\',
                created_at INT UNSIGNED NOT NULL,
                KEY idx_fxp_act_order (order_ref),
                KEY idx_fxp_act_created (created_at)
            )' . $table,
            'CREATE TABLE IF NOT EXISTS fxp_demo_ledger (
                provider_ref VARCHAR(64) NOT NULL PRIMARY KEY,
                order_ref VARCHAR(64) NOT NULL,
                amount BIGINT UNSIGNED NOT NULL,
                currency VARCHAR(8) NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT \'pending\',
                transaction_ref VARCHAR(64) NULL,
                expires_at INT UNSIGNED NOT NULL,
                created_at INT UNSIGNED NOT NULL,
                updated_at INT UNSIGNED NOT NULL,
                UNIQUE KEY uq_fxp_demo_order (order_ref)
            )' . $table,
            'CREATE TABLE IF NOT EXISTS fxp_meta (
                name VARCHAR(64) NOT NULL PRIMARY KEY,
                value VARCHAR(255) NOT NULL DEFAULT \'\',
                updated_at INT UNSIGNED NOT NULL
            )' . $table,
        ];
    }

    public static function meta(string $name): ?string
    {
        $stmt = self::pdo()->prepare('SELECT value FROM fxp_meta WHERE name = ?');
        $stmt->execute([$name]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    public static function setMeta(string $name, string $value): void
    {
        self::pdo()->prepare('INSERT INTO fxp_meta (name, value, updated_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)')
            ->execute([$name, mb_substr($value, 0, 255), time()]);
    }

    public static function lock(string $name, int $wait = 10): bool
    {
        $stmt = self::pdo()->prepare('SELECT GET_LOCK(?, ?)');
        $stmt->execute([$name, $wait]);
        return (int) $stmt->fetchColumn() === 1;
    }

    public static function unlock(string $name): void
    {
        try {
            self::pdo()->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        } catch (\Throwable $e) {
        }
    }
}
