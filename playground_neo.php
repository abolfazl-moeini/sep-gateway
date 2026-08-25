<?php
declare(strict_types=1);

// Enable error reporting for debugging on server
ini_set('display_errors', '1');
error_reporting(E_ALL);

require __DIR__ . '/autoload.php';

use WPDev\SepGateway\Config;
use WPDev\SepGateway\Gateway;
use WPDev\SepGateway\Http\ClientInterface;
use WPDev\SepGateway\Http\CurlClient;
use WPDev\SepGateway\Http\Response;

// Edit these values, upload this file, then open it in a browser.
$terminalId = '10000000';
$amountIrr = 12000;
$resNum = '1001';
$cellNumber = '09121234567';
$callbackUrl = 'https://example.com/playground_neo.php';

PHP_SAPI === 'cli' && exit("Open playground_neo.php in a browser.\n");

// Custom HTTP Client for Neo-PG that sends `Accept: application/json`
$neoHttpClient = new class implements ClientInterface {
    private CurlClient $inner;
    /** @var array<string, string> */
    public array $lastResponseHeaders = [];

    public function __construct()
    {
        $this->inner = new CurlClient();
    }

    /**
     * @param array<string, mixed>|string $body
     * @param array<string, string> $headers
     */
    public function postJson(
        string $url,
        $body,
        array $headers = [],
        int $timeoutSeconds = 45,
        bool $verifySsl = true
    ): Response {
        // Neo-PG requires Accept: application/json so SEP returns X-IPG-Url header pointing to neo-pg.sep.ir
        $headers['Accept'] = 'application/json';
        $response = $this->inner->postJson($url, $body, $headers, $timeoutSeconds, $verifySsl);
        $this->lastResponseHeaders = $response->headers();
        return $response;
    }
};

$config = new Config($terminalId);
$gateway = new Gateway($config, $neoHttpClient);

// 1) INIT: request a token and redirect to Neo-PG (neo-pg.sep.ir)
if (isset($_GET['init'])) {
    try {
        $tokenResult = $gateway->startPayment([
            'amount' => $amountIrr,
            'currency' => 'IRR',
            'res_num' => $resNum,
            'redirect_url' => $callbackUrl,
            'cell_number' => $cellNumber,
        ]);

        // In Neo-PG mode, use X-IPG-Url from SEP response header, or fallback to default Neo-PG URL
        $neoUrl = $neoHttpClient->lastResponseHeaders['x-ipg-url'] ?? 'https://neo-pg.sep.ir/transaction/init';
        if (trim($neoUrl) === '') {
            $neoUrl = 'https://neo-pg.sep.ir/transaction/init';
        }

        $tokenStr = htmlspecialchars($tokenResult->token(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $actionUrl = htmlspecialchars($neoUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        echo <<<HTML
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>هدایت به درگاه نئو سامان (Neo-PG)</title>
</head>
<body>
    <p>در حال هدایت به درگاه پرداخت نئو سامان (Neo-PG)...</p>
    <form id="sep_payment_form" method="post" action="{$actionUrl}">
        <input type="hidden" name="Token" value="{$tokenStr}">
        <noscript><button type="submit">پرداخت</button></noscript>
    </form>
    <script>document.getElementById("sep_payment_form").submit();</script>
</body>
</html>
HTML;
    } catch (\Throwable $e) {
        echo '<pre>INIT ERROR: ' . htmlspecialchars($e->getMessage()) . "\n" . htmlspecialchars($e->getTraceAsString()) . '</pre>';
    }
    exit;
}

// 2) CALLBACK + VERIFY: SEP POSTs (or GETs) to callback URL
if (isset($_POST['State']) || isset($_GET['State'])) {
    try {
        $callback = array_merge($_GET, $_POST);
        $result = $gateway->completePayment(
            $callback,
            $resNum,
            $amountIrr,
            static function (): bool {
                return false; // Replace with a database RefNum uniqueness check in production.
            }
        );

        http_response_code($result->success() ? 200 : 400);
        echo '<h1>' . ($result->success() ? 'Payment verified (Neo-PG)' : 'Payment failed (Neo-PG)') . '</h1>';
        echo '<pre>' . htmlspecialchars((string) json_encode([
            'message' => $result->message(),
            'RefNum' => $result->refNum(),
            'RRN' => $result->rrn(),
            'TraceNo' => $result->traceNo(),
            'callback' => $result->callback(),
            'verify' => $result->verifyRaw(),
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) . '</pre>';
    } catch (\Throwable $e) {
        echo '<pre>CALLBACK / VERIFY ERROR: ' . htmlspecialchars($e->getMessage()) . "\n" . htmlspecialchars($e->getTraceAsString()) . '</pre>';
    }
    exit;
}

echo '<!DOCTYPE html>';
echo '<html lang="fa" dir="rtl">';
echo '<head><meta charset="UTF-8"><title>SEP Neo-PG Playground</title></head>';
echo '<body>';
echo '<h1>SEP live playground (حالت جدید Neo-PG)</h1>';
echo '<p><strong>ترمینال:</strong> ' . htmlspecialchars($terminalId) . '</p>';
echo '<p><strong>مبلغ:</strong> ' . number_format($amountIrr) . ' ریال</p>';
echo '<p><strong>آدرس بازگشت (Callback):</strong> <code>' . htmlspecialchars($callbackUrl) . '</code></p>';
echo '<p><a href="?init=1" style="display:inline-block;padding:10px 20px;background:#0066cc;color:#fff;text-decoration:none;border-radius:4px;">شروع پرداخت با Neo-PG</a></p>';
echo '<hr>';
echo '<p><small>برای تست حالت درگاه کلاسیک سامان، فایل <a href="playground.php">playground.php</a> را باز کنید.</small></p>';
echo '</body>';
echo '</html>';
