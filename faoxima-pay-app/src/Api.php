<?php
declare(strict_types=1);

namespace FaoximaPay;

use FaoximaPay\Provider\ProviderFactory;
use PDOException;
use Throwable;

final class Api
{
    public const CONTRACT = 'faoxima-payment-connector';
    public const VERSION = 1;
    private const MAX_BODY = 65536;

    public function run(): void
    {
        $this->headers();
        if (!Config::installed()) {
            $this->send(503, Payments::error('not_installed', 'The connector installation is not finished.'));
        }
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path = $this->path();
        try {
            if (!$this->authorized($method, $path)) {
                Log::write('api_unauthorized', ['path' => $path]);
                $this->send(401, Payments::error('unauthorized', 'Invalid connector key.'));
            }
            Db::setMeta('last_api_at', (string) time());
            if ($path === '/health') {
                if ($method !== 'GET') {
                    $this->send(405, Payments::error('method_not_allowed', 'Use GET.'));
                }
                Db::setMeta('last_health_at', (string) time());
                $this->send(200, $this->health());
            }
            if ($path === '/payments') {
                if ($method !== 'POST') {
                    $this->send(405, Payments::error('method_not_allowed', 'Use POST.'));
                }
                $raw = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
                $in = strlen($raw) > self::MAX_BODY ? null : json_decode($raw, true, 16);
                if (!is_array($in)) {
                    $this->send(400, Payments::error('invalid_json', 'The request body must be a JSON object.'));
                }
                [$status, $body] = Payments::create($in, trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '')));
                $this->send($status, $body);
            }
            if (preg_match('#^/payments/([^/]{1,200})$#D', $path, $match)) {
                if ($method !== 'GET') {
                    $this->send(405, Payments::error('method_not_allowed', 'Use GET.'));
                }
                [$status, $body] = Payments::status(rawurldecode($match[1]));
                $this->send($status, $body);
            }
            $this->send(404, Payments::error('not_found', 'Unknown endpoint.'));
        } catch (PDOException $e) {
            Log::write('api_storage_error', ['path' => $path, 'code' => (string) $e->getCode()]);
            $this->send(503, Payments::error('storage_unavailable', 'The connector database is not reachable.'));
        } catch (Throwable $e) {
            Log::write('api_error', ['path' => $path, 'type' => get_class($e)]);
            $this->send(500, Payments::error('internal_error', 'Unexpected connector error.'));
        }
    }

    public function callback(): void
    {
        $this->headers();
        if (!Config::installed()) {
            $this->send(503, Payments::error('not_installed', 'The connector installation is not finished.'));
        }
        try {
            $raw = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY);
            $headers = [];
            foreach ($_SERVER as $name => $value) {
                if (is_string($value) && str_starts_with((string) $name, 'HTTP_')) {
                    $headers[strtolower(str_replace('_', '-', substr((string) $name, 5)))] = $value;
                }
            }
            $orderRef = ProviderFactory::make()->callback(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), $_GET, $raw, $headers);
            if ($orderRef === null || !preg_match(Payments::ORDER_REF, $orderRef)) {
                $this->send(404, Payments::error('not_found', 'Unknown or unauthenticated provider callback.'));
            }
            $result = Payments::onProviderUpdate($orderRef, 'provider_callback');
            $this->send(200, ['ok' => (bool) $result['ok']]);
        } catch (Throwable $e) {
            Log::write('callback_error', ['type' => get_class($e)]);
            $this->send(503, Payments::error('retry_later', 'The callback could not be processed.'));
        }
    }

    public function health(): array
    {
        $capabilities = ProviderFactory::make()->capabilities();
        return [
            'contract' => self::CONTRACT,
            'version' => self::VERSION,
            'provider' => (string) $capabilities['provider'],
            'environment' => (string) $capabilities['environment'],
            'currencies' => array_values((array) $capabilities['currencies']),
            'notifications' => Notifier::enabled(),
            'checkout_hosts' => array_values((array) $capabilities['checkout_hosts']),
        ];
    }

    private function authorized(string $method, string $path): bool
    {
        $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($header === '' && function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                if (strtolower((string) $name) === 'authorization') {
                    $header = (string) $value;
                }
            }
        }
        if (!preg_match('/^Bearer\s+(\S{1,200})$/D', trim($header), $match)) {
            return false;
        }
        $hash = hash('sha256', $match[1]);
        if (hash_equals((string) Config::get('connector.key_hash', ''), $hash)) {
            return true;
        }
        if ($method === 'GET' && $path === '/health') {
            $probe = explode('|', (string) Db::meta('probe'));
            if (count($probe) === 2 && (int) $probe[1] >= time() && hash_equals($probe[0], $hash)) {
                Db::setMeta('probe', '');
                return true;
            }
        }
        return false;
    }

    private function path(): string
    {
        $uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
        if ($base !== '' && str_starts_with($uri, $base)) {
            $uri = substr($uri, strlen($base));
        }
        return $uri === '' ? '/' : $uri;
    }

    private function headers(): void
    {
        header_remove('X-Powered-By');
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }

    private function send(int $status, array $body): never
    {
        http_response_code($status);
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $finished = false;
        if (function_exists('fastcgi_finish_request')) {
            $finished = @fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            $finished = @litespeed_finish_request();
        }
        if ($finished && Config::installed()) {
            try {
                Notifier::deliverDue(3);
            } catch (Throwable $e) {
            }
        }
        exit;
    }
}
