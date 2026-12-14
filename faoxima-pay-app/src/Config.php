<?php
declare(strict_types=1);

namespace FaoximaPay;

final class Config
{
    private static ?array $data = null;

    public static function file(): string
    {
        return FXP_APP_DIR . '/config.php';
    }

    public static function exists(): bool
    {
        return is_file(self::file());
    }

    public static function all(): array
    {
        if (self::$data === null) {
            $data = self::exists() ? (static fn (string $file): mixed => require $file)(self::file()) : null;
            self::$data = is_array($data) ? $data : [];
        }
        return self::$data;
    }

    public static function get(string $path, mixed $default = null): mixed
    {
        $node = self::all();
        foreach (explode('.', $path) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return $default;
            }
            $node = $node[$part];
        }
        return $node;
    }

    public static function installed(): bool
    {
        return self::get('installed') === true
            && (string) self::get('connector.key_hash', '') !== ''
            && is_array(self::get('db'));
    }

    public static function update(callable $change): void
    {
        $data = $change(self::all());
        if (!is_array($data)) {
            throw new \RuntimeException('config_update_invalid');
        }
        self::save($data);
    }

    public static function save(array $data): void
    {
        $file = self::file();
        $code = "<?php\nreturn " . var_export($data, true) . ";\n";
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $code, LOCK_EX) === false) {
            throw new \RuntimeException('config_not_writable');
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('config_not_writable');
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        self::$data = $data;
    }
}
