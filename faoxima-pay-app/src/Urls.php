<?php
declare(strict_types=1);

namespace FaoximaPay;

final class Urls
{
    public static function origin(): string
    {
        return rtrim((string) Config::get('public.origin', ''), '/');
    }

    public static function prefix(): string
    {
        return rtrim((string) Config::get('public.prefix', ''), '/');
    }

    public static function host(): string
    {
        return strtolower((string) parse_url(self::origin(), PHP_URL_HOST));
    }

    public static function connectorBase(): string
    {
        return self::origin() . self::prefix() . '/faoxima-pay';
    }

    public static function health(): string
    {
        return self::connectorBase() . '/v1/health';
    }

    public static function checkout(): string
    {
        return self::connectorBase() . '/checkout/';
    }

    public static function callback(): string
    {
        return self::connectorBase() . '/callback/';
    }

    public static function admin(): string
    {
        return self::origin() . self::prefix() . '/faoxima-pay-admin/';
    }

    public static function https(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }
        return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    public static function localHost(): bool
    {
        $host = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) || str_ends_with($host, '.localhost') || str_ends_with($host, '.test');
    }

    public static function requestOrigin(): string
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if (!preg_match('/^[a-z0-9.\-]{1,253}(?::\d{1,5})?$/D', $host)) {
            return '';
        }
        return (self::https() ? 'https://' : 'http://') . $host;
    }

    public static function requestPrefix(int $depth): string
    {
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $dir = $script;
        for ($i = 0; $i <= $depth; $i++) {
            $dir = dirname($dir);
        }
        $dir = rtrim(str_replace('\\', '/', $dir), '/.');
        return preg_match('#^(?:/[A-Za-z0-9._~\-]+)*$#D', $dir) ? $dir : '';
    }

    public static function validOrigin(string $origin): bool
    {
        return preg_match('#^https://[a-z0-9](?:[a-z0-9.\-]{0,251}[a-z0-9])?(?::\d{1,5})?$#D', $origin) === 1;
    }

    public static function validPrefix(string $prefix): bool
    {
        return $prefix === '' || preg_match('#^(?:/[A-Za-z0-9._~\-]+){1,6}$#D', $prefix) === 1;
    }
}
