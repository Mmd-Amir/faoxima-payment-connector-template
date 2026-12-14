<?php
declare(strict_types=1);

namespace FaoximaPay\Web;

final class Ui
{
    public const DEMO_NOTICE = 'این بسته یک نمونهٔ آزمایشی است. برای اتصال به درگاه واقعی، آداپتور باید براساس مستندات همان درگاه تکمیل شود.';

    private static string $nonce = '';

    public static function headers(bool $allowExternalForms = false): void
    {
        self::$nonce = base64_encode(random_bytes(16));
        header_remove('X-Powered-By');
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; style-src 'self'; font-src 'self'; img-src data:; script-src 'nonce-" . self::$nonce
            . "'; form-action 'self'" . ($allowExternalForms ? ' https:' : '') . "; frame-ancestors 'none'; base-uri 'none'");
    }

    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function icon(string $name): string
    {
        $drawing = match ($name) {
            'brand' => '<rect x="3" y="6" width="18" height="13" rx="2.5"/><path d="M3 10h18M7 15h4"/><path d="M16 3v3m-8-3v3"/>',
            'shield' => '<path d="m12 3 7 3v6c0 4-3 7-7 9-4-2-7-5-7-9V6l7-3Z"/><path d="m9 12 2 2 4-4"/>',
            'home' => '<path d="M4 11 12 4l8 7v9h-5v-6H9v6H4z"/>',
            'payments' => '<rect x="3" y="6" width="18" height="13" rx="2.5"/><path d="M3 10h18M7 15h4"/>',
            'settings' => '<circle cx="12" cy="12" r="3"/><path d="M12 3v2m0 14v2M4.2 7.5l1.7 1M18.1 15.5l1.7 1M4.2 16.5l1.7-1M18.1 8.5l1.7-1"/>',
            'sandbox' => '<path d="M9 3h6m-5 0v6L5 19a1.5 1.5 0 0 0 1.3 2h11.4A1.5 1.5 0 0 0 19 19l-5-10V3"/><path d="M7.5 15h9"/>',
            'bell' => '<path d="M6 16V11a6 6 0 0 1 12 0v5l2 2H4l2-2Z"/><path d="M10 20a2 2 0 0 0 4 0"/>',
            'keys' => '<circle cx="8" cy="8" r="4"/><path d="m11 11 8 8m-3-3 2-2m-5-1 2-2"/>',
            'account' => '<circle cx="12" cy="8" r="3"/><path d="M5 20v-1a7 5 0 0 1 14 0v1"/>',
            'logs' => '<rect x="5" y="4" width="14" height="16" rx="2"/><path d="M9 9h6m-6 3h6m-6 3h4"/>',
            'requirements' => '<path d="M4 7h3m-3 5h3m-3 5h3m4-10h9m-9 5h9m-9 5h9"/>',
            'db' => '<ellipse cx="12" cy="6" rx="7" ry="3"/><path d="M5 6v12c0 4 14 4 14 0V6M5 12c0 4 14 4 14 0"/>',
            'link' => '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
            'finish', 'check' => '<path d="m5 12 4 4L19 6"/>',
            'warning' => '<path d="M12 9v4m0 4h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/>',
            default => '<circle cx="12" cy="12" r="7"/><path d="M12 9v6m-3-3h6"/>',
        };
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $drawing . '</svg>';
    }

    public static function page(array $options): string
    {
        $title = (string) ($options['title'] ?? '');
        $body = (string) ($options['body'] ?? '');
        $nav = (string) ($options['nav'] ?? '');
        $assets = (string) ($options['assets'] ?? '../faoxima-pay-ui');
        $product = (string) ($options['product'] ?? 'کانکتور پرداخت فاکسیما');
        $markIcon = (string) ($options['mark'] ?? 'brand');
        $navTitle = (string) ($options['nav_title'] ?? 'پیمایش');
        $logout = isset($options['csrf'])
            ? '<form method="post" class="inline">' . self::hidden('logout', (string) $options['csrf']) . '<button class="btn ghost sm">خروج</button></form>'
            : '';
        $notice = !empty($options['notice']) ? self::demoNotice() : '';
        $heading = '<div class="page-title"><span class="page-icon">' . self::icon($markIcon) . '</span><h1>' . self::e($title) . '</h1></div>';
        $main = $nav !== ''
            ? '<div class="layout"><aside class="nav-shell"><h2 id="nav-title">' . self::e($navTitle) . '</h2>'
                . '<nav class="steps" aria-labelledby="nav-title">' . $nav . '</nav></aside>'
                . '<main class="card workspace">' . $heading . $notice . $body . '</main></div>'
            : '<main class="auth-shell"><div class="auth-brand" aria-hidden="true"><div class="gate-mark">' . self::icon('brand') . '</div><span>Faoxima</span></div>'
                . '<section class="card narrow">' . $heading . $notice . $body . '</section></main>';
        return '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
            . '<title>' . self::e($title) . ' · ' . self::e($product) . '</title>'
            . '<link rel="stylesheet" href="' . self::e($assets) . '/interface.css?v=2"><link rel="stylesheet" href="' . self::e($assets) . '/connector.css?v=2"></head><body>'
            . '<header class="top"><div class="brand"><span class="logo">' . self::icon('brand') . '</span><div><strong>کانکتور پرداخت فاکسیما</strong>'
            . '<small>' . self::e($product) . '</small></div></div>' . $logout . '</header>'
            . $main
            . '<footer class="foot">' . ($options['footer'] ?? 'نمونهٔ آزمایشی کانکتور پرداخت فاکسیما · بدون تراکنش واقعی') . '</footer>'
            . '<script nonce="' . self::$nonce . '">' . self::script() . '</script></body></html>';
    }

    public static function demoNotice(): string
    {
        return '<div class="demo-notice" role="note">' . self::icon('warning') . '<p>' . self::e(self::DEMO_NOTICE) . '</p></div>';
    }

    public static function hidden(string $action, string $csrf, array $extra = []): string
    {
        $out = '<input type="hidden" name="action" value="' . self::e($action) . '"><input type="hidden" name="csrf" value="' . self::e($csrf) . '">';
        foreach ($extra as $name => $value) {
            $out .= '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">';
        }
        return $out;
    }

    public static function field(string $label, string $name, string $value, array $options = []): string
    {
        $type = (string) ($options['type'] ?? 'text');
        $ltr = ($options['ltr'] ?? true) === true;
        $hint = (string) ($options['hint'] ?? '');
        $attrs = (string) ($options['attrs'] ?? '');
        return '<div class="field' . (!empty($options['full']) ? ' full' : '') . '"><label for="f_' . self::e($name) . '">' . self::e($label) . '</label>'
            . '<input id="f_' . self::e($name) . '" name="' . self::e($name) . '" type="' . self::e($type) . '" value="' . self::e($value) . '"'
            . ($ltr ? ' class="ltr" dir="ltr"' : '') . (str_contains($attrs, 'autocomplete=') ? '' : ' autocomplete="off"') . ' spellcheck="false" ' . $attrs . '>'
            . ($hint !== '' ? '<span class="hint">' . $hint . '</span>' : '') . '</div>';
    }

    public static function select(string $label, string $name, array $choices, string $current, string $hint = ''): string
    {
        $options = '';
        foreach ($choices as $value => $text) {
            $options .= '<option value="' . self::e($value) . '"' . ((string) $value === $current ? ' selected' : '') . '>' . self::e($text) . '</option>';
        }
        return '<div class="field"><label for="f_' . self::e($name) . '">' . self::e($label) . '</label><select id="f_' . self::e($name) . '" name="' . self::e($name) . '">' . $options . '</select>'
            . ($hint !== '' ? '<span class="hint">' . $hint . '</span>' : '') . '</div>';
    }

    public static function check(string $name, string $label, bool $on, string $hint = '', string $value = '1'): string
    {
        return '<label class="check"><input type="checkbox" name="' . self::e($name) . '" value="' . self::e($value) . '"' . ($on ? ' checked' : '') . '>'
            . '<span>' . self::e($label) . ($hint !== '' ? '<span class="hint"> — ' . $hint . '</span>' : '') . '</span></label>';
    }

    public static function copyBox(string $id, string $text): string
    {
        return '<div class="copy"><code id="' . self::e($id) . '">' . self::e($text) . '</code><button type="button" class="btn ghost sm" data-copy="' . self::e($id) . '">کپی</button></div>';
    }

    public static function flash(array $messages): string
    {
        $out = '';
        foreach ($messages as $message) {
            $out .= '<div class="alert ' . self::e($message[0] ?? 'info') . '" role="' . (($message[0] ?? '') === 'err' ? 'alert' : 'status') . '">' . self::e($message[1] ?? '') . '</div>';
        }
        return $out;
    }

    public static function badge(string $status): string
    {
        $classes = ['paid' => 'ok', 'delivered' => 'ok', 'pending' => 'warn', 'creating' => 'warn', 'failed' => 'bad', 'cancelled' => 'bad', 'expired' => 'bad', 'rejected' => 'bad'];
        $labels = [
            'paid' => 'پرداخت‌شده', 'pending' => 'در انتظار', 'creating' => 'در حال ساخت', 'failed' => 'ناموفق', 'cancelled' => 'لغوشده', 'expired' => 'منقضی',
            'delivered' => 'تحویل‌شده', 'rejected' => 'ردشده با امضای نادرست',
        ];
        return '<span class="badge ' . ($classes[$status] ?? 'warn') . '">' . self::e($labels[$status] ?? $status) . '</span>';
    }

    public static function item(bool $ok, string $label, string $detail, bool $warnOnly = false): string
    {
        $class = $ok ? 'ok' : ($warnOnly ? 'warn' : 'bad');
        $mark = $ok ? '✓' : ($warnOnly ? '!' : '✕');
        return '<li><span class="dot ' . $class . '">' . $mark . '</span><span class="t">' . self::e($label) . '<span class="d">' . self::e($detail) . '</span></span></li>';
    }

    public static function time(int $timestamp): string
    {
        return $timestamp > 0 ? gmdate('Y-m-d H:i:s', $timestamp) . ' UTC' : '—';
    }

    public static function amount(int $amount, string $currency): string
    {
        return number_format($amount) . ' ' . ($currency === 'IRR' ? 'ریال' : ($currency === 'IRT' ? 'تومان' : $currency));
    }

    private static function script(): string
    {
        return <<<'JS'
document.querySelectorAll('[data-copy]').forEach(function(b){b.addEventListener('click',function(){var n=document.getElementById(b.getAttribute('data-copy'));if(!n){return}var t=n.textContent;var done=function(){var o=b.textContent;b.textContent='کپی شد';setTimeout(function(){b.textContent=o},1500)};if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(t).then(done)}else{var a=document.createElement('textarea');a.value=t;document.body.appendChild(a);a.select();try{document.execCommand('copy');done()}catch(e){}a.remove()}})});
document.querySelectorAll('form[data-confirm]').forEach(function(f){f.addEventListener('submit',function(e){if(!confirm(f.getAttribute('data-confirm'))){e.preventDefault()}})});
document.querySelectorAll('form').forEach(function(f){f.addEventListener('submit',function(e){if(e.defaultPrevented){return}var b=f.querySelector('button.btn:not(.ghost):not(.danger)');if(b){setTimeout(function(){b.disabled=true},0)}})});
JS;
    }
}
