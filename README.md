<p align="center">
  <img src="assets/payment-connector-banner.svg" alt="نمونهٔ کانکتور پرداخت فاکسیما" width="920">
</p>

<h1 align="center">نمونهٔ کانکتور پرداخت فاکسیما</h1>
<p align="center">قالب اتصال درگاه پرداخت با نصب‌کنندهٔ مرورگری، پنل مدیریت فارسی و پرداخت آزمایشی</p>

<p align="center">
  <a href="https://github.com/Mmd-Amir/faoxima-payment-connector-template/archive/refs/heads/main.zip"><img src="https://img.shields.io/badge/Download-ZIP-7C4DFF?style=for-the-badge&amp;logo=github&amp;logoColor=white" alt="دانلود ZIP"></a>
  <a href="AI-PROMPT.md"><img src="https://img.shields.io/badge/AI-Implementation%20Prompt-6644BB?style=for-the-badge" alt="پرامپت آمادهٔ پیاده‌سازی"></a>
  <a href="https://mmd-amir.github.io/faoxima-docs/payment-connector.html"><img src="https://img.shields.io/badge/Docs-Payment%20Connector-4F46A5?style=for-the-badge&amp;logo=gitbook&amp;logoColor=white" alt="مستندات کانکتور پرداخت"></a>
</p>

<p align="center">
  <img src="https://img.shields.io/badge/PHP-8.1%2B-777BB4?style=flat-square&amp;logo=php&amp;logoColor=white" alt="PHP 8.1 یا بالاتر">
  <img src="https://img.shields.io/badge/Connector-v1-8B5CF6?style=flat-square" alt="قرارداد کانکتور نسخهٔ ۱">
  <a href="LICENSE"><img src="https://img.shields.io/badge/License-GPL--3.0-357A52?style=flat-square" alt="مجوز GPL 3.0"></a>
</p>

## ⚠️ برای اتصال به درگاه واقعی، آداپتور باید تکمیل شود

> [!IMPORTANT]
> **این بسته فقط با درگاه نمایشی DemoPay کار می‌کند. هیچ مبلغی کسر نمی‌شود و صفحهٔ پرداخت اطلاعات کارت نمی‌گیرد.**
>
> **برای ساخت آداپتور واقعی، پوشهٔ نمونه، [پرامپت آماده](AI-PROMPT.md) و مستندات API درگاه را به دستیار کدنویسی بدهید. کلید و رمز واقعی را در پرامپت قرار ندهید.**

## 🖥️ ۱. روی هاست نصب کنید

**پیش‌نیازها** · HTTPS معتبر، PHP 8.1 یا بالاتر، MySQL یا MariaDB و افزونه‌های PDO MySQL، cURL و mbstring.

1. در cPanel یک دیتابیس MySQL و کاربر بسازید و دسترسی همان دیتابیس را به کاربر بدهید.
2. پوشه‌ها را مطابق چیدمان زیر منتقل کنید. فایل‌های مخفی `.htaccess` هم همراهشان باشند.

```text
/home/USER/
├── faoxima-pay-app/         # خصوصی، کنار public_html
└── public_html/
    ├── faoxima-pay/         # API و صفحهٔ پرداخت آزمایشی
    ├── faoxima-pay-setup/   # نصب‌کننده
    ├── faoxima-pay-admin/   # پنل مدیریت
    └── faoxima-pay-ui/      # استایل و فونت وزیرمتن
```

3. با دامنهٔ خودتان مسیر `/faoxima-pay-setup/` را باز کنید. کد ورود را از فایل `faoxima-pay-app/setup-code.txt` در File Manager بردارید. پوشهٔ خصوصی باید بیرون از ریشهٔ وب باشد.
4. مشخصات دیتابیس و حساب مدیر را وارد کنید. **کلید API و رمز امضای اعلان** را ذخیره کنید، چون فقط یک بار نشان داده می‌شوند.
5. روی **قفل نصب‌کننده و ورود به مدیریت** بزنید. برای ورودهای بعدی، مسیر `/faoxima-pay-admin/` را باز کنید.

## 🔗 ۲. در فاکسیما وصل کنید

از **مدیریت → تنظیمات درگاه‌ها → کانکتور پرداخت** وارد فرم شوید.

| فیلد | مقدار |
| --- | --- |
| آدرس HTTPS کانکتور | `https://pay.example.com/faoxima-pay` با دامنهٔ خودتان، بدون `/v1` |
| کلید API | کلید `fxpc_…` که نصاب نشان داد |
| ارز | همان ارز انتخاب‌شده در نصاب، `IRR` یا `IRT` |
| محیط آزمایشی | روشن |
| اعلان وضعیت | اختیاری. اگر در خود کانکتور روشن است، اینجا هم روشن کنید و رمز `fxps_…` را وارد کنید. |

**تست اتصال و ذخیره** را بزنید. تست اتصال فقط مسیر سلامت کانکتور را بررسی می‌کند.

## 🧪 ۳. یک پرداخت نمایشی انجام دهید

در ربات یا مینی‌اپ با حساب ادمین، روش پرداخت کانکتور را انتخاب کنید. در صفحهٔ DemoPay می‌توانید **پرداخت موفق**، **پرداخت ناموفق** یا **انصراف** را امتحان کنید. نتیجه و اعلان‌ها در بخش **پرداخت‌ها** در پنل مدیریت کانکتور دیده می‌شوند.

برای پردازش زمان‌بندی‌شدهٔ اعلان‌ها، می‌توانید این فرمان را به‌عنوان کرون روی هاست ثبت کنید.

```text
php /home/USER/faoxima-pay-app/bin/cron.php
```

---

<p align="center">
  <a href="AI-PROMPT.md">پرامپت ساخت آداپتور</a> ·
  <a href="https://mmd-amir.github.io/faoxima-docs/payment-connector.html">مستندات کانکتور پرداخت</a> ·
  <a href="LICENSE">مجوز سورس</a>
</p>
