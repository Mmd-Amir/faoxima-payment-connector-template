<?php
declare(strict_types=1);

namespace FaoximaPay\Web;

use FaoximaPay\Api;
use FaoximaPay\Config;
use FaoximaPay\Db;
use FaoximaPay\Log;
use FaoximaPay\Notifier;
use FaoximaPay\Payments;
use FaoximaPay\Provider\DemoProvider;
use FaoximaPay\Provider\ProviderFactory;
use FaoximaPay\Urls;
use PDOException;
use Throwable;

final class Admin
{
    private const PAGES = ['home' => 'وضعیت اتصال', 'payments' => 'پرداخت‌ها', 'settings' => 'تنظیمات و sandbox', 'diagnostics' => 'رویدادها و گزارش', 'account' => 'حساب مدیر'];
    private const ICONS = ['home' => 'home', 'payments' => 'payments', 'settings' => 'settings', 'diagnostics' => 'logs', 'account' => 'account'];
    private const CREATE_MODES = [
        'normal' => 'عادی: پرداخت ساخته و پاسخ داده می‌شود',
        'unknown' => 'پاسخ گم‌شده: پرداخت ساخته می‌شود ولی پاسخ 503 برمی‌گردد',
        'reject' => 'رد قطعی: درگاه ساخت پرداخت را رد می‌کند (422)',
    ];

    public function __construct(private string $publicDir)
    {
    }

    public function run(): void
    {
        Ui::headers();
        if (!Config::installed()) {
            echo Ui::page(['title' => 'نصب کامل نشده است', 'product' => 'پنل مدیریت کانکتور پرداخت', 'mark' => 'shield', 'notice' => true,
                'body' => '<p>ابتدا نصب‌کننده را در <code>/faoxima-pay-setup/</code> تا مرحلهٔ «پایان و قفل» کامل کنید.</p><div class="actions"><a class="btn" href="../faoxima-pay-setup/">باز کردن نصب‌کننده</a></div>']);
            return;
        }
        if (!Urls::https() && !Urls::localHost()) {
            echo Ui::page(['title' => 'اتصال امن لازم است', 'product' => 'پنل مدیریت کانکتور پرداخت', 'mark' => 'shield',
                'body' => '<p>پنل مدیریت فقط با <b>https://</b> باز می‌شود.</p>']);
            return;
        }
        Session::start('FXPADMIN');
        if (!empty($_SESSION['admin']) && (int) ($_SESSION['ver'] ?? -1) !== (int) Config::get('admin.session_version', 0)) {
            Session::end();
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $this->post();
        }
        if (empty($_SESSION['admin'])) {
            echo Ui::page(['title' => 'ورود به پنل مدیریت', 'product' => 'پنل مدیریت کانکتور پرداخت', 'mark' => 'shield', 'notice' => true,
                'body' => Ui::flash(Session::takeFlash()) . $this->loginBody()]);
            return;
        }
        try {
            Notifier::deliverDue(3);
        } catch (Throwable $e) {
        }
        $page = is_string($_GET['p'] ?? null) ? $_GET['p'] : 'home';
        if (!isset(self::PAGES[$page]) && $page !== 'payment') {
            $page = 'home';
        }
        try {
            $body = match ($page) {
                'payments' => $this->paymentsBody(),
                'payment' => $this->paymentBody(is_string($_GET['ref'] ?? null) ? $_GET['ref'] : ''),
                'settings' => $this->settingsBody(),
                'diagnostics' => $this->diagnosticsBody(),
                'account' => $this->accountBody(),
                default => $this->homeBody(),
            };
        } catch (PDOException $e) {
            Log::write('admin_storage_error', ['code' => (string) $e->getCode()]);
            $body = '<div class="alert err">اتصال به دیتابیس برقرار نشد. اطلاعات دیتابیس در config.php یا وضعیت سرور MySQL را بررسی کنید.</div>';
        }
        $nav = '<div class="menu-user">' . Ui::e((string) Config::get('admin.username', '')) . '</div>';
        $active = $page === 'payment' ? 'payments' : $page;
        foreach (self::PAGES as $key => $label) {
            $nav .= '<a class="step' . ($key === $active ? ' current' : '') . '" href="?p=' . $key . '"' . ($key === $active ? ' aria-current="page"' : '') . '>'
                . '<span class="n">' . Ui::icon(self::ICONS[$key]) . '</span><span class="label">' . Ui::e($label) . '</span></a>';
        }
        $title = $page === 'payment' ? 'جزئیات پرداخت' : self::PAGES[$page];
        echo Ui::page(['title' => $title, 'body' => Ui::flash(Session::takeFlash()) . $body, 'nav' => $nav, 'nav_title' => 'بخش‌های مدیریت',
            'mark' => self::ICONS[$active], 'csrf' => Session::csrf(), 'product' => 'پنل مدیریت کانکتور پرداخت', 'notice' => true]);
    }

    private function post(): void
    {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        $back = is_string($_POST['back'] ?? null) ? $_POST['back'] : 'home';
        if (!Session::validPost()) {
            Session::flash('err', 'نشست منقضی شده است. دوباره تلاش کنید.');
            $this->redirect('home');
        }
        if ($action === 'login') {
            $this->login();
        }
        if (empty($_SESSION['admin'])) {
            $this->redirect('home');
        }
        try {
            match ($action) {
                'logout' => Session::end(),
                'rotate_key' => $this->rotateKey(),
                'rotate_secret' => $this->rotateSecret(),
                'test_connection' => $this->testConnection(),
                'save_settings' => $this->saveSettings(),
                'save_sandbox' => $this->saveSandbox(),
                'sandbox_outcome' => $this->sandboxOutcome(),
                'resend' => $this->resend(),
                'change_account' => $this->changeAccount(),
                default => Session::flash('err', 'درخواست نامعتبر است.'),
            };
        } catch (PDOException $e) {
            Log::write('admin_storage_error', ['action' => $action, 'code' => (string) $e->getCode()]);
            Session::flash('err', 'اتصال به دیتابیس برقرار نشد.');
        } catch (Throwable $e) {
            Log::write('admin_error', ['action' => $action, 'type' => get_class($e)]);
            Session::flash('err', 'انجام این کار ممکن نشد. دسترسی نوشتن config.php و فایل logs/app.log را بررسی کنید.');
        }
        $this->redirect($back);
    }

    private function redirect(string $back): never
    {
        $target = 'home';
        $query = '';
        if (preg_match('/^payment:([A-Za-z0-9]{1,64})$/D', $back, $match)) {
            $target = 'payment';
            $query = '&ref=' . $match[1];
        } elseif (isset(self::PAGES[$back])) {
            $target = $back;
        }
        header('Location: ./?p=' . $target . $query, true, 303);
        exit;
    }

    private function login(): never
    {
        if (Session::throttled('admin')) {
            Session::flash('err', 'تلاش‌های ناموفق زیاد بود. ۱۵ دقیقه بعد دوباره امتحان کنید.');
            $this->redirect('home');
        }
        $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $hash = (string) Config::get('admin.password_hash', '');
        $valid = hash_equals((string) Config::get('admin.username', ''), $username) && $hash !== '' && password_verify($password, $hash);
        if (!$valid) {
            Session::recordFailure('admin');
            Log::write('admin_login_failed');
            Session::flash('err', 'نام کاربری یا رمز عبور درست نیست.');
            $this->redirect('home');
        }
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            Config::update(static function (array $config) use ($password): array {
                $config['admin']['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
                return $config;
            });
        }
        Session::clearFailures('admin');
        Session::grant(['admin' => true, 'ver' => (int) Config::get('admin.session_version', 0)]);
        $this->redirect('home');
    }

    private function rotateKey(): void
    {
        $key = 'fxpc_' . bin2hex(random_bytes(24));
        Config::update(static function (array $config) use ($key): array {
            $config['connector'] = ['key_hash' => hash('sha256', $key), 'key_hint' => substr($key, -4)];
            return $config;
        });
        Log::write('connector_key_rotated');
        Session::put('new_key', $key);
        Session::flash('ok', 'کلید جدید ساخته شد و کلید قبلی دیگر پذیرفته نمی‌شود. کلید جدید را همین حالا در فاکسیما وارد کنید.');
    }

    private function rotateSecret(): void
    {
        $secret = 'fxps_' . bin2hex(random_bytes(24));
        Config::update(static function (array $config) use ($secret): array {
            $config['notifications']['secret'] = $secret;
            return $config;
        });
        Log::write('signing_secret_rotated');
        Session::put('new_secret', $secret);
        Session::flash('ok', 'رمز امضای جدید ساخته شد. آن را در فرم کانکتور پرداخت فاکسیما هم وارد کنید؛ تا آن زمان اعلان‌ها با امضای نادرست رد می‌شوند.');
    }

    private function testConnection(): void
    {
        $probe = bin2hex(random_bytes(24));
        Db::setMeta('probe', hash('sha256', $probe) . '|' . (time() + 60));
        $url = Urls::health();
        if (!function_exists('curl_init')) {
            $this->recordTest(false, 'افزونهٔ cURL روی این هاست فعال نیست.');
            return;
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $probe, 'Accept: application/json'],
            CURLOPT_USERAGENT => 'FaoximaPaymentConnectorExample/1 self-test',
        ]);
        $response = curl_exec($curl);
        $errno = curl_errno($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        Db::setMeta('probe', '');
        if ($response === false || $errno !== 0) {
            $this->recordTest(false, match ($errno) {
                6 => 'نام دامنهٔ آدرس عمومی پیدا نشد. «آدرس عمومی» را در تنظیمات بررسی کنید.',
                7 => 'اتصال به آدرس عمومی برقرار نشد؛ ممکن است هاست اتصال به خودش را مسدود کرده باشد. از فاکسیما تست اتصال بگیرید.',
                28 => 'آدرس عمومی در ۱۰ ثانیه پاسخ نداد.',
                35, 51, 58, 60, 77 => 'گواهی HTTPS دامنه معتبر نیست. فاکسیما فقط به گواهی معتبر وصل می‌شود؛ AutoSSL را فعال کنید.',
                default => 'درخواست به آدرس عمومی ناموفق بود (خطای cURL ' . $errno . ').',
            });
            return;
        }
        $json = json_decode((string) $response, true);
        if ($status >= 300 && $status < 400) {
            $this->recordTest(false, 'آدرس ' . Urls::health() . ' ریدایرکت می‌شود (HTTP ' . $status . '). فاکسیما ریدایرکت را دنبال نمی‌کند؛ آدرس عمومی یا تنظیمات www/HTTPS را اصلاح کنید.');
        } elseif ($status === 404) {
            $this->recordTest(false, 'مسیر /faoxima-pay/v1/health پیدا نشد. پوشهٔ faoxima-pay/v1 و فایل .htaccess آن (mod_rewrite) را بررسی کنید.');
        } elseif ($status === 401) {
            $this->recordTest(false, 'هدر Authorization به PHP نرسید. قانون انتقال Authorization در faoxima-pay/v1/.htaccess باید فعال باشد.');
        } elseif ($status !== 200 || !is_array($json) || ($json['contract'] ?? '') !== Api::CONTRACT) {
            $this->recordTest(false, 'پاسخ مسیر سلامت معتبر نیست (HTTP ' . $status . ').');
        } else {
            $this->recordTest(true, 'مسیر سلامت از اینترنت با HTTPS و کلید پاسخ داد: ارز ' . implode('، ', (array) ($json['currencies'] ?? [])) . '، اعلان ' . (!empty($json['notifications']) ? 'روشن' : 'خاموش') . '.');
        }
    }

    private function recordTest(bool $ok, string $message): void
    {
        Db::setMeta('selftest', ($ok ? '1' : '0') . '|' . time() . '|' . mb_substr($message, 0, 200));
        Log::write('self_test', ['ok' => $ok ? 'yes' : 'no']);
        Session::flash($ok ? 'ok' : 'err', $message);
    }

    private function saveSettings(): void
    {
        $origin = strtolower(rtrim(trim((string) ($_POST['origin'] ?? '')), '/'));
        $prefix = rtrim(trim((string) ($_POST['prefix'] ?? '')), '/');
        $currencies = array_values(array_intersect(DemoProvider::CURRENCIES, (array) ($_POST['currencies'] ?? [])));
        $ttl = (int) ($_POST['ttl'] ?? 0);
        $localHttp = Urls::localHost() && preg_match('#^http://[a-z0-9.\-]+(?::\d{1,5})?$#D', $origin) === 1;
        if (!Urls::validOrigin($origin) && !$localHttp) {
            Session::flash('err', 'آدرس عمومی باید به شکل https://pay.example.com و بدون مسیر باشد.');
            return;
        }
        if (!Urls::validPrefix($prefix)) {
            Session::flash('err', 'پیشوند مسیر باید خالی یا مثل /sub باشد.');
            return;
        }
        if ($currencies === []) {
            Session::flash('err', 'دست‌کم یک ارز را انتخاب کنید.');
            return;
        }
        if ($ttl < 5 || $ttl > 1440) {
            Session::flash('err', 'اعتبار صفحهٔ پرداخت باید بین ۵ تا ۱۴۴۰ دقیقه باشد.');
            return;
        }
        Config::update(static function (array $config) use ($origin, $prefix, $currencies, $ttl): array {
            $config['public'] = ['origin' => $origin, 'prefix' => $prefix];
            $config['sandbox']['currencies'] = $currencies;
            $config['sandbox']['ttl_minutes'] = $ttl;
            $config['notifications']['enabled'] = !empty($_POST['notifications']);
            return $config;
        });
        Session::flash('ok', 'تنظیمات ذخیره شد. اگر ارزها، دامنه یا اعلان تغییر کرده، فرم کانکتور را در فاکسیما دوباره ذخیره کنید.');
    }

    private function saveSandbox(): void
    {
        $mode = (string) ($_POST['next_create'] ?? 'normal');
        if (!isset(self::CREATE_MODES[$mode])) {
            Session::flash('err', 'حالت ساخت پرداخت معتبر نیست.');
            return;
        }
        Config::update(static function (array $config) use ($mode): array {
            $config['sandbox']['next_create'] = $mode;
            $config['sandbox']['wrong_amount'] = !empty($_POST['wrong_amount']);
            return $config;
        });
        Session::flash('ok', $mode === 'normal' ? 'تنظیمات sandbox ذخیره شد.' : 'حالت انتخاب‌شده فقط روی درخواست ساخت بعدی اعمال می‌شود و سپس به «عادی» برمی‌گردد.');
    }

    private function sandboxOutcome(): void
    {
        $ref = (string) ($_POST['ref'] ?? '');
        $outcome = (string) ($_POST['outcome'] ?? '');
        $row = preg_match(Payments::ORDER_REF, $ref) ? Payments::byOrder($ref) : null;
        $provider = ProviderFactory::make();
        if ($row === null || $row['payment_id'] === null || !$provider instanceof DemoProvider) {
            Session::flash('err', 'پرداخت پیدا نشد.');
            return;
        }
        if (!$provider->complete((string) $row['payment_id'], $outcome)) {
            Session::flash('err', 'این پرداخت دیگر در انتظار نیست یا مهلت آن تمام شده است.');
            return;
        }
        $result = Payments::onProviderUpdate($ref, 'admin_sandbox');
        Session::flash('ok', 'وضعیت آزمایشی ثبت شد: ' . ($result['status'] ?? $outcome) . (!empty($result['notified']) ? '؛ اعلان به فاکسیما ارسال شد.' : (Notifier::enabled() ? '' : '؛ اعلان خاموش است و فاکسیما با پیگیری زمان‌بندی‌شده وضعیت را می‌خواند.')));
    }

    private function resend(): void
    {
        $id = (int) ($_POST['id'] ?? 0);
        if (!Notifier::enabled()) {
            Session::flash('err', 'اعلان‌ها خاموش هستند یا رمز امضا تنظیم نشده است.');
            return;
        }
        $sent = $id > 0 && Notifier::resend($id);
        Session::flash($sent ? 'ok' : 'err', $sent ? 'اعلان دوباره ارسال شد؛ نتیجه در جدول اعلان‌ها ثبت شد.' : 'اعلان پیدا نشد یا قبلاً تحویل شده است.');
    }

    private function changeAccount(): void
    {
        $current = (string) ($_POST['current'] ?? '');
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        if (!password_verify($current, (string) Config::get('admin.password_hash', ''))) {
            Session::flash('err', 'رمز فعلی درست نیست.');
            return;
        }
        if (!preg_match('/^[A-Za-z0-9._\-]{3,32}$/D', $username)) {
            Session::flash('err', 'نام کاربری ۳ تا ۳۲ حرف انگلیسی، عدد، نقطه، خط تیره یا زیرخط باشد.');
            return;
        }
        if ($password !== '' && (strlen($password) < 10 || !hash_equals($password, (string) ($_POST['password_confirm'] ?? '')))) {
            Session::flash('err', 'رمز جدید دست‌کم ۱۰ نویسه باشد و تکرار آن یکسان باشد.');
            return;
        }
        Config::update(static function (array $config) use ($username, $password): array {
            $config['admin']['username'] = $username;
            if ($password !== '') {
                $config['admin']['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
            }
            $config['admin']['session_version'] = (int) ($config['admin']['session_version'] ?? 0) + 1;
            return $config;
        });
        $_SESSION['ver'] = (int) Config::get('admin.session_version', 0);
        session_regenerate_id(true);
        Session::flash('ok', 'حساب مدیر به‌روز شد. نشست‌های دیگر خارج شدند.');
    }

    private function loginBody(): string
    {
        return '<form method="post">' . Ui::hidden('login', Session::csrf())
            . Ui::field('نام کاربری', 'username', '', ['attrs' => 'required autofocus autocomplete="username"'])
            . Ui::field('رمز عبور', 'password', '', ['type' => 'password', 'attrs' => 'required autocomplete="current-password"'])
            . '<div class="actions"><button class="btn">ورود</button></div></form>';
    }

    private function homeBody(): string
    {
        $counts = Payments::counts();
        $notes = Notifier::counts();
        $out = $this->oneTimeSecrets();
        $out .= '<div class="stats">'
            . '<div class="stat hl"><b>' . $counts['paid'] . '</b><span>پرداخت‌شده</span></div>'
            . '<div class="stat"><b>' . ($counts['pending'] + $counts['creating']) . '</b><span>در انتظار</span></div>'
            . '<div class="stat"><b>' . ($counts['failed'] + $counts['cancelled'] + $counts['expired']) . '</b><span>ناموفق، لغو یا منقضی</span></div>'
            . '<div class="stat"><b>' . ($notes['pending'] + $notes['failed'] + $notes['rejected']) . '</b><span>اعلان تحویل‌نشده</span></div></div>';
        $out .= '<h2>مقادیر فرم «کانکتور پرداخت» در فاکسیما</h2><div class="kv">'
            . '<div>آدرس HTTPS کانکتور</div><div>' . Ui::copyBox('apiurl', Urls::connectorBase()) . '</div>'
            . '<div>کلید API کانکتور</div><div>پایان کلید فعلی: <code>' . Ui::e((string) Config::get('connector.key_hint', '')) . '</code> — کلید کامل فقط هنگام ساخت نمایش داده می‌شود.</div>'
            . '<div>ارز ارسالی</div><div>' . Ui::e(implode('، ', (array) ProviderFactory::make()->capabilities()['currencies'])) . '</div>'
            . '<div>اعلان وضعیت</div><div>' . (Notifier::enabled() ? 'روشن — رمز امضا پایان‌یافته با <code>' . Ui::e(substr((string) Config::get('notifications.secret', ''), -4)) . '</code>' : 'خاموش — فاکسیما وضعیت را با پیگیری زمان‌بندی‌شده می‌خواند') . '</div>'
            . '<div>محیط آزمایشی</div><div>روشن (این بسته فقط sandbox دارد)</div></div>';
        $out .= '<div class="actions">'
            . '<form method="post">' . Ui::hidden('test_connection', Session::csrf()) . '<button class="btn">تست اتصال از اینترنت</button></form>'
            . '<form method="post" data-confirm="کلید فعلی فوراً باطل می‌شود و تا وارد کردن کلید جدید در فاکسیما، پرداخت‌ها متوقف می‌شوند. ادامه می‌دهید؟">' . Ui::hidden('rotate_key', Session::csrf()) . '<button class="btn danger">ساخت کلید API جدید</button></form>'
            . '<form method="post" data-confirm="رمز امضای فعلی باطل می‌شود. ادامه می‌دهید؟">' . Ui::hidden('rotate_secret', Session::csrf()) . '<button class="btn danger">ساخت رمز امضای جدید</button></form>'
            . '</div>';
        $selftest = explode('|', (string) Db::meta('selftest'), 3);
        $lastApi = (int) Db::meta('last_api_at');
        $lastHealth = (int) Db::meta('last_health_at');
        $setupLeft = is_file(dirname($this->publicDir) . '/faoxima-pay-setup/index.php');
        $out .= '<h2>وضعیت</h2><ul class="list">'
            . Ui::item(true, 'دیتابیس', 'اتصال برقرار است.')
            . Ui::item(count($selftest) === 3 && $selftest[0] === '1', 'آخرین تست اتصال از اینترنت', count($selftest) === 3 ? Ui::time((int) $selftest[1]) . ' — ' . $selftest[2] : 'هنوز انجام نشده است.', count($selftest) !== 3)
            . Ui::item($lastHealth > 0, 'آخرین تست اتصال فاکسیما', $lastHealth > 0 ? Ui::time($lastHealth) : 'فاکسیما هنوز مسیر سلامت را نخوانده است.', true)
            . Ui::item($lastApi > 0, 'آخرین درخواست فاکسیما', $lastApi > 0 ? Ui::time($lastApi) : '—', true)
            . Ui::item($notes['failed'] + $notes['rejected'] === 0, 'تحویل اعلان‌ها', 'در صف: ' . $notes['pending'] . '، تحویل‌شده: ' . $notes['delivered'] . '، ناموفق: ' . $notes['failed'] . '، ردشده با امضا: ' . $notes['rejected'], true)
            . Ui::item(Urls::https(), 'HTTPS', Urls::https() ? 'پنل با HTTPS باز شده است.' : 'فقط برای آزمایش محلی.', true)
            . Ui::item(!$setupLeft, 'پوشهٔ نصب‌کننده', $setupLeft ? 'نصب‌کننده قفل است؛ برای امنیت بیشتر پوشهٔ faoxima-pay-setup را حذف کنید.' : 'پوشهٔ نصب‌کننده حذف شده است.', true)
            . '</ul>';
        return $out;
    }

    private function oneTimeSecrets(): string
    {
        $key = Session::take('new_key');
        $secret = Session::take('new_secret');
        $out = '';
        if (is_string($key)) {
            $out .= '<div class="keybox"><p><b>کلید API جدید فقط همین یک بار نمایش داده می‌شود.</b></p>' . Ui::copyBox('newkey', $key) . '</div>';
        }
        if (is_string($secret)) {
            $out .= '<div class="keybox"><p><b>رمز امضای جدید فقط همین یک بار نمایش داده می‌شود.</b></p>' . Ui::copyBox('newsecret', $secret) . '</div>';
        }
        return $out;
    }

    private function paymentsBody(): string
    {
        $rows = Payments::recent(50);
        if ($rows === []) {
            return '<p>هنوز پرداختی ثبت نشده است. از ربات یا مینی‌اپ فاکسیما با حساب ادمین یک پرداخت آزمایشی با این کانکتور بسازید.</p>';
        }
        $notes = Notifier::stateForOrders(array_map(static fn (array $row): string => (string) $row['order_ref'], $rows));
        $out = '<p class="muted">۵۰ پرداخت آخر. برای ثبت نتیجهٔ آزمایشی، اعلان‌ها و رویدادهای هر پرداخت، روی آن بزنید.</p><div class="table-scroll"><table><thead><tr>'
            . '<th>زمان</th><th>شناسهٔ سفارش</th><th>مبلغ</th><th>وضعیت</th><th>اعلان</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $link = '?p=payment&amp;ref=' . Ui::e($row['order_ref']);
            $out .= '<tr class="click"><td>' . Ui::e(Ui::time((int) $row['created_at'])) . '</td>'
                . '<td><a href="' . $link . '"><code>' . Ui::e($row['order_ref']) . '</code></a></td>'
                . '<td>' . Ui::e(Ui::amount((int) $row['amount'], (string) $row['currency'])) . '</td>'
                . '<td>' . Ui::badge((string) $row['status']) . '</td>'
                . '<td>' . (isset($notes[$row['order_ref']]) ? Ui::badge($notes[$row['order_ref']]) : '<span class="muted">—</span>') . '</td></tr>';
        }
        return $out . '</tbody></table></div>';
    }

    private function paymentBody(string $ref): string
    {
        $row = preg_match(Payments::ORDER_REF, $ref) ? Payments::byOrder($ref) : null;
        if ($row === null) {
            return '<div class="alert err">پرداخت پیدا نشد.</div><div class="actions"><a class="btn ghost" href="?p=payments">بازگشت</a></div>';
        }
        $notifyHost = (string) parse_url((string) $row['notify_url'], PHP_URL_HOST);
        $out = '<div class="kv">'
            . '<div>شناسهٔ سفارش فاکسیما</div><div><code>' . Ui::e($row['order_ref']) . '</code></div>'
            . '<div>شناسهٔ پرداخت درگاه</div><div>' . ($row['payment_id'] !== null ? '<code>' . Ui::e($row['payment_id']) . '</code>' : '—') . '</div>'
            . '<div>مبلغ</div><div>' . Ui::e(Ui::amount((int) $row['amount'], (string) $row['currency'])) . ' <span class="muted">(' . Ui::e($row['currency']) . ')</span></div>'
            . '<div>وضعیت</div><div>' . Ui::badge((string) $row['status']) . '</div>'
            . '<div>مرجع تراکنش</div><div>' . ($row['transaction_ref'] !== null ? '<code>' . Ui::e($row['transaction_ref']) . '</code>' : '—') . '</div>'
            . '<div>Idempotency-Key</div><div><code>' . Ui::e(substr((string) $row['idem_key'], 0, 10)) . '…</code></div>'
            . '<div>مقصد اعلان</div><div>' . ($notifyHost !== '' ? Ui::e($notifyHost) : '—') . '</div>'
            . '<div>ساخت / به‌روزرسانی</div><div>' . Ui::e(Ui::time((int) $row['created_at'])) . ' / ' . Ui::e(Ui::time((int) $row['updated_at'])) . '</div>'
            . '<div>انقضای صفحهٔ پرداخت</div><div>' . Ui::e(Ui::time((int) ($row['expires_at'] ?? 0))) . '</div></div>';
        $provider = ProviderFactory::make();
        $ledger = $provider instanceof DemoProvider && $row['payment_id'] !== null ? $provider->ledger((string) $row['payment_id']) : null;
        if ($ledger !== null && $ledger['status'] === 'pending' && (int) $ledger['expires_at'] > time()) {
            $out .= '<h2>نتیجهٔ آزمایشی</h2><p class="muted">مثل پرداخت مشتری در صفحهٔ درگاه نمایشی، نتیجه ثبت می‌شود و در صورت روشن بودن اعلان، فاکسیما مطلع می‌شود.</p><div class="actions">';
            foreach (['paid' => ['پرداخت موفق', 'btn'], 'failed' => ['پرداخت ناموفق', 'btn ghost'], 'cancelled' => ['انصراف مشتری', 'btn ghost']] as $outcome => [$label, $class]) {
                $out .= '<form method="post">' . Ui::hidden('sandbox_outcome', Session::csrf(), ['ref' => $row['order_ref'], 'outcome' => $outcome, 'back' => 'payment:' . $row['order_ref']])
                    . '<button class="' . $class . '">' . Ui::e($label) . '</button></form>';
            }
            $out .= '<a class="btn ghost" href="' . Ui::e((string) $row['payment_url']) . '" target="_blank" rel="noopener noreferrer">باز کردن صفحهٔ پرداخت آزمایشی</a></div>';
        }
        $notes = Notifier::forOrder((string) $row['order_ref']);
        $out .= '<h2>اعلان‌ها</h2>';
        if ($notes === []) {
            $out .= '<p class="muted">اعلانی برای این پرداخت ساخته نشده است.</p>';
        } else {
            $out .= '<div class="table-scroll"><table><thead><tr><th>رویداد</th><th>وضعیت</th><th>تلاش</th><th>آخرین پاسخ</th><th></th></tr></thead><tbody>';
            foreach ($notes as $note) {
                $out .= '<tr><td><code>' . Ui::e($note['event_id']) . '</code></td><td>' . Ui::badge((string) $note['state']) . '</td><td>' . (int) $note['attempts'] . '</td>'
                    . '<td>HTTP ' . (int) $note['last_http'] . ($note['last_error'] !== '' ? ' · ' . Ui::e($note['last_error']) : '') . '</td><td>'
                    . ($note['state'] !== 'delivered' ? '<form method="post">' . Ui::hidden('resend', Session::csrf(), ['id' => $note['id'], 'back' => 'payment:' . $row['order_ref']]) . '<button class="btn ghost sm">ارسال دوباره</button></form>' : '')
                    . '</td></tr>';
            }
            $out .= '</tbody></table></div>';
        }
        $out .= '<h2>رویدادها</h2>' . $this->activityTable(Payments::activities((string) $row['order_ref'], 50), false);
        return $out . '<div class="actions"><a class="btn ghost" href="?p=payments">بازگشت به فهرست</a></div>';
    }

    private function settingsBody(): string
    {
        $currencies = (array) Config::get('sandbox.currencies', ['IRR']);
        $mode = (string) Config::get('sandbox.next_create', 'normal');
        return '<form method="post">' . Ui::hidden('save_settings', Session::csrf(), ['back' => 'settings'])
            . '<h2>آدرس و ارز</h2><div class="grid">'
            . Ui::field('آدرس عمومی (origin)', 'origin', Urls::origin(), ['hint' => 'مثل https://pay.example.com؛ دامنهٔ صفحهٔ پرداخت آزمایشی هم همین است.', 'attrs' => 'required'])
            . Ui::field('پیشوند مسیر', 'prefix', Urls::prefix(), ['hint' => 'معمولاً خالی؛ اگر پوشه‌ها زیر مسیر دیگری هستند، مثل /pay'])
            . Ui::field('اعتبار صفحهٔ پرداخت (دقیقه)', 'ttl', (string) Config::get('sandbox.ttl_minutes', 30), ['type' => 'number', 'attrs' => 'min="5" max="1440" required'])
            . '</div><div class="checks">'
            . Ui::check('currencies[]', 'IRR — ریال', in_array('IRR', $currencies, true), '', 'IRR')
            . Ui::check('currencies[]', 'IRT — تومان', in_array('IRT', $currencies, true), '', 'IRT')
            . '</div><h2>اعلان وضعیت</h2>'
            . Ui::check('notifications', 'ارسال اعلان امضاشده به فاکسیما پس از تغییر وضعیت', Config::get('notifications.enabled') === true, 'خاموش باشد، فاکسیما با کرون و بازگشت مشتری وضعیت را می‌خواند.')
            . '<p class="muted">آدرس کانکتور برای فاکسیما: <code>' . Ui::e(Urls::connectorBase()) . '</code></p>'
            . '<div class="actions"><button class="btn">ذخیرهٔ تنظیمات</button></div></form>'
            . '<form method="post">' . Ui::hidden('save_sandbox', Session::csrf(), ['back' => 'settings'])
            . '<h2>کنترل‌های sandbox</h2><p class="muted">برای آزمودن رفتار فاکسیما در خطاهای ساخت و ناهمخوانی مبلغ. هیچ تراکنش واقعی انجام نمی‌شود.</p>'
            . Ui::select('رفتار درخواست ساخت بعدی', 'next_create', self::CREATE_MODES, $mode, 'حالت‌های غیرعادی فقط یک بار اعمال می‌شوند. در «پاسخ گم‌شده»، تکرار همان درخواست با همان Idempotency-Key باید همان پرداخت را برگرداند.')
            . Ui::check('wrong_amount', 'استعلام وضعیت مبلغ را ۱۰ واحد بیشتر گزارش کند', Config::get('sandbox.wrong_amount') === true, 'فاکسیما باید پرداخت را تأیید نکند و برای بررسی بفرستد.')
            . '<div class="actions"><button class="btn ghost">ذخیرهٔ کنترل‌های sandbox</button></div></form>';
    }

    private function diagnosticsBody(): string
    {
        $lines = Log::tail(80);
        return '<p class="muted">رویدادهای کانکتور و گزارش فنی، بدون کلید، رمز امضا یا آدرس صفحهٔ پرداخت.</p>'
            . '<h2>رویدادهای اخیر</h2>' . $this->activityTable(Payments::activities(null, 60), true)
            . '<h2>گزارش فنی (logs/app.log)</h2>'
            . ($lines === [] ? '<p class="muted">گزارشی ثبت نشده است.</p>' : '<pre class="log">' . Ui::e(implode("\n", $lines)) . '</pre>');
    }

    private function activityTable(array $rows, bool $withOrder): string
    {
        if ($rows === []) {
            return '<p class="muted">رویدادی ثبت نشده است.</p>';
        }
        $out = '<div class="table-scroll"><table><thead><tr><th>زمان</th>' . ($withOrder ? '<th>سفارش</th>' : '') . '<th>نوع</th><th>جزئیات</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $out .= '<tr><td>' . Ui::e(Ui::time((int) $row['created_at'])) . '</td>'
                . ($withOrder ? '<td>' . ($row['order_ref'] !== '' ? '<a href="?p=payment&amp;ref=' . Ui::e($row['order_ref']) . '"><code>' . Ui::e($row['order_ref']) . '</code></a>' : '—') . '</td>' : '')
                . '<td><code>' . Ui::e($row['kind']) . '</code></td><td>' . Ui::e($row['detail']) . '</td></tr>';
        }
        return $out . '</tbody></table></div>';
    }

    private function accountBody(): string
    {
        return '<form method="post">' . Ui::hidden('change_account', Session::csrf(), ['back' => 'account']) . '<div class="grid">'
            . Ui::field('نام کاربری', 'username', (string) Config::get('admin.username', ''), ['attrs' => 'required'])
            . Ui::field('رمز فعلی', 'current', '', ['type' => 'password', 'attrs' => 'required autocomplete="current-password"'])
            . Ui::field('رمز جدید (اختیاری)', 'password', '', ['type' => 'password', 'hint' => 'خالی = بدون تغییر؛ دست‌کم ۱۰ نویسه', 'attrs' => 'autocomplete="new-password"'])
            . Ui::field('تکرار رمز جدید', 'password_confirm', '', ['type' => 'password', 'attrs' => 'autocomplete="new-password"'])
            . '</div><div class="actions"><button class="btn">ذخیرهٔ حساب</button></div></form>';
    }
}
