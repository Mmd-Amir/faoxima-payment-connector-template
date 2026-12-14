<?php
declare(strict_types=1);

namespace FaoximaPay\Provider;

use FaoximaPay\Config;
use FaoximaPay\Log;
use FaoximaPay\Payments;
use FaoximaPay\Urls;
use FaoximaPay\Web\Ui;
use Throwable;

final class DemoCheckout
{
    private const ASSETS = '../../faoxima-pay-ui';
    private const PRODUCT = 'DemoPay — درگاه پرداخت نمایشی';

    public function run(): void
    {
        Ui::headers(true);
        if (!Config::installed()) {
            $this->render(503, 'درگاه آماده نیست', '<p>نصب کانکتور هنوز کامل نشده است.</p>');
            return;
        }
        $provider = ProviderFactory::make();
        if (!$provider instanceof DemoProvider) {
            $this->render(404, 'صفحه پیدا نشد', '<p>درگاه نمایشی غیرفعال است.</p>');
            return;
        }
        $id = is_string($_REQUEST['id'] ?? null) ? $_REQUEST['id'] : '';
        $token = is_string($_REQUEST['t'] ?? null) ? $_REQUEST['t'] : '';
        try {
            $ledger = preg_match(DemoProvider::REF_PATTERN, $id) && hash_equals(DemoProvider::checkoutToken($id), $token) ? $provider->ledger($id) : null;
            if ($ledger === null) {
                $this->render(404, 'لینک پرداخت معتبر نیست', '<p>این لینک پرداخت پیدا نشد یا کامل کپی نشده است. از ربات یا مینی‌اپ یک لینک تازه بگیرید.</p>');
                return;
            }
            $payment = Payments::byPaymentId($id);
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
                $this->submit($provider, $ledger, $payment, $id);
                return;
            }
            $this->show($ledger, $payment, $id, $token);
        } catch (Throwable $e) {
            Log::write('checkout_error', ['type' => get_class($e)]);
            $this->render(503, 'خطای موقت', '<p>صفحهٔ پرداخت آزمایشی موقتاً در دسترس نیست. چند لحظه بعد دوباره تلاش کنید.</p>');
        }
    }

    private function submit(DemoProvider $provider, array $ledger, ?array $payment, string $id): void
    {
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        $outcome = is_string($_POST['outcome'] ?? null) ? $_POST['outcome'] : '';
        if (($origin !== '' && $origin !== 'null' && strcasecmp($origin, Urls::origin()) !== 0) || !in_array($outcome, DemoProvider::OUTCOMES, true)) {
            $this->render(400, 'درخواست نامعتبر', '<p>این درخواست از صفحهٔ پرداخت ارسال نشده است.</p>');
            return;
        }
        $changed = $provider->complete($id, $outcome);
        if ($changed && $payment !== null) {
            Payments::activity((string) $ledger['order_ref'], 'checkout', 'Customer chose ' . $outcome . ' on the sandbox page');
            Payments::onProviderUpdate((string) $ledger['order_ref'], 'checkout');
        }
        $return = $payment !== null ? (string) $payment['return_url'] : '';
        if (preg_match('#^https://[^\s]+$#D', $return)) {
            header('Location: ' . $return, true, 303);
            exit;
        }
        $fresh = $provider->ledger($id) ?? $ledger;
        $this->render(200, 'نتیجهٔ پرداخت آزمایشی', '<p>نتیجه ثبت شد: ' . Ui::badge((string) $fresh['status']) . '</p><p class="muted">آدرس بازگشت به فروشنده در دسترس نیست. به ربات برگردید و وضعیت سفارش را بررسی کنید.</p>');
    }

    private function show(array $ledger, ?array $payment, string $id, string $token): void
    {
        $expired = $ledger['status'] === 'pending' && (int) $ledger['expires_at'] <= time();
        $status = $expired ? 'expired' : (string) $ledger['status'];
        $minutes = max(0, (int) ceil(((int) $ledger['expires_at'] - time()) / 60));
        $body = '<div class="kv checkout-summary">'
            . '<div>مبلغ</div><div class="amount">' . Ui::e(Ui::amount((int) $ledger['amount'], (string) $ledger['currency'])) . '</div>'
            . '<div>شناسهٔ سفارش</div><div><code>' . Ui::e($ledger['order_ref']) . '</code></div>'
            . ($payment !== null && (string) $payment['description'] !== '' ? '<div>توضیح</div><div>' . Ui::e($payment['description']) . '</div>' : '')
            . '<div>وضعیت</div><div>' . Ui::badge($status) . '</div>'
            . ($status === 'pending' ? '<div>مهلت</div><div>حدود ' . $minutes . ' دقیقه</div>' : '')
            . '</div>';
        if ($status === 'pending') {
            $body .= '<p class="muted">این صفحهٔ درگاه نمایشی است و هیچ اطلاعات کارتی نمی‌گیرد. نتیجهٔ دلخواه را برای آزمایش انتخاب کنید.</p>'
                . '<div class="actions checkout-actions">';
            foreach (['paid' => ['پرداخت موفق', 'btn'], 'failed' => ['پرداخت ناموفق', 'btn ghost'], 'cancelled' => ['انصراف', 'btn danger']] as $outcome => [$label, $class]) {
                $body .= '<form method="post" action="./"><input type="hidden" name="id" value="' . Ui::e($id) . '"><input type="hidden" name="t" value="' . Ui::e($token) . '">'
                    . '<input type="hidden" name="outcome" value="' . $outcome . '"><button class="' . $class . '">' . Ui::e($label) . '</button></form>';
            }
            $body .= '</div>';
        } else {
            $return = $payment !== null ? (string) $payment['return_url'] : '';
            $body .= '<p>این پرداخت دیگر قابل انجام نیست.</p>'
                . (preg_match('#^https://[^\s]+$#D', $return) ? '<div class="actions"><a class="btn" href="' . Ui::e($return) . '">بازگشت به فروشنده</a></div>' : '');
        }
        $this->render(200, 'پرداخت آزمایشی', $body);
    }

    private function render(int $status, string $title, string $body): void
    {
        http_response_code($status);
        echo Ui::page([
            'title' => $title,
            'body' => $body,
            'assets' => self::ASSETS,
            'product' => self::PRODUCT,
            'notice' => true,
            'footer' => 'درگاه نمایشی کانکتور پرداخت فاکسیما · هیچ مبلغی کسر نمی‌شود',
        ]);
    }
}
