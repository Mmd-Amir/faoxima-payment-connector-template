<?php
declare(strict_types=1);

namespace FaoximaPay\Provider;

use FaoximaPay\Config;
use FaoximaPay\Db;
use FaoximaPay\Urls;

final class DemoProvider implements Provider
{
    public const NAME = 'DemoPay Sandbox';
    public const CURRENCIES = ['IRR', 'IRT'];
    public const CREATE_MODES = ['normal', 'unknown', 'reject'];
    public const OUTCOMES = ['paid', 'failed', 'cancelled'];
    public const REF_PATTERN = '/^demo_[a-f0-9]{24}$/D';

    public function capabilities(): array
    {
        $currencies = array_values(array_intersect(self::CURRENCIES, (array) Config::get('sandbox.currencies', ['IRR'])));
        return [
            'provider' => self::NAME,
            'environment' => 'test',
            'currencies' => $currencies === [] ? ['IRR'] : $currencies,
            'checkout_hosts' => [Urls::host()],
        ];
    }

    public function create(array $order): array
    {
        $existing = $this->ledgerByOrder((string) $order['order_ref']);
        if ($existing !== null) {
            if ((int) $existing['amount'] !== (int) $order['amount'] || $existing['currency'] !== $order['currency']) {
                throw new ProviderRejected('This order_ref already has a sandbox payment with another amount or currency.');
            }
            return $this->result($existing);
        }
        $mode = self::takeCreateMode();
        if ($mode === 'reject') {
            throw new ProviderRejected('Sandbox: the provider declined to create this payment.');
        }
        $now = time();
        $ttl = max(5, min(1440, (int) Config::get('sandbox.ttl_minutes', 30)));
        $row = [
            'provider_ref' => 'demo_' . bin2hex(random_bytes(12)),
            'order_ref' => (string) $order['order_ref'],
            'amount' => (int) $order['amount'],
            'currency' => (string) $order['currency'],
            'status' => 'pending',
            'transaction_ref' => null,
            'expires_at' => $now + $ttl * 60,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        Db::pdo()->prepare('INSERT INTO fxp_demo_ledger (provider_ref, order_ref, amount, currency, status, transaction_ref, expires_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute(array_values($row));
        if ($mode === 'unknown') {
            throw new ProviderUnavailable('Sandbox: the payment was created but the provider response was lost.');
        }
        return $this->result($row);
    }

    public function find(string $orderRef): ?array
    {
        $row = $this->ledgerByOrder($orderRef);
        return $row === null ? null : $this->result($row);
    }

    public function status(array $payment): array
    {
        $row = $this->ledger((string) ($payment['payment_id'] ?? ''));
        if ($row === null) {
            throw new ProviderUnavailable('Sandbox payment not found at the provider.');
        }
        if ($row['status'] === 'pending' && (int) $row['expires_at'] <= time()) {
            Db::pdo()->prepare("UPDATE fxp_demo_ledger SET status = 'expired', updated_at = ? WHERE provider_ref = ? AND status = 'pending'")
                ->execute([time(), $row['provider_ref']]);
            $row['status'] = 'expired';
        }
        $amount = (int) $row['amount'];
        if (Config::get('sandbox.wrong_amount') === true) {
            $amount += 10;
        }
        return [
            'status' => (string) $row['status'],
            'amount' => $amount,
            'currency' => (string) $row['currency'],
            'transaction_ref' => $row['transaction_ref'] !== null ? (string) $row['transaction_ref'] : null,
        ];
    }

    public function callback(string $method, array $query, string $raw, array $headers): ?string
    {
        return null;
    }

    public function complete(string $providerRef, string $outcome): bool
    {
        if (!in_array($outcome, self::OUTCOMES, true)) {
            return false;
        }
        $stmt = Db::pdo()->prepare("UPDATE fxp_demo_ledger SET status = ?, transaction_ref = ?, updated_at = ? WHERE provider_ref = ? AND status = 'pending' AND expires_at > ?");
        $stmt->execute([
            $outcome,
            $outcome === 'paid' ? 'DEMO-' . strtoupper(bin2hex(random_bytes(5))) : null,
            time(),
            $providerRef,
            time(),
        ]);
        return $stmt->rowCount() === 1;
    }

    public function ledger(string $providerRef): ?array
    {
        if (!preg_match(self::REF_PATTERN, $providerRef)) {
            return null;
        }
        $stmt = Db::pdo()->prepare('SELECT * FROM fxp_demo_ledger WHERE provider_ref = ?');
        $stmt->execute([$providerRef]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public static function checkoutToken(string $providerRef): string
    {
        return substr(hash_hmac('sha256', 'checkout|' . $providerRef, (string) Config::get('app.secret', '')), 0, 32);
    }

    public static function checkoutUrl(string $providerRef): string
    {
        return Urls::checkout() . '?id=' . rawurlencode($providerRef) . '&t=' . self::checkoutToken($providerRef);
    }

    public static function takeCreateMode(): string
    {
        $mode = (string) Config::get('sandbox.next_create', 'normal');
        if ($mode === 'normal' || !in_array($mode, self::CREATE_MODES, true)) {
            return 'normal';
        }
        Config::update(static function (array $config): array {
            $config['sandbox']['next_create'] = 'normal';
            return $config;
        });
        return $mode;
    }

    private function ledgerByOrder(string $orderRef): ?array
    {
        $stmt = Db::pdo()->prepare('SELECT * FROM fxp_demo_ledger WHERE order_ref = ?');
        $stmt->execute([$orderRef]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    private function result(array $row): array
    {
        return [
            'payment_id' => (string) $row['provider_ref'],
            'payment_url' => self::checkoutUrl((string) $row['provider_ref']),
            'expires_at' => (int) $row['expires_at'],
        ];
    }
}
