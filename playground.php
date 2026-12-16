<?php
declare(strict_types=1);

require __DIR__ . '/autoload.php';

use WPDev\SepGateway\Config;
use WPDev\SepGateway\Exception\SepException;
use WPDev\SepGateway\Gateway;
use WPDev\SepGateway\RedirectForm;

// Edit these values, upload this file, then open it in a browser.
$terminalId = '15600770';
$amountIrr = 12000;
$resNum = '1001';
$cellNumber = '09121234567';
$callbackUrl = 'https://admin.tavangary.com/pay/back/saman';

PHP_SAPI === 'cli' && exit("Open playground.php in a browser.\n");

$gateway = new Gateway(new Config($terminalId));

// 1) INIT: request a real token and redirect the browser to SEP.
if (isset($_GET['init'])) {
    try {
        $token = $gateway->startPayment([
            'amount' => $amountIrr,
            'currency' => 'IRR',
            'res_num' => $resNum,
            'redirect_url' => $callbackUrl,
            'cell_number' => $cellNumber,
        ]);

        echo RedirectForm::fromTokenResult($token);
    } catch (SepException $e) {
        echo '<pre>INIT ERROR: ' . htmlspecialchars($e->getMessage()) . '</pre>';
    }
    exit;
}

// 2) CALLBACK + VERIFY: SEP usually POSTs these fields; GET is also supported.
if (isset($_POST['State']) || isset($_GET['State'])) {
    $callback = array_merge($_GET, $_POST); // POST wins over GET, like the old code.
    $result = $gateway->completePayment(
        $callback,
        $resNum,
        $amountIrr,
        static function (): bool {
            return false; // Replace with a database RefNum uniqueness check in production.
        }
    );

    http_response_code($result->success() ? 200 : 400);
    echo '<h1>' . ($result->success() ? 'Payment verified' : 'Payment failed') . '</h1>';
    echo '<pre>' . htmlspecialchars((string) json_encode([
        'message' => $result->message(),
        'RefNum' => $result->refNum(),
        'RRN' => $result->rrn(),
        'TraceNo' => $result->traceNo(),
        'callback' => $result->callback(),
        'verify' => $result->verifyRaw(),
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) . '</pre>';
    exit;
}

echo '<!DOCTYPE html>';
echo '<html lang="fa" dir="rtl">';
echo '<head><meta charset="UTF-8"><title>SEP Classic Playground</title></head>';
echo '<body>';
echo '<h1>SEP live playground (حالت کلاسیک OnlinePG)</h1>';
echo '<p><strong>ترمینال:</strong> ' . htmlspecialchars($terminalId) . '</p>';
echo '<p><strong>مبلغ:</strong> ' . number_format($amountIrr) . ' ریال</p>';
echo '<p><strong>آدرس بازگشت (Callback):</strong> <code>' . htmlspecialchars($callbackUrl) . '</code></p>';
echo '<p><a href="?init=1" style="display:inline-block;padding:10px 20px;background:#008060;color:#fff;text-decoration:none;border-radius:4px;">شروع پرداخت با درگاه کلاسیک سامان</a></p>';
echo '<hr>';
echo '<p><small>برای تست حالت جدید نئو سامان، فایل <a href="playground_neo.php">playground_neo.php</a> را باز کنید.</small></p>';
echo '</body>';
echo '</html>';
