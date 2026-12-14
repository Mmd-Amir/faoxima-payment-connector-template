<?php
declare(strict_types=1);

namespace FaoximaPay;

use Throwable;

final class Notifier
{
    public const EVENT = 'payment.updated';
    private const MAX_ATTEMPTS = 10;

    public static function enabled(): bool
    {
        return Config::get('notifications.enabled') === true && strlen((string) Config::get('notifications.secret', '')) >= 16;
    }

    public static function queue(array $row, array $remote): void
    {
        $eventId = 'evt_' . bin2hex(random_bytes(12));
        $body = json_encode([
            'event_id' => $eventId,
            'event' => self::EVENT,
            'payment_id' => (string) $row['payment_id'],
            'order_ref' => (string) $row['order_ref'],
            'status' => (string) $remote['status'],
            'transaction_ref' => $remote['transaction_ref'] ?? null,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        Db::pdo()->prepare('INSERT INTO fxp_notifications (event_id, order_ref, notify_url, body, state, attempts, next_attempt_at, created_at) VALUES (?, ?, ?, ?, ?, 0, ?, ?)')
            ->execute([$eventId, (string) $row['order_ref'], (string) $row['notify_url'], (string) $body, 'pending', time(), time()]);
        Payments::activity((string) $row['order_ref'], 'notify_queued', 'Notification ' . $eventId . ' for status ' . $remote['status']);
    }

    public static function deliverDue(int $limit): int
    {
        if (!self::enabled()) {
            return 0;
        }
        $pdo = Db::pdo();
        $stmt = $pdo->prepare("SELECT * FROM fxp_notifications WHERE state = 'pending' AND next_attempt_at <= ? ORDER BY id ASC LIMIT " . max(1, min(50, $limit)));
        $stmt->execute([time()]);
        $sent = 0;
        foreach ($stmt->fetchAll() as $note) {
            $claim = $pdo->prepare("UPDATE fxp_notifications SET next_attempt_at = ? WHERE id = ? AND state = 'pending' AND next_attempt_at = ?");
            $claim->execute([time() + 120, $note['id'], $note['next_attempt_at']]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            self::deliver($note);
            $sent++;
        }
        return $sent;
    }

    public static function resend(int $id): bool
    {
        $stmt = Db::pdo()->prepare("UPDATE fxp_notifications SET state = 'pending', next_attempt_at = ?, attempts = 0 WHERE id = ? AND state <> 'delivered'");
        $stmt->execute([time(), $id]);
        if ($stmt->rowCount() !== 1) {
            return false;
        }
        $row = Db::pdo()->prepare('SELECT * FROM fxp_notifications WHERE id = ?');
        $row->execute([$id]);
        $note = $row->fetch();
        if (is_array($note)) {
            self::deliver($note);
        }
        return true;
    }

    public static function forOrder(string $orderRef): array
    {
        $stmt = Db::pdo()->prepare('SELECT id, event_id, state, attempts, last_http, last_error, created_at, delivered_at, next_attempt_at FROM fxp_notifications WHERE order_ref = ? ORDER BY id DESC LIMIT 20');
        $stmt->execute([$orderRef]);
        return $stmt->fetchAll();
    }

    public static function counts(): array
    {
        $out = ['pending' => 0, 'delivered' => 0, 'rejected' => 0, 'failed' => 0];
        foreach (Db::pdo()->query('SELECT state, COUNT(*) AS n FROM fxp_notifications GROUP BY state')->fetchAll() as $row) {
            $out[(string) $row['state']] = (int) $row['n'];
        }
        return $out;
    }

    public static function stateForOrders(array $orderRefs): array
    {
        if ($orderRefs === []) {
            return [];
        }
        $stmt = Db::pdo()->prepare('SELECT order_ref, state FROM fxp_notifications WHERE order_ref IN (' . implode(',', array_fill(0, count($orderRefs), '?')) . ') ORDER BY id ASC');
        $stmt->execute(array_values($orderRefs));
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(string) $row['order_ref']] = (string) $row['state'];
        }
        return $out;
    }

    public static function signature(string $timestamp, string $body, string $secret): string
    {
        return 'v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    private static function deliver(array $note): void
    {
        $attempts = (int) $note['attempts'] + 1;
        [$http, $error] = self::send((string) $note['notify_url'], (string) $note['body']);
        if ($http >= 200 && $http < 300) {
            $state = 'delivered';
            $next = 0;
        } elseif ($http === 401) {
            $state = 'rejected';
            $next = 0;
        } elseif ($attempts >= self::MAX_ATTEMPTS) {
            $state = 'failed';
            $next = 0;
        } else {
            $state = 'pending';
            $next = time() + min(3600, 60 * (2 ** min(6, $attempts - 1)));
        }
        Db::pdo()->prepare('UPDATE fxp_notifications SET state = ?, attempts = ?, next_attempt_at = ?, last_http = ?, last_error = ?, delivered_at = ? WHERE id = ?')
            ->execute([$state, $attempts, $next, $http, mb_substr($error, 0, 64), $state === 'delivered' ? time() : 0, $note['id']]);
        Payments::activity((string) $note['order_ref'], 'notify_' . $state, 'Event ' . $note['event_id'] . ', attempt ' . $attempts . ', HTTP ' . $http . ($error !== '' ? ', ' . $error : ''));
        if ($state === 'rejected') {
            Log::write('notification_rejected', ['order_ref' => $note['order_ref'], 'http' => $http]);
        }
    }

    private static function send(string $url, string $body): array
    {
        if (!preg_match('#^https://#i', $url)) {
            return [0, 'not_https'];
        }
        if (!function_exists('curl_init')) {
            return [0, 'curl_missing'];
        }
        $timestamp = (string) time();
        try {
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'FaoximaPaymentConnectorExample/1',
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'X-Faoxima-Timestamp: ' . $timestamp,
                    'X-Faoxima-Signature: ' . self::signature($timestamp, $body, (string) Config::get('notifications.secret', '')),
                ],
            ]);
            $response = curl_exec($curl);
            $errno = curl_errno($curl);
            $http = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        } catch (Throwable $e) {
            return [0, 'transport_exception'];
        }
        if ($response === false || $errno !== 0) {
            return [$http, $errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'transport_error_' . $errno];
        }
        return [$http, ''];
    }
}
