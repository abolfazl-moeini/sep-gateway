<?php
declare(strict_types=1);

/**
 * Self-contained assertions for the SEP library (no PHPUnit, no WordPress).
 *
 * Run: php tests.php
 */

require_once __DIR__ . '/autoload.php';

if (! function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool
    {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface as Psr18ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use WPDev\SepGateway\Amount;
use WPDev\SepGateway\Config;
use WPDev\SepGateway\Exception\SepException;
use WPDev\SepGateway\Gateway;
use WPDev\SepGateway\Http\MockClient;
use WPDev\SepGateway\Http\Psr18Client;
use WPDev\SepGateway\Http\Response;
use WPDev\SepGateway\Phone;
use WPDev\SepGateway\RedirectForm;
use WPDev\SepGateway\Rules;

const TERMINAL = '2015';
const ORDER_ID = '1001';
const AMOUNT = 12000;

$passed = 0;
$failed = 0;
$skipped = 0;

function ok(bool $condition, string $message): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  PASS  {$message}\n";
        return;
    }
    $failed++;
    echo "  FAIL  {$message}\n";
}

/** Optional dependency missing: not a failure, the library still ships without it. */
function skip(string $message): void
{
    global $skipped;
    $skipped++;
    echo "  SKIP  {$message}\n";
}

function same($expected, $actual, string $message): void
{
    $equal = $expected === $actual;
    ok($equal, $message . ($equal ? '' : sprintf(
        ' (expected %s, got %s)',
        var_export($expected, true),
        var_export($actual, true)
    )));
}

/** @return array{0: bool, 1: string, 2: string} [thrown, errorCode, message] */
function catch_sep(callable $fn): array
{
    try {
        $fn();
    } catch (SepException $e) {
        return [true, $e->errorCode(), $e->getMessage()];
    }

    return [false, '', ''];
}

function gateway_with(MockClient $http, string $terminal = TERMINAL): Gateway
{
    return new Gateway(new Config($terminal), $http);
}

/** @param array<string, mixed> $overrides */
function callback_params(array $overrides = []): array
{
    return array_merge([
        'State' => 'OK',
        'Status' => '2',
        'ResNum' => ORDER_ID,
        'RefNum' => 'REF-1',
        'TerminalId' => TERMINAL,
        'Amount' => (string) AMOUNT,
    ], $overrides);
}

/** @param array<string, mixed> $detailOverrides */
function verify_body(array $detailOverrides = [], int $resultCode = 0): array
{
    return [
        'Success' => true,
        'ResultCode' => $resultCode,
        'ResultDescription' => 'OK',
        'TransactionDetail' => array_merge([
            'RefNum' => 'REF-1',
            'TerminalNumber' => (int) TERMINAL,
            'OrginalAmount' => AMOUNT,
            'AffectiveAmount' => AMOUNT,
            'RRN' => '14226761817',
            'StraceNo' => '100428',
        ], $detailOverrides),
    ];
}

$neverUsed = static fn (): bool => false;

echo "== Config ==\n";
[$thrown, $code] = catch_sep(static fn () => new Config(''));
ok($thrown && $code === 'sep_invalid_terminal', 'Empty terminal is rejected');
[$thrown, $code] = catch_sep(static fn () => new Config('not-a-terminal'));
ok($thrown && $code === 'sep_invalid_terminal', 'Non-numeric terminal (MID-like) is rejected');
same(2015, (new Config(' 2015 '))->terminalNumber(), 'Terminal is trimmed and exposed as int');
same(1, (new Config('2015', 0))->httpTimeoutSeconds(), 'Timeout is floored to 1 second');

echo "== Amount / Phone ==\n";
same(10000, Amount::toIrr(1000, 'IRT'), 'IRT auto-converts ×10');
same(1000, Amount::toIrr(1000, 'IRR'), 'IRR stays as-is');
same(10000, Amount::toIrr(1000, 'IRR', Amount::MODE_IRT), 'Explicit IRT mode overrides currency');
same(12000, Amount::toIrr('11999.6', 'IRR'), 'Fractional totals round to integer rial');
ok(! Amount::meetsMinimum(1999) && Amount::meetsMinimum(2000), 'Minimum is 2000 IRR inclusive');
same('9121234567', Phone::toCellNumber('0912 123 4567'), 'Local mobile is normalized');
same('9121234567', Phone::toCellNumber('+98 912 123 4567'), 'Country code is stripped');
same('', Phone::toCellNumber('02112345678'), 'Landline is rejected');
same('', Phone::toCellNumber(null), 'Null phone is safe');

echo "== Rules ==\n";
ok(Rules::isSuccessfulCallback(['Status' => '2', 'RefNum' => 'x']), 'Status 2 with RefNum succeeds');
ok(Rules::isSuccessfulCallback(['State' => 'ok', 'RefNum' => 'x']), 'State OK is case-insensitive');
ok(! Rules::isSuccessfulCallback(['State' => 'OK', 'RefNum' => '']), 'Empty RefNum fails');
ok(! Rules::isSuccessfulCallback(['State' => 'CanceledByUser', 'Status' => '1', 'RefNum' => 'x']), 'Cancel fails');
ok(Rules::resNumMatchesOrder('42', 42), 'ResNum matches int order id');
ok(! Rules::resNumMatchesOrder('', 42), 'Empty ResNum fails');
ok(! Rules::resNumMatchesOrder('420', 42), 'Prefix-like ResNum fails');
ok(Rules::callbackAmountMatches([], AMOUNT), 'Missing callback Amount is tolerated');
ok(! Rules::callbackAmountMatches(['Amount' => '1'], AMOUNT), 'Callback Amount mismatch fails');
same(TERMINAL, Rules::callbackTerminalId(['TerminalId' => TERMINAL, 'MID' => '9999']), 'TerminalId preferred over MID');
same('', Rules::callbackTerminalId(['MID' => TERMINAL]), 'MID alone is not treated as TerminalId');
ok(Rules::callbackTerminalMatches(['MID' => TERMINAL], TERMINAL), 'MID-only callback is tolerated (TerminalId empty)');
ok(Rules::callbackTerminalMatches(['MID' => '9999'], TERMINAL), 'Merchant MID never fails TerminalId match');
ok(Rules::callbackTerminalMatches([], TERMINAL), 'Missing terminal on callback is tolerated');
ok(! Rules::callbackTerminalMatches(['TerminalId' => '9999'], TERMINAL), 'Wrong TerminalId fails');
ok(Rules::isAllowedIpgUrl('https://sep.shaparak.ir/OnlinePG/OnlinePG'), 'Classic host allowed');
ok(! Rules::isAllowedIpgUrl('https://neo-pg.sep.ir/transaction/init'), 'Neo-PG host is not used');
ok(! Rules::isAllowedIpgUrl('http://sep.shaparak.ir/OnlinePG/OnlinePG'), 'Plain HTTP rejected');
ok(! Rules::isAllowedIpgUrl('https://evil.example/phish'), 'Unknown host rejected');
ok(! Rules::isAllowedIpgUrl('https://sep.ir.evil.example/x'), 'Suffix-spoofing host rejected');
ok(! Rules::isAllowedIpgUrl('https://user:pass@sep.shaparak.ir/OnlinePG/OnlinePG'), 'Userinfo in IPG URL rejected');
ok(! Rules::verifiedAmountMatches(['ResultCode' => -2], AMOUNT), 'Negative ResultCode fails');
ok(Rules::verifiedAmountMatches(verify_body([], 2), AMOUNT), 'ResultCode 2 with matching amount passes');
ok(! Rules::verifiedAmountMatches(['ResultCode' => 0, 'TransactionDetail' => []], AMOUNT), 'Missing OrginalAmount fails');
ok(! Rules::verifyDetailMatches(verify_body(['RefNum' => 'OTHER']), 'REF-1', (int) TERMINAL), 'Verify RefNum mismatch fails');
ok(! Rules::verifyDetailMatches(verify_body(['TerminalNumber' => 9999]), 'REF-1', (int) TERMINAL), 'Verify terminal mismatch fails');
same('bad terminal', Rules::sanitizeBankMessage('<script>x</script>bad terminal'), 'Bank HTML is stripped');
same('bad terminal', Rules::sanitizeBankMessage('<b>bad</b> terminal'), 'Inline markup is unwrapped');
same(['a' => 'b'], Rules::normalizeCallbackParams(['a' => 'b', 'nested' => ['x']]), 'Non-scalar callback values are dropped');
same(
    ['State' => 'OK note'],
    Rules::normalizeCallbackParams(['State' => "OK\nnote"]),
    'Newlines in callback values are collapsed'
);
same(
    ['RefNum' => 'REF'],
    Rules::normalizeCallbackParams(['RefNum' => '<style>x{}</style>REF']),
    'Style bodies are removed from callback values'
);

echo "== Token request ==\n";
$http = new MockClient();
$http->enqueueJson(['status' => 1, 'token' => 'tok1'], 200, ['X-IPG-Url' => 'https://neo-pg.sep.ir/transaction/init']);
$token = gateway_with($http)->startPayment([
    'amount' => 1200,
    'currency' => 'IRT',
    'res_num' => ORDER_ID,
    'redirect_url' => 'https://shop.example/callback',
    'cell_number' => '09121234567',
]);
$sent = json_decode((string) json_encode($http->lastRequest()['body'] ?? []), true);
same('https://sep.shaparak.ir/onlinepg/onlinepg', $http->lastRequest()['url'] ?? '', 'Token posts to onlinepg');
same('token', $sent['action'] ?? null, 'action=token');
same(TERMINAL, (string) ($sent['TerminalId'] ?? ''), 'TerminalId comes from config');
same(12000, (int) ($sent['Amount'] ?? 0), 'IRT amount converted to rial');
same(ORDER_ID, (string) ($sent['ResNum'] ?? ''), 'ResNum forwarded');
same('9121234567', (string) ($sent['CellNumber'] ?? ''), 'CellNumber normalized');
ok(! array_key_exists('TokenExpiryInMin', $sent), 'TokenExpiryInMin omitted when unset');
same(Config::FORM_URL, $token->formUrl(), 'X-IPG-Url / Neo-PG is ignored; classic OnlinePG is used');
same(true, $http->lastRequest()['verify_ssl'] ?? null, 'TLS verification is on by default');
same(45, $http->lastRequest()['timeout'] ?? null, 'Configured timeout reaches the HTTP client');

$http = new MockClient();
$http->enqueueJson(['status' => 1, 'token' => 'tok_insecure']);
(new Gateway(new Config(TERMINAL, 10, false), $http))->startPayment([
    'amount' => AMOUNT,
    'res_num' => ORDER_ID,
    'redirect_url' => 'https://shop.example/callback',
]);
same(false, $http->lastRequest()['verify_ssl'] ?? null, 'TLS verification can be disabled explicitly');
same(10, $http->lastRequest()['timeout'] ?? null, 'Custom timeout is forwarded');

$http = new MockClient();
$http->enqueueJson(['status' => 1, 'token' => 'tok2'], 200, ['X-IPG-Url' => 'https://evil.example/phish']);
$token = gateway_with($http)->startPayment([
    'amount' => AMOUNT,
    'res_num' => ORDER_ID,
    'redirect_url' => 'https://shop.example/callback',
    'token_expiry_in_min' => 30,
]);
$sent = json_decode((string) json_encode($http->lastRequest()['body'] ?? []), true);
same(30, (int) ($sent['TokenExpiryInMin'] ?? 0), 'TokenExpiryInMin forwarded when set');
ok(! array_key_exists('CellNumber', $sent), 'CellNumber omitted when empty');
same(Config::FORM_URL, $token->formUrl(), 'X-IPG-Url is ignored even when the host looks trusted');

$http = new MockClient();
$http->enqueueJson(['status' => -1, 'errorCode' => '5', 'errorDesc' => '<b>invalid</b> ResNum']);
[$thrown, $code, $message] = catch_sep(static fn () => gateway_with($http)->startPayment([
    'amount' => AMOUNT,
    'res_num' => ORDER_ID,
    'redirect_url' => 'https://shop.example/callback',
]));
ok($thrown && $code === 'sep_token_rejected', 'status -1 raises sep_token_rejected');
same('invalid ResNum', $message, 'Bank errorDesc is surfaced without HTML');

$http = new MockClient();
$http->enqueueJson(['status' => 1, 'token' => 'never'], 502);
[$thrown, $code] = catch_sep(static fn () => gateway_with($http)->startPayment([
    'amount' => AMOUNT,
    'res_num' => ORDER_ID,
    'redirect_url' => 'https://shop.example/callback',
]));
ok($thrown && $code === 'sep_http', 'Non-2xx status rejects the token even with a valid body');

$http = new MockClient();
$http->enqueue(new Response(200, 'not-json', [], null));
[$thrown, $code] = catch_sep(static fn () => gateway_with($http)->startPayment([
    'amount' => AMOUNT,
    'res_num' => ORDER_ID,
    'redirect_url' => 'https://shop.example/callback',
]));
ok($thrown && $code === 'sep_bad_json', 'Non-JSON body raises sep_bad_json');

$http = new MockClient();
[$thrown, $code] = catch_sep(static fn () => gateway_with($http)->startPayment([
    'amount' => 1999,
    'res_num' => ORDER_ID,
    'redirect_url' => 'https://shop.example/callback',
]));
ok($thrown && $code === 'sep_amount_too_low', 'Below-minimum amount never reaches the network');
same(null, $http->lastRequest(), 'No HTTP call is made for a rejected amount');

$http = new MockClient();
[$thrown, $code] = catch_sep(static fn () => gateway_with($http)->startPayment([
    'amount' => AMOUNT,
    'res_num' => ORDER_ID,
    'redirect_url' => 'not-a-url',
]));
ok($thrown && $code === 'sep_invalid_redirect', 'Invalid RedirectUrl is rejected locally');

$http = new MockClient();
[$thrown, $code] = catch_sep(static fn () => gateway_with($http)->startPayment([
    'amount' => AMOUNT,
    'res_num' => '',
    'redirect_url' => 'https://shop.example/callback',
]));
ok($thrown && $code === 'sep_missing_res_num', 'Empty ResNum is rejected locally');

$http = new MockClient();
$http->enqueueJson(['status' => 1, 'token' => 'tok_opts']);
$token = gateway_with($http)->startPayment([
    'amount' => AMOUNT,
    'res_num' => ORDER_ID,
    'redirect_url' => 'https://shop.example/callback',
    'wage' => 100,
    'affective_amount' => 11000,
    'hashed_card_number' => 'md5hashhere',
    'res_num1' => 'campaign-a',
    'res_num2' => 'store-1',
]);
$sent = json_decode((string) json_encode($http->lastRequest()['body'] ?? []), true);
same(100, (int) ($sent['Wage'] ?? 0), 'Wage forwarded');
same(11000, (int) ($sent['AffectiveAmount'] ?? 0), 'AffectiveAmount forwarded');
same('md5hashhere', (string) ($sent['HashedCardNumber'] ?? ''), 'HashedCardNumber forwarded');
same('campaign-a', (string) ($sent['ResNum1'] ?? ''), 'ResNum1 forwarded');
same('store-1', (string) ($sent['ResNum2'] ?? ''), 'ResNum2 forwarded');
ok($token->token() === 'tok_opts', 'Optional-field token request succeeds');

$http = new MockClient();
[$thrown, $code] = catch_sep(static fn () => gateway_with($http)->startPayment([
    'amount' => AMOUNT,
    'res_num' => ORDER_ID,
    'redirect_url' => 'https://shop.example/callback',
    'token_expiry_in_min' => 5,
]));
ok($thrown && $code === 'sep_invalid_token_expiry', 'TokenExpiryInMin below 20 is rejected');
same(null, $http->lastRequest(), 'No HTTP call for invalid token expiry');

$http = new MockClient();
[$thrown, $code] = catch_sep(static fn () => gateway_with($http)->startPayment([
    'amount' => AMOUNT,
    'res_num' => ORDER_ID,
    'redirect_url' => 'https://shop.example/callback',
    'token_expiry_in_min' => 99999,
]));
ok($thrown && $code === 'sep_invalid_token_expiry', 'TokenExpiryInMin above 3600 is rejected');

$http = new MockClient();
[$thrown, $code] = catch_sep(static fn () => gateway_with($http)->startPayment([
    'amount' => AMOUNT,
    'res_num' => ORDER_ID,
    'redirect_url' => 'https://shop.example/' . str_repeat('a', 2100),
]));
ok($thrown && $code === 'sep_redirect_too_long', 'RedirectUrl over 2083 chars is rejected');

$http = new MockClient();
[$thrown, $code] = catch_sep(static fn () => gateway_with($http)->startPayment([
    'amount' => AMOUNT,
    'res_num' => ORDER_ID,
    'redirect_url' => 'https://shop.example/' . str_repeat('b', 1540),
    'get_method' => true,
]));
ok($thrown && $code === 'sep_redirect_too_long', 'GetMethod RedirectUrl over 1538 chars is rejected');

echo "== Verify ==\n";
$http = new MockClient();
$http->enqueue(new SepException('timed out', 'sep_http_timeout'));
$http->enqueueJson(verify_body());
$verify = gateway_with($http)->client()->verifyTransaction('REF-1');
same(0, $verify->resultCode(), 'Verify retries once after a transport timeout');
same(AMOUNT, $verify->originalAmount(), 'OrginalAmount is exposed');
same('14226761817', $verify->rrn(), 'RRN is exposed');
same('100428', $verify->traceNo(), 'StraceNo is exposed');

$http = new MockClient();
$http->enqueue(new SepException('connection reset', 'sep_http_failed'));
$http->enqueueJson(verify_body());
same(
    0,
    gateway_with($http)->client()->verifyTransaction('REF-1')->resultCode(),
    'Verify retries once after a dropped connection'
);

$http = new MockClient();
$http->enqueue(new SepException('down', 'sep_http_failed'));
$http->enqueue(new SepException('down', 'sep_http_failed'));
[$thrown, $code] = catch_sep(static fn () => gateway_with($http)->client()->verifyTransaction('REF-1'));
ok($thrown && $code === 'sep_http_failed', 'Verify gives up after the second transport failure');

$http = new MockClient();
$http->enqueue(new SepException('down', 'sep_http_failed'));
$http->enqueueJson(['status' => 1, 'token' => 'unused']);
[$thrown, $code] = catch_sep(static fn () => gateway_with($http)->startPayment([
    'amount' => AMOUNT,
    'res_num' => ORDER_ID,
    'redirect_url' => 'https://shop.example/callback',
]));
ok($thrown && $code === 'sep_http_failed', 'Token request never retries (avoids duplicate tokens)');

$http = new MockClient();
$http->enqueueJson(['ResultCode' => -6, 'ResultDescription' => 'expired']);
[$thrown, $code, $message] = catch_sep(static fn () => gateway_with($http)->client()->verifyTransaction('REF-1'));
ok($thrown && $code === 'sep_verify_failed', 'Negative ResultCode raises sep_verify_failed');
same('expired', $message, 'ResultDescription is surfaced');

$http = new MockClient();
[$thrown, $code] = catch_sep(static fn () => gateway_with($http)->client()->verifyTransaction(''));
ok($thrown && $code === 'sep_missing_ref_num', 'Empty RefNum never reaches the network');

$http = new MockClient();
$http->enqueueJson(verify_body());
gateway_with($http)->client()->verifyTransaction('REF-1');
$sent = json_decode((string) json_encode($http->lastRequest()['body'] ?? []), true);
same('REF-1', (string) ($sent['RefNum'] ?? ''), 'Verify sends RefNum');
same((int) TERMINAL, $sent['TerminalNumber'] ?? null, 'Verify sends integer TerminalNumber (not TerminalId)');
ok(! array_key_exists('TerminalId', $sent), 'Verify does not send TerminalId');

echo "== Reverse ==\n";
$http = new MockClient();
$http->enqueueJson(verify_body());
$reverse = gateway_with($http)->reversePayment('REF-1');
same(0, $reverse->resultCode(), 'Reverse succeeds with ResultCode 0');
same(Config::REVERSE_URL, $http->lastRequest()['url'] ?? '', 'Reverse posts to ReverseTransaction URL');
$sent = json_decode((string) json_encode($http->lastRequest()['body'] ?? []), true);
same('REF-1', (string) ($sent['RefNum'] ?? ''), 'Reverse sends RefNum');
same((int) TERMINAL, $sent['TerminalNumber'] ?? null, 'Reverse sends integer TerminalNumber');
ok(! array_key_exists('TerminalId', $sent), 'Reverse does not send TerminalId');

$http = new MockClient();
$http->enqueueJson(['ResultCode' => 5, 'ResultDescription' => 'already reversed']);
[$thrown, $code] = catch_sep(static fn () => gateway_with($http)->client()->reverseTransaction('REF-1'));
ok($thrown && $code === 'sep_reverse_failed', 'Reverse ResultCode 5 raises sep_reverse_failed');

echo "== completePayment ==\n";
$http = new MockClient();
$http->enqueueJson(verify_body());
$result = gateway_with($http)->completePayment(callback_params(), ORDER_ID, AMOUNT, $neverUsed);
ok($result->success() && $result->status() === 'paid', 'Happy path completes');
same('REF-1', $result->refNum(), 'RefNum captured');
same('14226761817', $result->rrn(), 'RRN captured');
same('100428', $result->traceNo(), 'TraceNo captured');

$cases = [
    ['cancel', callback_params(['State' => 'CanceledByUser', 'Status' => '1', 'RefNum' => '']), 'cancelled', 'callback rejected'],
    ['failed state', callback_params(['State' => 'Failed', 'Status' => '3', 'RefNum' => '']), 'failed', 'callback rejected'],
    ['ResNum mismatch', callback_params(['ResNum' => '9999']), 'failed', 'ResNum mismatch'],
    ['Amount mismatch', callback_params(['Amount' => '1']), 'failed', 'Amount mismatch'],
    ['Terminal mismatch', callback_params(['TerminalId' => '9999']), 'failed', 'TerminalId mismatch'],
];
foreach ($cases as [$label, $params, $expectedStatus, $needle]) {
    $http = new MockClient();
    $result = gateway_with($http)->completePayment($params, ORDER_ID, AMOUNT, $neverUsed);
    ok(
        ! $result->success() && $result->status() === $expectedStatus && strpos($result->message(), $needle) !== false,
        "Rejects {$label} as {$expectedStatus}"
    );
    same(null, $http->lastRequest(), "No verify call for {$label}");
}

$http = new MockClient();
$http->enqueueJson(verify_body());
$midOnly = callback_params(['TerminalId' => '', 'MID' => '999888']);
$result = gateway_with($http)->completePayment($midOnly, ORDER_ID, AMOUNT, $neverUsed);
ok($result->success(), 'Callback with merchant MID and empty TerminalId still verifies');
same(true, $http->lastRequest() !== null, 'Verify is called when only MID is present');

$http = new MockClient();
$result = gateway_with($http)->completePayment(
    callback_params(),
    ORDER_ID,
    AMOUNT,
    static fn (): bool => true
);
ok(! $result->success() && strpos($result->message(), 'double spend') !== false, 'Reused RefNum is blocked');
same(null, $http->lastRequest(), 'No verify call for a reused RefNum');

$http = new MockClient();
$http->enqueueJson(verify_body(['OrginalAmount' => 999]));
$result = gateway_with($http)->completePayment(callback_params(), ORDER_ID, AMOUNT, $neverUsed);
ok(! $result->success() && strpos($result->message(), 'verify amount mismatch') !== false, 'Verify amount mismatch fails');

$http = new MockClient();
$http->enqueueJson(verify_body(['RefNum' => 'OTHER']));
$result = gateway_with($http)->completePayment(callback_params(), ORDER_ID, AMOUNT, $neverUsed);
ok(! $result->success() && strpos($result->message(), 'RefNum/TerminalNumber') !== false, 'Verify detail mismatch fails');

$http = new MockClient();
$http->enqueueJson(['ResultCode' => -6, 'ResultDescription' => '<i>expired</i>']);
$result = gateway_with($http)->completePayment(callback_params(), ORDER_ID, AMOUNT, $neverUsed);
ok(! $result->success() && strpos($result->message(), 'expired') !== false, 'Verify failure message is surfaced');
ok(strpos($result->message(), '<i>') === false, 'Verify failure message carries no HTML');

$http = new MockClient();
$http->enqueueJson(['ResultCode' => 0, 'TransactionDetail' => ['OrginalAmount' => AMOUNT]]);
$result = gateway_with($http)->completePayment(
    callback_params(['RRN' => '555', 'TraceNo' => '777']),
    ORDER_ID,
    AMOUNT,
    $neverUsed
);
ok($result->success(), 'Sparse TransactionDetail still completes');
same('555', $result->rrn(), 'RRN falls back to callback value');
same('777', $result->traceNo(), 'TraceNo falls back to callback value');

echo "== RedirectForm ==\n";
$html = RedirectForm::render('tok"><script>', 'https://evil.example/phish');
ok(strpos($html, 'action="' . Config::FORM_URL . '"') !== false, 'Untrusted action falls back to SEP form URL');
ok(strpos($html, '<script>alert') === false, 'No injected script survives');
ok(strpos($html, 'value="tok&quot;&gt;&lt;script&gt;"') !== false, 'Token is attribute-escaped');
ok(strpos($html, 'name="Token"') !== false, 'Form posts Token');
ok(strpos($html, 'name="GetMethod"') === false, 'Default form omits GetMethod (classic POST callback)');
$htmlGet = RedirectForm::render('tok123', Config::FORM_URL, 'go', true);
ok(strpos($htmlGet, 'name="GetMethod" value="true"') !== false, 'GetMethod=true is rendered when requested');
same(
    Config::SEND_TOKEN_URL . '?token=tok%2F1',
    RedirectForm::sendTokenUrl('tok/1'),
    'SendToken GET URL encodes the token'
);
[$thrown, $code] = catch_sep(static fn () => RedirectForm::render(''));
ok($thrown && $code === 'sep_missing_token', 'Empty token is rejected');
[$thrown, $code] = catch_sep(static fn () => RedirectForm::sendTokenUrl(''));
ok($thrown && $code === 'sep_missing_token', 'Empty token rejected for SendToken URL');

echo "== GetMethod round-trip ==\n";
$http = new MockClient();
$http->enqueueJson(['status' => 1, 'token' => 'tok_get']);
$getToken = gateway_with($http)->startPayment([
    'amount' => AMOUNT,
    'res_num' => ORDER_ID,
    'redirect_url' => 'https://shop.example/callback',
    'get_method' => true,
]);
ok($getToken->getMethod(), 'TokenResult remembers the GetMethod choice');
ok(
    strpos(RedirectForm::fromTokenResult($getToken), 'name="GetMethod" value="true"') !== false,
    'Redirect form repeats GetMethod from the token request'
);
ok(
    strpos(RedirectForm::fromTokenResult($getToken, 'go', false), 'name="GetMethod"') === false,
    'Explicit GetMethod=false omits the field (classic POST callback)'
);
$sent = json_decode((string) json_encode($http->lastRequest()['body'] ?? []), true);
ok(! array_key_exists('GetMethod', $sent), 'GetMethod is a form field, never part of the token payload');

$http = new MockClient();
$http->enqueueJson(['status' => 1, 'token' => 'tok_post']);
$postToken = gateway_with($http)->startPayment([
    'amount' => AMOUNT,
    'res_num' => ORDER_ID,
    'redirect_url' => 'https://shop.example/callback',
]);
ok(! $postToken->getMethod(), 'GetMethod defaults to false (POST callback)');
ok(
    strpos(RedirectForm::fromTokenResult($postToken), 'name="GetMethod"') === false,
    'Default token omits GetMethod'
);

echo "== PSR-18 bridge ==\n";
if (! interface_exists(Psr18ClientInterface::class) || ! class_exists(Psr17Factory::class)) {
    skip('PSR-18 bridge (run "composer install" in this package to cover Psr18Client)');
} else {
    $psr17 = new Psr17Factory();

    $recording = new class ($psr17) implements Psr18ClientInterface {
        public ?RequestInterface $lastRequest = null;
        public int $calls = 0;
        /** @var list<ResponseInterface|\Throwable> */
        private array $queue = [];
        private Psr17Factory $factory;

        public function __construct(Psr17Factory $factory)
        {
            $this->factory = $factory;
        }

        public function enqueueJson(array $json, int $status = 200, array $headers = []): void
        {
            $response = $this->factory->createResponse($status)
                ->withBody($this->factory->createStream((string) json_encode($json, JSON_UNESCAPED_UNICODE)));
            foreach ($headers as $name => $value) {
                $response = $response->withHeader((string) $name, (string) $value);
            }
            $this->queue[] = $response;
        }

        public function enqueueException(\Throwable $e): void
        {
            $this->queue[] = $e;
        }

        /** Drop responses left over by tests that fail before sendRequest(). */
        public function reset(): void
        {
            $this->queue = [];
        }

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->lastRequest = $request;
            $this->calls++;
            if ($this->queue === []) {
                throw new class ('PSR-18 mock queue empty') extends \RuntimeException implements ClientExceptionInterface {
                };
            }
            $next = array_shift($this->queue);
            if ($next instanceof \Throwable) {
                throw $next;
            }

            return $next;
        }
    };

    $recording->enqueueJson(
        ['status' => 1, 'token' => 'tok_psr18'],
        200,
        ['X-IPG-Url' => 'https://neo-pg.sep.ir/transaction/init']
    );
    $configured = [];
    $bridge = new Psr18Client(
        $recording,
        $psr17,
        $psr17,
        static function (RequestInterface $request, int $timeout, bool $verifySsl) use (&$configured): RequestInterface {
            $configured = ['timeout' => $timeout, 'verify_ssl' => $verifySsl];

            return $request->withHeader('X-Test-Timeout', (string) $timeout);
        }
    );
    $token = (new Gateway(new Config(TERMINAL, 12, false), $bridge))->startPayment([
        'amount' => AMOUNT,
        'res_num' => ORDER_ID,
        'redirect_url' => 'https://shop.example/callback',
        'cell_number' => '09121234567',
    ]);
    same('tok_psr18', $token->token(), 'PSR-18 bridge returns the token');
    same(Config::FORM_URL, $token->formUrl(), 'PSR-18 token still uses classic OnlinePG form URL');
    same('POST', $recording->lastRequest !== null ? $recording->lastRequest->getMethod() : null, 'PSR-18 sends POST');
    same(
        'application/json',
        $recording->lastRequest !== null ? $recording->lastRequest->getHeaderLine('Content-Type') : null,
        'PSR-18 sets JSON Content-Type'
    );
    same(
        '',
        $recording->lastRequest !== null ? $recording->lastRequest->getHeaderLine('Accept') : 'missing',
        'Accept is omitted so SEP stays on classic OnlinePG'
    );
    $sent = json_decode((string) ($recording->lastRequest !== null ? $recording->lastRequest->getBody() : ''), true);
    same(TERMINAL, (string) ($sent['TerminalId'] ?? ''), 'PSR-18 body carries TerminalId');
    same(['timeout' => 12, 'verify_ssl' => false], $configured, 'configureRequest receives Config timeout/TLS');
    same(
        '12',
        $recording->lastRequest !== null ? $recording->lastRequest->getHeaderLine('X-Test-Timeout') : null,
        'configureRequest can mutate the PSR-7 request'
    );

    $timeoutEx = new class ($psr17->createRequest('POST', 'https://example.test')) extends \RuntimeException implements NetworkExceptionInterface {
        private RequestInterface $request;

        public function __construct(RequestInterface $request)
        {
            $this->request = $request;
            parent::__construct('cURL error 28: Operation timed out');
        }

        public function getRequest(): RequestInterface
        {
            return $this->request;
        }
    };
    $recording->enqueueException($timeoutEx);
    $recording->enqueueException($timeoutEx);
    [$thrown, $code] = catch_sep(static fn () => (new Gateway(new Config(TERMINAL), $bridge))->client()->verifyTransaction('REF-1'));
    ok($thrown && $code === 'sep_http_timeout', 'PSR-18 NetworkException timeout maps to sep_http_timeout');

    $failEx = new class ($psr17->createRequest('POST', 'https://example.test')) extends \RuntimeException implements NetworkExceptionInterface {
        private RequestInterface $request;

        public function __construct(RequestInterface $request)
        {
            $this->request = $request;
            parent::__construct('Could not resolve host');
        }

        public function getRequest(): RequestInterface
        {
            return $this->request;
        }
    };
    $recording->enqueueException($failEx);
    $recording->enqueueException($failEx);
    [$thrown, $code] = catch_sep(static fn () => (new Gateway(new Config(TERMINAL), $bridge))->client()->verifyTransaction('REF-1'));
    ok($thrown && $code === 'sep_http_failed', 'PSR-18 NetworkException non-timeout maps to sep_http_failed');

    // Generic ClientExceptionInterface (not Network) with timeout wording still maps for retries.
    $clientTimeout = new class ('HTTP timeout after 45s') extends \RuntimeException implements ClientExceptionInterface {
    };
    $recording->enqueueException($clientTimeout);
    $recording->enqueueException($clientTimeout);
    [$thrown, $code] = catch_sep(static fn () => (new Gateway(new Config(TERMINAL), $bridge))->client()->verifyTransaction('REF-1'));
    ok($thrown && $code === 'sep_http_timeout', 'PSR-18 ClientException timeout wording maps to sep_http_timeout');

    [$thrown, $code] = catch_sep(static fn () => new Psr18Client($recording, $psr17, $psr17, 'not-callable'));
    ok($thrown && $code === 'sep_invalid_psr18_config', 'Non-callable configureRequest is rejected');

    $badConfigure = new Psr18Client(
        $recording,
        $psr17,
        $psr17,
        static fn (): string => 'nope'
    );
    $recording->enqueueJson(['status' => 1, 'token' => 'unused']);
    [$thrown, $code] = catch_sep(static fn () => (new Gateway(new Config(TERMINAL), $badConfigure))->startPayment([
        'amount' => AMOUNT,
        'res_num' => ORDER_ID,
        'redirect_url' => 'https://shop.example/callback',
    ]));
    ok($thrown && $code === 'sep_invalid_psr18_config', 'configureRequest must return RequestInterface');

    $recording->reset();

    // A malformed request is deterministic: it must fail fast instead of being retried.
    $requestEx = new class ($psr17->createRequest('POST', 'https://example.test')) extends \RuntimeException implements RequestExceptionInterface {
        private RequestInterface $request;

        public function __construct(RequestInterface $request)
        {
            $this->request = $request;
            parent::__construct('Request body is not valid');
        }

        public function getRequest(): RequestInterface
        {
            return $this->request;
        }
    };
    $recording->enqueueException($requestEx);
    $before = $recording->calls;
    [$thrown, $code] = catch_sep(static fn () => (new Gateway(new Config(TERMINAL), $bridge))->client()->verifyTransaction('REF-1'));
    ok($thrown && $code === 'sep_http_request_invalid', 'PSR-18 RequestException maps to a non-retryable code');
    same(1, $recording->calls - $before, 'A malformed request is never retried');

    // Third-party clients that ignore PSR-18 must not leak foreign exceptions.
    $recording->enqueueException(new \TypeError('Argument #1 must be of type array, string given'));
    $recording->enqueueException(new \TypeError('Argument #1 must be of type array, string given'));
    [$thrown, $code, $message] = catch_sep(
        static fn () => (new Gateway(new Config(TERMINAL), $bridge))->client()->verifyTransaction('REF-1')
    );
    ok($thrown && $code === 'sep_http_failed', 'Non-PSR exception from an injected client becomes a SepException');
    ok(strpos($message, 'must be of type array') !== false, 'Original transport error is preserved in the message');

    $recording->enqueueException(new SepException('mock is empty', 'sep_mock_empty'));
    [$thrown, $code] = catch_sep(static fn () => (new Gateway(new Config(TERMINAL), $bridge))->startPayment([
        'amount' => AMOUNT,
        'res_num' => ORDER_ID,
        'redirect_url' => 'https://shop.example/callback',
    ]));
    ok($thrown && $code === 'sep_mock_empty', 'A SepException from the injected client passes through unwrapped');

    $recording->enqueueException(new \TypeError('boom'));
    $recording->enqueueException(new \TypeError('boom'));
    $result = (new Gateway(new Config(TERMINAL), $bridge))->completePayment(
        callback_params(),
        ORDER_ID,
        AMOUNT,
        $neverUsed
    );
    ok(
        ! $result->success() && strpos($result->message(), 'SEP verify failed') !== false,
        'completePayment survives a misbehaving injected client instead of crashing'
    );
}

printf("\n%d passed, %d failed, %d skipped\n", $passed, $failed, $skipped);
exit($failed === 0 ? 0 : 1);
