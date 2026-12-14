<?php
declare(strict_types=1);

namespace FaoximaPay;

use FaoximaPay\Provider\ProviderFactory;
use FaoximaPay\Provider\ProviderRejected;
use PDO;
use Throwable;

final class Payments
{
    public const STATUSES = ['pending', 'paid', 'failed', 'cancelled', 'expired'];
    public const ORDER_REF = '/^[A-Za-z0-9]{1,64}$/D';
    private const IDEMPOTENCY_KEY = '/^[\x21-\x7e]{8,128}$/D';
    private const PAYMENT_ID = '/^[A-Za-z0-9._:\-]{1,128}$/D';

    public static function create(array $in, string $key): array
    {
        $problem = self::validate($in, $key);
        if ($problem !== null) {
            return [422, self::error('invalid_request', $problem)];
        }
        $orderRef = (string) $in['order_ref'];
        $amount = (int) $in['amount'];
        $currency = (string) $in['currency'];
        $hash = hash('sha256', $orderRef . '|' . $amount . '|' . $currency);
        $lock = 'fxp_' . md5($orderRef);
        if (!Db::lock($lock)) {
            return [503, self::error('busy', 'Another request for this order_ref is still running.')];
        }
        try {
            $pdo = Db::pdo();
            $stmt = $pdo->prepare('SELECT * FROM fxp_payments WHERE order_ref = ? OR idem_key = ?');
            $stmt->execute([$orderRef, $key]);
            $rows = $stmt->fetchAll();
            $row = $rows[0] ?? null;
            if (count($rows) > 1 || ($row !== null && (!hash_equals((string) $row['idem_key'], $key) || !hash_equals((string) $row['request_hash'], $hash)))) {
                self::activity($orderRef, 'conflict', 'Idempotency-Key or order_ref reused with a different request');
                return [409, self::error('idempotency_conflict', 'This Idempotency-Key or order_ref was already used with a different request.')];
            }
            if ($row !== null && $row['payment_id'] !== null) {
                self::activity($orderRef, 'replay', 'Repeated create returned the original payment');
                return [200, self::created($row)];
            }
            $replay = $row !== null;
            if (!$replay) {
                $now = time();
                $pdo->prepare('INSERT INTO fxp_payments (order_ref, idem_key, request_hash, amount, currency, return_url, notify_url, description, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$orderRef, $key, $hash, $amount, $currency, (string) $in['return_url'], (string) ($in['notify_url'] ?? ''), mb_substr((string) ($in['description'] ?? ''), 0, 255), 'creating', $now, $now]);
            }
            $order = [
                'order_ref' => $orderRef,
                'amount' => $amount,
                'currency' => $currency,
                'description' => mb_substr((string) ($in['description'] ?? ''), 0, 255),
                'return_url' => (string) $in['return_url'],
                'callback_url' => Urls::callback(),
            ];
            $provider = ProviderFactory::make();
            try {
                $result = $replay ? ($provider->find($orderRef) ?? $provider->create($order)) : $provider->create($order);
            } catch (ProviderRejected $e) {
                $pdo->prepare('DELETE FROM fxp_payments WHERE order_ref = ? AND payment_id IS NULL')->execute([$orderRef]);
                self::activity($orderRef, 'rejected', $e->getMessage());
                return [422, self::error('provider_rejected', $e->getMessage())];
            } catch (Throwable $e) {
                self::activity($orderRef, 'uncertain', $e->getMessage());
                Log::write('create_uncertain', ['order_ref' => $orderRef, 'reason' => get_class($e)]);
                return [503, self::error('provider_unavailable', 'The provider result is unknown. Retry with the same Idempotency-Key.')];
            }
            $paymentId = (string) ($result['payment_id'] ?? '');
            $paymentUrl = (string) ($result['payment_url'] ?? '');
            if (!preg_match(self::PAYMENT_ID, $paymentId) || !self::checkoutAllowed($paymentUrl)) {
                self::activity($orderRef, 'uncertain', 'Provider returned an invalid payment id or payment URL');
                return [503, self::error('provider_unavailable', 'The provider response was incomplete. Retry with the same Idempotency-Key.')];
            }
            $expires = isset($result['expires_at']) && (int) $result['expires_at'] > 0 ? (int) $result['expires_at'] : null;
            $pdo->prepare("UPDATE fxp_payments SET payment_id = ?, payment_url = ?, expires_at = ?, status = 'pending', updated_at = ? WHERE order_ref = ? AND payment_id IS NULL")
                ->execute([$paymentId, $paymentUrl, $expires, time(), $orderRef]);
            $row = self::byOrder($orderRef);
            if ($row === null || $row['payment_id'] !== $paymentId) {
                return [503, self::error('provider_unavailable', 'The payment could not be stored. Retry with the same Idempotency-Key.')];
            }
            self::activity($orderRef, 'created', ($replay ? 'Recovered on retry: ' : 'Created: ') . $amount . ' ' . $currency);
            return [$replay ? 200 : 201, self::created($row)];
        } finally {
            Db::unlock($lock);
        }
    }

    public static function status(string $orderRef): array
    {
        if (!preg_match(self::ORDER_REF, $orderRef)) {
            return [404, self::error('not_found', 'No payment exists for this order_ref.')];
        }
        $row = self::byOrder($orderRef);
        if ($row === null) {
            return [404, self::error('not_found', 'No payment exists for this order_ref.')];
        }
        if ($row['payment_id'] === null) {
            try {
                $found = ProviderFactory::make()->find($orderRef);
            } catch (Throwable $e) {
                return [503, self::error('provider_unavailable', 'The provider could not be reached.')];
            }
            if ($found === null || !preg_match(self::PAYMENT_ID, (string) ($found['payment_id'] ?? '')) || !self::checkoutAllowed((string) ($found['payment_url'] ?? ''))) {
                return [404, self::error('not_found', 'The provider has no payment for this order_ref.')];
            }
            Db::pdo()->prepare("UPDATE fxp_payments SET payment_id = ?, payment_url = ?, expires_at = ?, status = 'pending', updated_at = ? WHERE order_ref = ? AND payment_id IS NULL")
                ->execute([(string) $found['payment_id'], (string) $found['payment_url'], (int) ($found['expires_at'] ?? 0) ?: null, time(), $orderRef]);
            self::activity($orderRef, 'created', 'Recovered by status lookup');
            $row = self::byOrder($orderRef);
            if ($row === null || $row['payment_id'] === null) {
                return [503, self::error('provider_unavailable', 'The payment could not be stored.')];
            }
        }
        try {
            $remote = self::refresh($row, 'status_check');
        } catch (Throwable $e) {
            Log::write('status_failed', ['order_ref' => $orderRef, 'reason' => get_class($e)]);
            return [503, self::error('provider_unavailable', 'The provider could not be reached.')];
        }
        return [200, self::view($row, $remote)];
    }

    public static function refresh(array $row, string $source): array
    {
        $remote = ProviderFactory::make()->status($row);
        $status = in_array($remote['status'] ?? '', self::STATUSES, true) ? (string) $remote['status'] : 'pending';
        if ($row['status'] === 'paid') {
            $status = 'paid';
        }
        $remote['status'] = $status;
        $remote['changed'] = $status !== $row['status'];
        if ($remote['changed'] || (string) ($remote['transaction_ref'] ?? '') !== (string) ($row['transaction_ref'] ?? '')) {
            Db::pdo()->prepare("UPDATE fxp_payments SET status = ?, transaction_ref = ?, updated_at = ? WHERE id = ? AND status <> 'paid'")
                ->execute([$status, $remote['transaction_ref'] ?? null, time(), $row['id']]);
        }
        if ($remote['changed']) {
            self::activity((string) $row['order_ref'], 'status', $row['status'] . ' → ' . $status . ' (' . $source . ')');
        }
        return $remote;
    }

    public static function onProviderUpdate(string $orderRef, string $source): array
    {
        $row = self::byOrder($orderRef);
        if ($row === null || $row['payment_id'] === null) {
            return ['ok' => false, 'reason' => 'unknown_payment'];
        }
        $remote = self::refresh($row, $source);
        $queued = false;
        if ($remote['changed'] && $remote['status'] !== 'pending' && Notifier::enabled() && (string) $row['notify_url'] !== '') {
            Notifier::queue($row, $remote);
            Notifier::deliverDue(3);
            $queued = true;
        }
        return ['ok' => true, 'status' => $remote['status'], 'notified' => $queued];
    }

    public static function byOrder(string $orderRef): ?array
    {
        $stmt = Db::pdo()->prepare('SELECT * FROM fxp_payments WHERE order_ref = ?');
        $stmt->execute([$orderRef]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public static function byPaymentId(string $paymentId): ?array
    {
        $stmt = Db::pdo()->prepare('SELECT * FROM fxp_payments WHERE payment_id = ?');
        $stmt->execute([$paymentId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public static function recent(int $limit, string $status = ''): array
    {
        $limit = max(1, min(200, $limit));
        if ($status !== '' && in_array($status, array_merge(self::STATUSES, ['creating']), true)) {
            $stmt = Db::pdo()->prepare('SELECT * FROM fxp_payments WHERE status = ? ORDER BY id DESC LIMIT ' . $limit);
            $stmt->execute([$status]);
        } else {
            $stmt = Db::pdo()->query('SELECT * FROM fxp_payments ORDER BY id DESC LIMIT ' . $limit);
        }
        return $stmt->fetchAll();
    }

    public static function counts(): array
    {
        $out = array_fill_keys(array_merge(['creating'], self::STATUSES), 0);
        foreach (Db::pdo()->query('SELECT status, COUNT(*) AS n FROM fxp_payments GROUP BY status')->fetchAll() as $row) {
            $out[(string) $row['status']] = (int) $row['n'];
        }
        return $out;
    }

    public static function activity(string $orderRef, string $kind, string $detail): void
    {
        try {
            Db::pdo()->prepare('INSERT INTO fxp_activity (order_ref, kind, detail, created_at) VALUES (?, ?, ?, ?)')
                ->execute([$orderRef, mb_substr($kind, 0, 32), mb_substr(Log::scrub($detail), 0, 255), time()]);
        } catch (Throwable $e) {
            Log::write('activity_failed', ['kind' => $kind]);
        }
    }

    public static function activities(?string $orderRef, int $limit): array
    {
        $limit = max(1, min(200, $limit));
        if ($orderRef !== null) {
            $stmt = Db::pdo()->prepare('SELECT * FROM fxp_activity WHERE order_ref = ? ORDER BY id DESC LIMIT ' . $limit);
            $stmt->execute([$orderRef]);
            return $stmt->fetchAll();
        }
        return Db::pdo()->query('SELECT * FROM fxp_activity ORDER BY id DESC LIMIT ' . $limit)->fetchAll();
    }

    public static function error(string $code, string $message): array
    {
        return ['error' => ['code' => $code, 'message' => $message]];
    }

    private static function validate(array $in, string $key): ?string
    {
        if (!preg_match(self::IDEMPOTENCY_KEY, $key)) {
            return 'The Idempotency-Key header is required (8 to 128 visible ASCII characters).';
        }
        if (!is_string($in['order_ref'] ?? null) || !preg_match(self::ORDER_REF, $in['order_ref'])) {
            return 'order_ref must match ^[A-Za-z0-9]{1,64}$.';
        }
        if (!is_int($in['amount'] ?? null) || $in['amount'] < 1 || $in['amount'] > 1000000000000000) {
            return 'amount must be a positive integer.';
        }
        $currencies = (array) (ProviderFactory::make()->capabilities()['currencies'] ?? []);
        if (!is_string($in['currency'] ?? null) || !in_array($in['currency'], $currencies, true)) {
            return 'currency must be one of: ' . implode(', ', $currencies) . '.';
        }
        if (!self::httpsUrl($in['return_url'] ?? null)) {
            return 'return_url must be an HTTPS URL.';
        }
        if (isset($in['notify_url']) && $in['notify_url'] !== '' && !self::httpsUrl($in['notify_url'])) {
            return 'notify_url must be an HTTPS URL.';
        }
        if (isset($in['description']) && !is_string($in['description'])) {
            return 'description must be text.';
        }
        return null;
    }

    private static function httpsUrl(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 1000 && preg_match('#^https://[^\s/?\#@]+(?:[/?\#][^\s]*)?$#D', $value) === 1;
    }

    private static function checkoutAllowed(string $url): bool
    {
        if (!self::httpsUrl($url) || strlen($url) > 500) {
            return false;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return in_array($host, (array) (ProviderFactory::make()->capabilities()['checkout_hosts'] ?? []), true);
    }

    private static function created(array $row): array
    {
        return self::view($row, null) + [
            'payment_url' => (string) $row['payment_url'],
            'expires_at' => $row['expires_at'] !== null ? (int) $row['expires_at'] : null,
        ];
    }

    private static function view(array $row, ?array $remote): array
    {
        return [
            'payment_id' => (string) $row['payment_id'],
            'order_ref' => (string) $row['order_ref'],
            'amount' => (int) ($remote['amount'] ?? $row['amount']),
            'currency' => (string) ($remote['currency'] ?? $row['currency']),
            'status' => (string) ($remote['status'] ?? ($row['status'] === 'creating' ? 'pending' : $row['status'])),
            'transaction_ref' => ($remote['transaction_ref'] ?? $row['transaction_ref']) !== null ? (string) ($remote['transaction_ref'] ?? $row['transaction_ref']) : null,
        ];
    }
}
