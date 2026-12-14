<?php
declare(strict_types=1);

namespace FaoximaPay\Web;

use FaoximaPay\Config;
use FaoximaPay\Db;
use FaoximaPay\Log;
use FaoximaPay\Provider\DemoProvider;
use FaoximaPay\Urls;
use PDOException;
use Throwable;

final class Installer
{
    private const STEPS = ['req' => 'بررسی هاست', 'db' => 'دیتابیس', 'account' => 'حساب مدیر', 'keys' => 'کلید و اعلان', 'finish' => 'پایان و قفل'];
    private const ICONS = ['req' => 'requirements', 'db' => 'db', 'account' => 'account', 'keys' => 'keys', 'finish' => 'finish'];
    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private string $publicDir)
    {
    }

    public function run(): void
    {
        Ui::headers();
        if (is_file(FXP_APP_DIR . '/setup.disabled')) {
            echo Ui::page(['title' => 'نصب‌کننده قفل شده است', 'body' => $this->lockedBody(), 'product' => 'نصب کانکتور پرداخت', 'mark' => 'shield', 'notice' => true]);
            return;
        }
        if (!Urls::https() && !Urls::localHost()) {
            echo Ui::page(['title' => 'اتصال امن لازم است', 'product' => 'نصب کانکتور پرداخت', 'mark' => 'shield',
                'body' => '<p>نصب‌کننده فقط با <b>https://</b> باز می‌شود، چون رمز دیتابیس و کلید کانکتور در آن وارد یا نمایش داده می‌شود.</p>'
                    . '<p class="muted">در cPanel بخش <b>SSL/TLS Status</b> گواهی AutoSSL را برای دامنه فعال کنید و همین صفحه را با https باز کنید. فاکسیما هم فقط به آدرس HTTPS با گواهی معتبر وصل می‌شود.</p>']);
            return;
        }
        Session::start('FXPSETUP');
        $this->ensureCode();
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $this->post();
        }
        if (empty($_SESSION['setup'])) {
            echo Ui::page(['title' => 'ورود به نصب‌کننده', 'body' => Ui::flash(Session::takeFlash()) . $this->loginBody(), 'product' => 'نصب کانکتور پرداخت', 'notice' => true]);
            return;
        }
        $done = $this->progress();
        $page = is_string($_GET['p'] ?? null) ? $_GET['p'] : '';
        if (!isset(self::STEPS[$page]) || !$this->accessible($page, $done)) {
            $page = $this->firstOpen($done);
        }
        $nav = '';
        foreach (self::STEPS as $key => $label) {
            $class = 'step' . ($done[$key] ? ' done' : '') . ($key === $page ? ' current' : '');
            $inner = '<span class="n">' . Ui::icon($done[$key] ? 'check' : self::ICONS[$key]) . '</span><span class="label">' . Ui::e($label) . '</span>';
            $nav .= $this->accessible($key, $done)
                ? '<a class="' . $class . '" href="?p=' . $key . '"' . ($key === $page ? ' aria-current="page"' : '') . '>' . $inner . '</a>'
                : '<span class="' . $class . ' locked">' . $inner . '</span>';
        }
        $body = Ui::flash(Session::takeFlash()) . match ($page) {
            'req' => $this->requirementsBody(),
            'db' => $this->databaseBody(),
            'account' => $this->accountBody(),
            'keys' => $this->keysBody(),
            default => $this->finishBody($done),
        };
        echo Ui::page(['title' => self::STEPS[$page], 'body' => $body, 'nav' => $nav, 'nav_title' => 'مراحل نصب',
            'mark' => self::ICONS[$page], 'csrf' => Session::csrf(), 'product' => 'نصب کانکتور پرداخت', 'notice' => true]);
    }

    private function post(): void
    {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        if (!Session::validPost()) {
            Session::flash('err', 'نشست منقضی شده است. صفحه را دوباره باز کنید و دوباره تلاش کنید.');
            $this->redirect(null);
        }
        if ($action === 'login') {
            $this->login();
        }
        if (empty($_SESSION['setup'])) {
            $this->redirect(null);
        }
        try {
            $next = match ($action) {
                'logout' => $this->logout(),
                'save_db' => $this->saveDb(),
                'save_account' => $this->saveAccount(),
                'create_keys' => $this->createKeys(),
                'save_options' => $this->saveOptions(),
                'lock' => $this->lock(),
                default => null,
            };
        } catch (Throwable $e) {
            Log::write('setup_error', ['action' => $action, 'type' => get_class($e)]);
            Session::flash('err', 'انجام این مرحله ممکن نشد. دسترسی نوشتن پوشهٔ faoxima-pay-app و فایل logs/php-error.log را بررسی کنید.');
            $next = is_string($_GET['p'] ?? null) ? $_GET['p'] : null;
        }
        $this->redirect($next);
    }

    private function redirect(?string $page): never
    {
        header('Location: ./' . ($page !== null && isset(self::STEPS[$page]) ? '?p=' . $page : ''), true, 303);
        exit;
    }

    private function ensureCode(): void
    {
        $file = FXP_APP_DIR . '/setup-code.txt';
        if (is_file($file)) {
            return;
        }
        $code = [];
        for ($group = 0; $group < 4; $group++) {
            $part = '';
            for ($i = 0; $i < 5; $i++) {
                $part .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
            $code[] = $part;
        }
        if (@file_put_contents($file, implode('-', $code) . "\n", LOCK_EX) !== false) {
            @chmod($file, 0600);
        }
    }

    private function login(): never
    {
        if (Session::throttled('setup')) {
            Session::flash('err', 'تلاش‌های ناموفق زیاد بود. ۱۵ دقیقه بعد دوباره امتحان کنید.');
            $this->redirect(null);
        }
        $normalize = static fn (string $value): string => strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $value));
        $real = $normalize((string) @file_get_contents(FXP_APP_DIR . '/setup-code.txt'));
        $given = $normalize(is_string($_POST['code'] ?? null) ? $_POST['code'] : '');
        if ($real === '' || !hash_equals($real, $given)) {
            Session::recordFailure('setup');
            Session::flash('err', 'کد نصب درست نیست.');
            $this->redirect(null);
        }
        Session::clearFailures('setup');
        Session::grant(['setup' => true]);
        $this->redirect(null);
    }

    private function logout(): ?string
    {
        Session::end();
        return null;
    }

    private function progress(): array
    {
        $req = $this->requirementsOk();
        $db = $req && $this->databaseOk();
        $account = $db && (string) Config::get('admin.password_hash', '') !== '';
        $keys = $account && (string) Config::get('connector.key_hash', '') !== '' && (string) Config::get('notifications.secret', '') !== '';
        return ['req' => $req, 'db' => $db, 'account' => $account, 'keys' => $keys, 'finish' => false];
    }

    private function accessible(string $page, array $done): bool
    {
        return match ($page) {
            'req' => true,
            'db' => $done['req'],
            'account' => $done['db'],
            'keys' => $done['account'],
            'finish' => $done['keys'],
            default => false,
        };
    }

    private function firstOpen(array $done): string
    {
        foreach (['req', 'db', 'account', 'keys'] as $key) {
            if (!$done[$key]) {
                return $key;
            }
        }
        return 'finish';
    }

    private function databaseOk(): bool
    {
        if (!is_array(Config::get('db'))) {
            return false;
        }
        try {
            Db::pdo()->query('SELECT 1 FROM fxp_payments LIMIT 1');
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    private function requirements(): array
    {
        $root = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '';
        $app = realpath(FXP_APP_DIR) ?: FXP_APP_DIR;
        $normalize = static fn (string $path): string => rtrim(str_replace('\\', '/', $path), '/') . '/';
        $outside = $root === '' || !str_starts_with(strtolower($normalize($app)), strtolower($normalize($root)));
        $public = dirname($this->publicDir);
        $files = ['faoxima-pay/v1/index.php', 'faoxima-pay/v1/.htaccess', 'faoxima-pay/checkout/index.php', 'faoxima-pay/callback/index.php', 'faoxima-pay-admin/index.php', 'faoxima-pay-ui/interface.css', 'faoxima-pay-ui/connector.css'];
        $missing = array_values(array_filter($files, static fn (string $file): bool => !is_file($public . '/' . $file)));
        $logs = FXP_APP_DIR . '/logs';
        return [
            ['ok' => PHP_VERSION_ID >= 80100, 'hard' => true, 'label' => 'نسخهٔ PHP ۸٫۱ یا بالاتر', 'detail' => 'نسخهٔ فعلی: ' . PHP_VERSION],
            ['ok' => extension_loaded('pdo_mysql'), 'hard' => true, 'label' => 'افزونهٔ PDO MySQL', 'detail' => 'برای ذخیرهٔ پرداخت‌ها در MySQL یا MariaDB'],
            ['ok' => extension_loaded('curl'), 'hard' => true, 'label' => 'افزونهٔ cURL', 'detail' => 'برای ارسال اعلان وضعیت به فاکسیما و تست اتصال'],
            ['ok' => extension_loaded('mbstring'), 'hard' => true, 'label' => 'افزونهٔ mbstring', 'detail' => 'برای متن‌های فارسی و کوتاه‌سازی امن'],
            ['ok' => $outside, 'hard' => true, 'label' => 'پوشهٔ خصوصی بیرون از ریشهٔ وب', 'detail' => $outside ? 'faoxima-pay-app بیرون از public_html است.' : 'faoxima-pay-app داخل ریشهٔ وب است؛ آن را کنار public_html منتقل کنید.'],
            ['ok' => is_writable(FXP_APP_DIR), 'hard' => true, 'label' => 'اجازهٔ نوشتن در faoxima-pay-app', 'detail' => 'برای ساخت config.php با دسترسی 600'],
            ['ok' => (is_dir($logs) || @mkdir($logs, 0700, true)) && is_writable($logs), 'hard' => true, 'label' => 'پوشهٔ logs قابل نوشتن', 'detail' => 'گزارش‌ها بدون کلید، رمز و آدرس پرداخت ذخیره می‌شوند.'],
            ['ok' => $missing === [], 'hard' => true, 'label' => 'فایل‌های عمومی در public_html', 'detail' => $missing === [] ? 'همهٔ پوشه‌های عمومی پیدا شدند.' : 'پیدا نشد: ' . implode('، ', $missing)],
            ['ok' => Urls::https(), 'hard' => false, 'label' => 'HTTPS', 'detail' => Urls::https() ? 'این صفحه با HTTPS باز شده است.' : 'فقط برای آزمایش محلی مجاز است؛ فاکسیما فقط به HTTPS معتبر وصل می‌شود.'],
        ];
    }

    private function requirementsOk(): bool
    {
        foreach ($this->requirements() as $item) {
            if ($item['hard'] && !$item['ok']) {
                return false;
            }
        }
        return true;
    }

    private function saveDb(): string
    {
        $current = (array) Config::get('db', []);
        $host = trim((string) ($_POST['db_host'] ?? ''));
        $port = trim((string) ($_POST['db_port'] ?? ''));
        $name = trim((string) ($_POST['db_name'] ?? ''));
        $user = trim((string) ($_POST['db_user'] ?? ''));
        $pass = (string) ($_POST['db_pass'] ?? '');
        if ($pass === '' && ($current['user'] ?? null) === $user) {
            $pass = (string) ($current['pass'] ?? '');
        }
        Session::put('old_db', ['db_host' => $host, 'db_port' => $port, 'db_name' => $name, 'db_user' => $user]);
        if (!preg_match('/^[A-Za-z0-9.\-]{1,255}$/D', $host) || ($port !== '' && (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535))
            || !preg_match('/^[A-Za-z0-9_$]{1,64}$/D', $name) || !preg_match('/^[A-Za-z0-9_.\-@]{1,80}$/D', $user)) {
            Session::flash('err', 'هاست، پورت، نام دیتابیس یا نام کاربر معتبر نیست. نام دیتابیس و کاربر را دقیقاً مثل cPanel وارد کنید.');
            return 'db';
        }
        $db = ['host' => $host, 'port' => $port === '' ? 3306 : (int) $port, 'name' => $name, 'user' => $user, 'pass' => $pass];
        try {
            $pdo = Db::connect($db);
            Db::migrate($pdo);
        } catch (PDOException $e) {
            $code = (int) ($e->errorInfo[1] ?? $e->getCode());
            $message = match ($code) {
                1045 => 'نام کاربر یا رمز دیتابیس درست نیست.',
                1044, 1142 => 'کاربر دیتابیس دسترسی کافی ندارد؛ در cPanel کاربر را با All Privileges به دیتابیس اضافه کنید.',
                1049 => 'دیتابیسی با این نام وجود ندارد.',
                2002, 2003, 2005 => 'سرور دیتابیس در این هاست و پورت در دسترس نیست. معمولاً هاست localhost است.',
                default => 'اتصال یا ساخت جدول‌ها ممکن نشد (کد ' . $code . ').',
            };
            Session::flash('err', $message);
            return 'db';
        }
        $origin = Urls::requestOrigin();
        $prefix = Urls::requestPrefix(1);
        Config::update(static function (array $config) use ($db, $origin, $prefix): array {
            $defaults = [
                'installed' => false,
                'app' => ['secret' => bin2hex(random_bytes(32))],
                'public' => ['origin' => $origin, 'prefix' => $prefix],
                'admin' => ['username' => '', 'password_hash' => '', 'session_version' => 1],
                'connector' => ['key_hash' => '', 'key_hint' => ''],
                'notifications' => ['enabled' => true, 'secret' => ''],
                'sandbox' => ['currencies' => ['IRR'], 'ttl_minutes' => 30, 'next_create' => 'normal', 'wrong_amount' => false],
            ];
            $config = array_replace_recursive($defaults, $config);
            $config['db'] = $db;
            $config['public'] = ['origin' => $origin, 'prefix' => $prefix];
            return $config;
        });
        Session::take('old_db');
        Session::flash('ok', 'اتصال برقرار شد و جدول‌ها ساخته شدند.');
        return 'account';
    }

    private function saveAccount(): string
    {
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['password_confirm'] ?? '');
        if (!preg_match('/^[A-Za-z0-9._\-]{3,32}$/D', $username)) {
            Session::flash('err', 'نام کاربری ۳ تا ۳۲ حرف انگلیسی، عدد، نقطه، خط تیره یا زیرخط باشد.');
            return 'account';
        }
        if (strlen($password) < 10 || strlen($password) > 200) {
            Session::flash('err', 'رمز عبور دست‌کم ۱۰ نویسه باشد.');
            return 'account';
        }
        if (!hash_equals($password, $confirm)) {
            Session::flash('err', 'تکرار رمز عبور یکسان نیست.');
            return 'account';
        }
        Config::update(static function (array $config) use ($username, $password): array {
            $config['admin'] = [
                'username' => $username,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'session_version' => (int) ($config['admin']['session_version'] ?? 0) + 1,
            ];
            return $config;
        });
        Session::flash('ok', 'حساب مدیر ذخیره شد.');
        return 'keys';
    }

    private function createKeys(): string
    {
        $key = 'fxpc_' . bin2hex(random_bytes(24));
        $secret = 'fxps_' . bin2hex(random_bytes(24));
        Config::update(static function (array $config) use ($key, $secret): array {
            $config['connector'] = ['key_hash' => hash('sha256', $key), 'key_hint' => substr($key, -4)];
            $config['notifications']['secret'] = $secret;
            return $config;
        });
        Session::put('new_key', $key);
        Session::put('new_secret', $secret);
        return 'keys';
    }

    private function saveOptions(): string
    {
        $currencies = array_values(array_intersect(DemoProvider::CURRENCIES, (array) ($_POST['currencies'] ?? [])));
        if ($currencies === []) {
            Session::flash('err', 'دست‌کم یک ارز را انتخاب کنید.');
            return 'keys';
        }
        Config::update(static function (array $config) use ($currencies): array {
            $config['sandbox']['currencies'] = $currencies;
            $config['notifications']['enabled'] = !empty($_POST['notifications']);
            return $config;
        });
        Session::flash('ok', 'تنظیمات ارز و اعلان ذخیره شد.');
        return 'keys';
    }

    private function lock(): ?string
    {
        if (!$this->progress()['keys']) {
            Session::flash('err', 'پیش از قفل، همهٔ مراحل را کامل کنید.');
            return 'finish';
        }
        Config::update(static function (array $config): array {
            $config['installed'] = true;
            return $config;
        });
        if (@file_put_contents(FXP_APP_DIR . '/setup.disabled', 'locked ' . gmdate('c') . "\n", LOCK_EX) === false) {
            Session::flash('err', 'فایل قفل ساخته نشد؛ دسترسی نوشتن پوشهٔ faoxima-pay-app را بررسی کنید.');
            return 'finish';
        }
        @unlink(FXP_APP_DIR . '/setup-code.txt');
        Log::write('setup_locked');
        Session::end();
        header('Location: ../faoxima-pay-admin/', true, 303);
        exit;
    }

    private function loginBody(): string
    {
        return '<p>برای امنیت، نصب‌کننده با «کد نصب» باز می‌شود که فقط از File Manager هاست دیده می‌شود.</p>'
            . '<ol class="steps-list"><li>در cPanel وارد <b>File Manager</b> شوید.</li><li>فایل زیر را باز کنید و کد داخل آن را کپی کنید:</li></ol>'
            . Ui::copyBox('codepath', str_replace('\\', '/', FXP_APP_DIR) . '/setup-code.txt')
            . '<form method="post">' . Ui::hidden('login', Session::csrf())
            . Ui::field('کد نصب', 'code', '', ['hint' => '۲۰ حرف و عدد، با یا بدون خط تیره', 'attrs' => 'required autofocus'])
            . '<div class="actions"><button class="btn">ورود</button></div></form>';
    }

    private function lockedBody(): string
    {
        $admin = Urls::origin() !== '' ? Urls::admin() : '../faoxima-pay-admin/';
        return '<p>نصب کامل شده و نصب‌کننده دیگر باز نمی‌شود. مدیریت کلید، اعلان و پرداخت‌های آزمایشی در پنل مدیریت انجام می‌شود.</p>'
            . '<div class="actions"><a class="btn" href="' . Ui::e($admin) . '">ورود به پنل مدیریت</a></div>'
            . '<p class="muted">برای نصب دوباره، فایل <code>faoxima-pay-app/setup.disabled</code> را در File Manager حذف کنید. پیشنهاد امن‌تر: پوشهٔ <code>faoxima-pay-setup</code> را پس از نصب حذف کنید.</p>';
    }

    private function requirementsBody(): string
    {
        $out = '<p class="muted">پیش از نصب، هاست بررسی می‌شود. موارد قرمز را برطرف کنید و صفحه را تازه کنید.</p><ul class="list">';
        foreach ($this->requirements() as $item) {
            $out .= Ui::item($item['ok'], $item['label'], $item['detail'], !$item['hard']);
        }
        $out .= '</ul>';
        return $out . '<div class="actions">' . ($this->requirementsOk()
            ? '<a class="btn" href="?p=db">ادامه: دیتابیس</a>'
            : '<a class="btn ghost" href="?p=req">بررسی دوباره</a>') . '</div>';
    }

    private function databaseBody(): string
    {
        $db = (array) Config::get('db', []);
        $old = (array) (Session::take('old_db') ?? []);
        $value = static fn (string $key, string $fallback): string => (string) ($old[$key] ?? $fallback);
        $saved = $this->databaseOk();
        return '<p class="muted">در cPanel بخش <b>MySQL Databases</b> یک دیتابیس و یک کاربر بسازید و کاربر را با <b>All Privileges</b> به دیتابیس اضافه کنید. جدول‌ها خودکار ساخته می‌شوند.</p>'
            . '<form method="post">' . Ui::hidden('save_db', Session::csrf()) . '<div class="grid">'
            . Ui::field('هاست دیتابیس', 'db_host', $value('db_host', (string) ($db['host'] ?? 'localhost')), ['hint' => 'معمولاً localhost', 'attrs' => 'required'])
            . Ui::field('پورت', 'db_port', $value('db_port', isset($db['port']) ? (string) $db['port'] : ''), ['hint' => 'خالی = 3306'])
            . Ui::field('نام دیتابیس', 'db_name', $value('db_name', (string) ($db['name'] ?? '')), ['hint' => 'مثل cpaneluser_fxpay', 'attrs' => 'required'])
            . Ui::field('نام کاربر دیتابیس', 'db_user', $value('db_user', (string) ($db['user'] ?? '')), ['attrs' => 'required'])
            . Ui::field('رمز کاربر دیتابیس', 'db_pass', '', ['type' => 'password', 'full' => true, 'hint' => $saved ? 'خالی بگذارید تا رمز فعلی بماند.' : 'فقط در config.php خصوصی ذخیره می‌شود.'])
            . '</div><div class="actions"><button class="btn">' . ($saved ? 'ذخیره و بررسی دوباره' : 'اتصال و ساخت جدول‌ها') . '</button></div></form>';
    }

    private function accountBody(): string
    {
        $username = (string) Config::get('admin.username', '');
        return '<p class="muted">با این حساب وارد پنل مدیریت کانکتور می‌شوید. رمز به‌صورت هش ذخیره می‌شود.</p>'
            . '<form method="post">' . Ui::hidden('save_account', Session::csrf()) . '<div class="grid">'
            . Ui::field('نام کاربری', 'username', $username !== '' ? $username : 'admin', ['attrs' => 'required minlength="3" maxlength="32"'])
            . '<div class="field"></div>'
            . Ui::field('رمز عبور', 'password', '', ['type' => 'password', 'hint' => 'دست‌کم ۱۰ نویسه', 'attrs' => 'required minlength="10" autocomplete="new-password"'])
            . Ui::field('تکرار رمز عبور', 'password_confirm', '', ['type' => 'password', 'attrs' => 'required minlength="10" autocomplete="new-password"'])
            . '</div><div class="actions"><button class="btn">ذخیرهٔ حساب مدیر</button></div></form>';
    }

    private function keysBody(): string
    {
        $newKey = Session::take('new_key');
        $newSecret = Session::take('new_secret');
        $hasKey = (string) Config::get('connector.key_hash', '') !== '';
        $out = '';
        if (is_string($newKey) && is_string($newSecret)) {
            $out .= '<div class="keybox"><p><b>این دو مقدار فقط همین یک بار نمایش داده می‌شوند.</b> آن‌ها را در جای امن نگه دارید.</p>'
                . '<label>کلید API کانکتور (در فرم کانکتور پرداخت فاکسیما)</label>' . Ui::copyBox('newkey', $newKey)
                . '<label>رمز امضای اعلان‌ها (در همان فرم، بخش اعلان وضعیت)</label>' . Ui::copyBox('newsecret', $newSecret) . '</div>';
        }
        $out .= '<p class="muted">فاکسیما همهٔ درخواست‌ها را با کلید API کانکتور می‌فرستد. کانکتور اعلان‌های تغییر وضعیت را با رمز امضای مشترک امضا می‌کند. از هر دو فقط هش یا نسخهٔ خصوصی روی سرور نگه داشته می‌شود.</p>'
            . '<form method="post"' . ($hasKey ? ' data-confirm="کلید و رمز فعلی باطل می‌شوند و باید در فاکسیما هم عوض شوند. ادامه می‌دهید؟"' : '') . '>' . Ui::hidden('create_keys', Session::csrf())
            . '<div class="actions"><button class="btn' . ($hasKey ? ' ghost' : '') . '">' . ($hasKey ? 'ساخت کلید و رمز جدید' : 'ساخت کلید و رمز امضا') . '</button>'
            . ($hasKey ? '<span class="muted">کلید فعلی: …' . Ui::e((string) Config::get('connector.key_hint', '')) . '</span>' : '') . '</div></form>';
        $currencies = (array) Config::get('sandbox.currencies', ['IRR']);
        $out .= '<h2>ارز و اعلان</h2><form method="post">' . Ui::hidden('save_options', Session::csrf())
            . '<div class="checks">'
            . Ui::check('currencies[]', 'IRR — ریال', in_array('IRR', $currencies, true), '', 'IRR')
            . Ui::check('currencies[]', 'IRT — تومان', in_array('IRT', $currencies, true), '', 'IRT')
            . '</div>'
            . Ui::check('notifications', 'ارسال اعلان وضعیت به فاکسیما', Config::get('notifications.enabled') === true, 'خاموش باشد، فاکسیما وضعیت را با پیگیری زمان‌بندی‌شده بررسی می‌کند.')
            . '<div class="actions"><button class="btn ghost">ذخیرهٔ ارز و اعلان</button>' . ($hasKey ? '<a class="btn" href="?p=finish">ادامه: پایان</a>' : '') . '</div></form>';
        return $out;
    }

    private function finishBody(array $done): string
    {
        $currencies = implode('، ', (array) Config::get('sandbox.currencies', ['IRR']));
        return '<p>نصب آماده است. این مقادیر را در فاکسیما، صفحهٔ <b>«کانکتور پرداخت»</b> وارد کنید:</p>'
            . '<div class="kv"><div>آدرس HTTPS کانکتور</div><div>' . Ui::copyBox('apiurl', Urls::connectorBase()) . '</div>'
            . '<div>کلید API کانکتور</div><div>همان کلیدی که در مرحلهٔ قبل نمایش داده شد (پایان آن: <code>' . Ui::e((string) Config::get('connector.key_hint', '')) . '</code>)</div>'
            . '<div>ارز ارسالی</div><div>' . Ui::e($currencies) . '</div>'
            . '<div>اعلان وضعیت</div><div>' . (Config::get('notifications.enabled') === true ? 'روشن؛ رمز امضا را هم وارد کنید' : 'خاموش') . '</div>'
            . '<div>محیط آزمایشی</div><div>گزینهٔ «این کانکتور به محیط آزمایشی وصل است» را روشن کنید</div></div>'
            . '<p class="muted">اگر آدرس بالا با دامنهٔ اصلی شما فرق دارد (مثلاً پشت پراکسی)، پس از ورود در «تنظیمات» پنل مدیریت اصلاحش کنید.</p>'
            . '<form method="post" data-confirm="نصب‌کننده قفل می‌شود و کد نصب حذف می‌شود. ادامه می‌دهید؟">' . Ui::hidden('lock', Session::csrf())
            . '<div class="actions"><button class="btn"' . ($done['keys'] ? '' : ' disabled') . '>قفل نصب‌کننده و ورود به مدیریت</button></div></form>';
    }
}
