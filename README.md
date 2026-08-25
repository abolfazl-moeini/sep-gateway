# SEP Gateway

کلاینت **بدون وابستگی به فریم‌ورک** برای درگاه پرداخت اینترنتی بانک سامان (**SEP OnlinePG**).

> PHP ≥ 7.4 · Token → Redirect → Callback → Verify · اختیاری: Reverse · تزریق HTTP با **PSR-18**

---

## TL;DR

| موضوع | توضیح |
| --- | --- |
| چه می‌کند | Token، فرم هدایت به درگاهٔ کلاسیک OnlinePG، Verify اجباری، Reverse اختیاری (Neo-PG / `X-IPG-Url` دنبال نمی‌شود) |
| چه نیست | پلاگین وردپرس / ووکامرس / لاراول — فقط کتابخانهٔ خالص PHP |
| پیش‌نیاز SEP | IP سرور ایران ثبت‌شده، **TerminalId** (نه MID)، HTTPS، حداقل مبلغ **۲۰۰۰ ریال** |
| حمل‌ونقل HTTP | پیش‌فرض `CurlClient`؛ یا هر کلاینت PSR-18 (Guzzle / `wp_remote_*`) با `Psr18Client` |

---

## نصب

```bash
composer require wpdev/sep-gateway
```

برای توسعه / تست (فکتوری PSR-17):

```bash
composer require --dev nyholm/psr7
```

---

## استفادهٔ سریع

```php
use WPDev\SepGateway\Config;
use WPDev\SepGateway\Gateway;
use WPDev\SepGateway\RedirectForm;

$gateway = new Gateway(new Config('2015')); // فقط TerminalId عددی

// ۱) شروع پرداخت
$token = $gateway->startPayment([
    'amount'       => 12000,              // ریال (یا currency=IRT برای تومان)
    'res_num'      => (string) $orderId,  // یکتا سمت شما
    'redirect_url' => 'https://shop.example/callback',
    'cell_number'  => '09121234567',      // اختیاری
]);

// ۲) هدایت خریدار (از دامنهٔ ثبت‌شده نزد SEP)
echo RedirectForm::fromTokenResult($token);

// ۳) Callback — فقط اگر State=OK / Status=2 و RefNum پر باشد
$result = $gateway->completePayment(
    $_POST ?: $_GET,
    $orderId,
    12000, // مبلغ سفارش به ریال
    fn (string $refNum): bool => $this->refNumAlreadyUsed($refNum) // ضد double-spend
);

if ($result->success()) {
    // paid — $result->refNum(), rrn(), traceNo()
}
```

### تزریق HTTP (Guzzle / وردپرس)

```php
use WPDev\SepGateway\Http\Psr18Client;

// کلاینت PSR-18 خودتان + فکتوری PSR-17
$http = new Psr18Client($psr18Client, $requestFactory, $streamFactory);
$gateway = new Gateway(new Config('2015'), $http);
```

Timeout و TLS را روی خود کلاینت تزریقی تنظیم کنید (PSR-18 آپشن per-request استاندارد ندارد).

`Psr18Client` هر خطای کلاینت تزریقی را به `SepException` تبدیل می‌کند:

| خطای PSR-18 | کد SepException | تلاش مجدد در Verify/Reverse |
| --- | --- | --- |
| `NetworkExceptionInterface` با متن timeout | `sep_http_timeout` | بله |
| سایر `ClientExceptionInterface` | `sep_http_failed` | بله |
| `RequestExceptionInterface` (درخواست نامعتبر) | `sep_http_request_invalid` | خیر |
| استثنای غیر PSR (مثلاً `TypeError`) | `sep_http_failed` | بله |

---

## نکات حیاتی (مستند SEP)

1. **Verify اجباری** است (حداکثر ~۳۰ دقیقه)؛ بدون آن تراکنش Reverse خودکار می‌شود.
2. **RefNum را در دیتابیس خودتان یکتا نگه دارید** — SEP مصرف مجدد را رد نمی‌کند.
3. همیشه **`OrginalAmount`** (املای API) را با مبلغ سفارش مقایسه کنید.
4. در Verify/Reverse فیلد ترمینال **`TerminalNumber`** است، نه `TerminalId`.
5. Redirect فقط از دامنهٔ ثبت‌شده (Referrer معتبر).
6. **Neo-PG دنبال نمی‌شود:** هدر `X-IPG-Url` و هدر `Accept: application/json` باعث هدایت به `neo-pg.sep.ir` می‌شوند؛ ترمینال‌های کلاسیک باید به `https://sep.shaparak.ir/OnlinePG/OnlinePG` بروند.

---

## ساختار مختصر

```
src/
  Gateway.php          # جریان سطح بالا
  Client.php           # Token / Verify / Reverse
  Config.php           # ترمینال + URLها
  RedirectForm.php     # فرم POST یا SendToken GET
  Rules.php            # اعتبارسنجی خالص (بدون I/O)
  Http/
    CurlClient.php     # پیش‌فرض
    Psr18Client.php    # آداپتر PSR-18
    MockClient.php     # تست
```

---

## تست

```bash
composer install     # برای مسیر PSR-18 (nyholm/psr7)
php tests.php        # مجموعه تست کامل
php playground_mock.php  # مثال‌ها و جریان‌های Mock/CLI
```

بدون `composer install` هم کتابخانه با `CurlClient` کار می‌کند؛ autoloader داخلی جایگزین می‌شود.

برای تست واقعی init → callback → verify، فایل `playground.php` را روی یک URL
عمومی HTTPS قرار دهید و مقادیر ابتدای فایل را ویرایش کنید. این فایل فقط در
مرورگر اجرا می‌شود، callbackهای واقعی `POST` و `GET` بانک را دریافت می‌کند و
پس از اعتبارسنجی، VerifyTransaction واقعی می‌فرستد.

---

## مجوز

MIT — متن کامل مجوز در فایل `LICENSE` قرار دارد.
