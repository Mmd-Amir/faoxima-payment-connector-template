<?php
declare(strict_types=1);

namespace FaoximaPay;

final class Log
{
    private const HIDDEN_FIELDS = '/key|secret|token|pass|auth|url|signature|cookie|card|pan|cvv|pin|otp/i';

    public static function write(string $event, array $context = []): void
    {
        $dir = FXP_APP_DIR . '/logs';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            return;
        }
        $safe = [];
        foreach ($context as $name => $value) {
            $name = (string) $name;
            if (preg_match(self::HIDDEN_FIELDS, $name)) {
                continue;
            }
            $safe[$name] = self::scrub($value);
        }
        $line = gmdate('c') . ' ' . preg_replace('/[^A-Za-z0-9_.\-]/', '', $event)
            . ($safe === [] ? '' : ' ' . json_encode($safe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR))
            . "\n";
        @file_put_contents($dir . '/app.log', $line, FILE_APPEND | LOCK_EX);
    }

    public static function scrub(mixed $value): string
    {
        if (!is_scalar($value) && $value !== null) {
            return '[data]';
        }
        $text = (string) $value;
        if (preg_match('#://#', $text)) {
            return '[url]';
        }
        if (preg_match('/^(?:fxpc_|fxps_|Bearer\s)/i', $text)) {
            return '[secret]';
        }
        return mb_substr(preg_replace('/[\x00-\x1f\x7f]/u', ' ', $text) ?? '', 0, 160);
    }

    public static function tail(int $lines): array
    {
        $file = FXP_APP_DIR . '/logs/app.log';
        if (!is_file($file)) {
            return [];
        }
        $size = (int) @filesize($file);
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return [];
        }
        $read = min($size, 65536);
        fseek($handle, -$read, SEEK_END);
        $chunk = (string) fread($handle, $read);
        fclose($handle);
        $rows = preg_split('/\r?\n/', trim($chunk)) ?: [];
        if ($read < $size) {
            array_shift($rows);
        }
        return array_slice($rows, -$lines);
    }
}
