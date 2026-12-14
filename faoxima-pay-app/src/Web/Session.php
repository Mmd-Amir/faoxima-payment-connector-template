<?php
declare(strict_types=1);

namespace FaoximaPay\Web;

use FaoximaPay\Urls;

final class Session
{
    private const IDLE = 1800;
    private const MAX_AGE = 43200;

    public static function start(string $name): void
    {
        $path = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';
        session_name($name);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $path,
            'secure' => Urls::https(),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_start();
        $now = time();
        $stale = isset($_SESSION['seen']) && ($now - (int) $_SESSION['seen'] > self::IDLE || $now - (int) ($_SESSION['born'] ?? $now) > self::MAX_AGE);
        if ($stale) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $_SESSION['seen'] = $now;
        $_SESSION['born'] ??= $now;
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
        }
    }

    public static function csrf(): string
    {
        return (string) ($_SESSION['csrf'] ?? '');
    }

    public static function validPost(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            && is_string($_POST['csrf'] ?? null)
            && hash_equals(self::csrf(), $_POST['csrf']);
    }

    public static function grant(array $values): void
    {
        session_regenerate_id(true);
        $_SESSION = $values + ['csrf' => bin2hex(random_bytes(16)), 'seen' => time(), 'born' => time()];
    }

    public static function end(): void
    {
        $_SESSION = ['csrf' => bin2hex(random_bytes(16)), 'seen' => time(), 'born' => time()];
        session_regenerate_id(true);
    }

    public static function flash(string $type, string $text): void
    {
        $_SESSION['flash'][] = [$type, $text];
    }

    public static function takeFlash(): array
    {
        $messages = (array) ($_SESSION['flash'] ?? []);
        unset($_SESSION['flash']);
        return $messages;
    }

    public static function put(string $name, mixed $value): void
    {
        $_SESSION['data'][$name] = $value;
    }

    public static function take(string $name): mixed
    {
        $value = $_SESSION['data'][$name] ?? null;
        unset($_SESSION['data'][$name]);
        return $value;
    }

    public static function throttled(string $scope): bool
    {
        $file = self::throttleFile($scope);
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        return is_array($data) && (int) ($data['count'] ?? 0) >= 5 && (int) ($data['until'] ?? 0) > time();
    }

    public static function recordFailure(string $scope): void
    {
        $file = self::throttleFile($scope);
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        $data = is_array($data) && (int) ($data['until'] ?? 0) > time() ? $data : ['count' => 0];
        $data['count'] = (int) $data['count'] + 1;
        $data['until'] = time() + 900;
        @file_put_contents($file, (string) json_encode($data), LOCK_EX);
        @chmod($file, 0600);
    }

    public static function clearFailures(string $scope): void
    {
        @unlink(self::throttleFile($scope));
    }

    private static function throttleFile(string $scope): string
    {
        $dir = FXP_APP_DIR . '/storage';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir . '/throttle-' . hash('sha256', $scope . '|' . (string) ($_SERVER['REMOTE_ADDR'] ?? '')) . '.json';
    }
}
