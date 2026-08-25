<?php
declare(strict_types=1);

/**
 * Playground for the framework-agnostic SEP gateway library.
 *
 * Usage:
 *   php playground_mock.php
 *   php playground_mock.php rules
 *   php playground_mock.php mock-flow
 *   php playground_mock.php form
 *   php playground_mock.php token   # live (needs SEP_TERMINAL_ID + network)
 *   php playground_mock.php verify  # live (needs SEP_TERMINAL_ID + SEP_REF_NUM)
 *
 * Env / inline config at top of this file.
 */

require_once __DIR__ . '/autoload.php';

    use WPDev\SepGateway\Amount;
    use WPDev\SepGateway\Config;
    use WPDev\SepGateway\Dto\TokenResult;
    use WPDev\SepGateway\Exception\SepException;
    use WPDev\SepGateway\Gateway;
    use WPDev\SepGateway\Http\MockClient;
    use WPDev\SepGateway\Http\Psr18Client;
    use WPDev\SepGateway\Http\Response;
    use WPDev\SepGateway\Phone;
    use WPDev\SepGateway\RedirectForm;
    use WPDev\SepGateway\Rules;

// ---------------------------------------------------------------------------
// Local config (override with environment variables when needed)
// ---------------------------------------------------------------------------
$TERMINAL_ID = getenv('SEP_TERMINAL_ID') ?: '2015';
$AMOUNT_IRR = (int) (getenv('SEP_AMOUNT') ?: 12000);
$RES_NUM = getenv('SEP_RES_NUM') ?: '1001';
$REDIRECT_URL = getenv('SEP_REDIRECT_URL') ?: 'https://example.com/payment/callback';
$CELL = getenv('SEP_CELL') ?: '09121234567';
$REF_NUM = getenv('SEP_REF_NUM') ?: '';
$COMMAND = $argv[1] ?? 'help';

main($COMMAND, [
    'terminal_id' => $TERMINAL_ID,
    'amount' => $AMOUNT_IRR,
    'res_num' => $RES_NUM,
    'redirect_url' => $REDIRECT_URL,
    'cell' => $CELL,
    'ref_num' => $REF_NUM,
]);

/**
 * @param array{terminal_id: string, amount: int, res_num: string, redirect_url: string, cell: string, ref_num: string} $cfg
 */
function main(string $command, array $cfg): void
{
    switch ($command) {
        case 'help':
        case '-h':
        case '--help':
            print_help();
            break;
        case 'rules':
            demo_rules();
            break;
        case 'mock-flow':
            demo_mock_flow($cfg);
            break;
        case 'form':
            demo_form();
            break;
        case 'reverse':
            demo_mock_reverse($cfg);
            break;
        case 'token':
            demo_live_token($cfg);
            break;
        case 'verify':
            demo_live_verify($cfg);
            break;
        case 'callback':
            demo_callback_complete($cfg);
            break;
        case 'psr18':
            demo_psr18($cfg);
            break;
        default:
            fwrite(STDERR, "Unknown command: {$command}\n\n");
            print_help();
            exit(1);
    }
}

function print_help(): void
{
    echo <<<TXT
SEP gateway playground (framework-agnostic)

Commands:
  help        Show this help
  rules       Exercise pure validation helpers (offline)
  mock-flow   Full token → callback → verify flow with MockClient (offline)
  form        Print redirect options: POST form (GetMethod) + SendToken GET URL
  reverse     ReverseTransaction against MockClient (offline)
  token       Live Token request (needs SEP_TERMINAL_ID + Iran IP)
  verify      Live VerifyTransaction (needs SEP_TERMINAL_ID + SEP_REF_NUM)
  callback    Simulate completePayment() with sample callback + mock verify
  psr18       Show how to inject Guzzle / WP via PSR-18 + Psr18Client (offline)

Env:
  SEP_TERMINAL_ID   numeric terminal (not MID)
  SEP_AMOUNT        amount in IRR (default 12000)
  SEP_RES_NUM       merchant order id
  SEP_REDIRECT_URL  callback URL registered with SEP
  SEP_CELL          buyer mobile
  SEP_REF_NUM       RefNum for live verify

Examples:
  php playground_mock.php rules
  php playground_mock.php mock-flow
  SEP_TERMINAL_ID=2015 php playground_mock.php token

TXT;
}

function demo_rules(): void
{
    out('=== Rules (offline) ===');
    out('Amount IRT 1000 → IRR', Amount::toIrr(1000, 'IRT'));
    out('Phone 09121234567 → CellNumber', Phone::toCellNumber('09121234567'));
    out('Successful callback OK+RefNum', Rules::isSuccessfulCallback([
        'State' => 'OK',
        'Status' => '2',
        'RefNum' => 'abc',
    ]));
    out('Reject empty RefNum', ! Rules::isSuccessfulCallback([
        'State' => 'OK',
        'Status' => '2',
        'RefNum' => '',
    ]));
    out('ResNum matches order', Rules::resNumMatchesOrder('42', 42));
    out('Allowed classic OnlinePG URL', Rules::isAllowedIpgUrl('https://sep.shaparak.ir/OnlinePG/OnlinePG'));
    out('Reject Neo-PG URL', ! Rules::isAllowedIpgUrl('https://neo-pg.sep.ir/transaction/init'));
    out('Reject evil IPG URL', ! Rules::isAllowedIpgUrl('https://evil.example/phish'));
    out('Verified amount match', Rules::verifiedAmountMatches([
        'ResultCode' => 0,
        'TransactionDetail' => ['OrginalAmount' => 12000],
    ], 12000));
    out('Strip bank HTML', Rules::sanitizeBankMessage('<b>bad</b> terminal'));
}

/**
 * @param array{terminal_id: string, amount: int, res_num: string, redirect_url: string, cell: string, ref_num: string} $cfg
 */
function demo_mock_flow(array $cfg): void
{
    out('=== Mock full flow (offline) ===');

    $http = new MockClient();
    $http->enqueueJson(
        ['status' => 1, 'token' => 'tok_playground_demo'],
        200,
        ['X-IPG-Url' => 'https://neo-pg.sep.ir/transaction/init']
    );
    $http->enqueueJson([
        'Success' => true,
        'ResultCode' => 0,
        'ResultDescription' => 'OK',
        'TransactionDetail' => [
            'RRN' => '14226761817',
            'RefNum' => 'REF-PLAY-1',
            'MaskedPan' => '621986****8080',
            'TerminalNumber' => (int) $cfg['terminal_id'],
            'OrginalAmount' => $cfg['amount'],
            'AffectiveAmount' => $cfg['amount'],
            'StraceNo' => '100428',
        ],
    ]);

    $gateway = new Gateway(new Config($cfg['terminal_id']), $http);

    $token = $gateway->startPayment([
        'amount' => $cfg['amount'],
        'currency' => 'IRR',
        'res_num' => $cfg['res_num'],
        'redirect_url' => $cfg['redirect_url'],
        'cell_number' => $cfg['cell'],
    ]);

    out('Token', $token->token());
    out('Form URL (classic OnlinePG)', $token->formUrl());
    out('Token request captured', $http->lastRequest()['url'] ?? '');

    $used = [];
    $result = $gateway->completePayment(
        [
            'State' => 'OK',
            'Status' => '2',
            'ResNum' => $cfg['res_num'],
            'RefNum' => 'REF-PLAY-1',
            'TerminalId' => $cfg['terminal_id'],
            'Amount' => (string) $cfg['amount'],
            'RRN' => '14226761817',
            'TraceNo' => '100428',
        ],
        $cfg['res_num'],
        $cfg['amount'],
        static function (string $refNum) use (&$used): bool {
            if (isset($used[$refNum])) {
                return true;
            }
            $used[$refNum] = true;

            return false;
        }
    );

    out('Payment success', $result->success());
    out('Status', $result->status());
    out('RefNum', $result->refNum());
    out('RRN', $result->rrn());
    out('Message', $result->message());

    // Double-spend attempt
    $again = $gateway->completePayment(
        [
            'State' => 'OK',
            'Status' => '2',
            'ResNum' => $cfg['res_num'],
            'RefNum' => 'REF-PLAY-1',
            'TerminalId' => $cfg['terminal_id'],
            'Amount' => (string) $cfg['amount'],
        ],
        $cfg['res_num'],
        $cfg['amount'],
        static fn (string $refNum): bool => isset($used[$refNum])
    );
    out('Double-spend blocked', ! $again->success() && strpos($again->message(), 'double spend') !== false);
}

function demo_form(): void
{
    out('=== Redirect form HTML (POST callback) ===');
    echo RedirectForm::fromTokenResult(
        new TokenResult('tok_demo', Config::FORM_URL)
    ), "\n\n";

    out('=== Redirect form HTML (GetMethod → GET callback) ===');
    echo RedirectForm::fromTokenResult(
        new TokenResult('tok_demo', Config::FORM_URL, [], true)
    ), "\n\n";

    out('=== Classic SendToken GET URL ===');
    out('URL', RedirectForm::sendTokenUrl('tok_demo'));
    out('NOTE', 'Callback is always POST with SendToken; no Neo-PG host support.');
}

/**
 * @param array{terminal_id: string, amount: int, res_num: string, redirect_url: string, cell: string, ref_num: string} $cfg
 */
function demo_mock_reverse(array $cfg): void
{
    out('=== Mock ReverseTransaction (offline) ===');

    $refNum = $cfg['ref_num'] !== '' ? $cfg['ref_num'] : 'REF-PLAY-1';

    $http = new MockClient();
    $http->enqueueJson([
        'Success' => true,
        'ResultCode' => 0,
        'ResultDescription' => 'Reversed',
        'TransactionDetail' => [
            'RefNum' => $refNum,
            'TerminalNumber' => (int) $cfg['terminal_id'],
            'OrginalAmount' => $cfg['amount'],
        ],
    ]);

    $gateway = new Gateway(new Config($cfg['terminal_id']), $http);
    $reverse = $gateway->reversePayment($refNum);

    out('Endpoint', (string) ($http->lastRequest()['url'] ?? ''));
    out('ResultCode', (string) $reverse->resultCode());
    out('Reversed RefNum', $reverse->refNum());
    out('NOTE', 'Reverse is only accepted by SEP within ~50 minutes of the payment.');
}

/**
 * @param array{terminal_id: string, amount: int, res_num: string, redirect_url: string, cell: string, ref_num: string} $cfg
 */
function demo_live_token(array $cfg): void
{
    out('=== Live token request ===');
    out('NOTE', 'Requires SEP-registered server IP inside Iran.');
    try {
        $gateway = new Gateway(new Config($cfg['terminal_id']));
        $token = $gateway->startPayment([
            'amount' => $cfg['amount'],
            'currency' => 'IRR',
            'res_num' => $cfg['res_num'],
            'redirect_url' => $cfg['redirect_url'],
            'cell_number' => $cfg['cell'],
        ]);
        out('Token', $token->token());
        out('Form URL', $token->formUrl());
        echo RedirectForm::fromTokenResult($token), "\n";
    } catch (SepException $e) {
        fwrite(STDERR, '[SEP][' . $e->errorCode() . '] ' . $e->getMessage() . "\n");
        exit(1);
    }
}

/**
 * @param array{terminal_id: string, amount: int, res_num: string, redirect_url: string, cell: string, ref_num: string} $cfg
 */
function demo_live_verify(array $cfg): void
{
    out('=== Live verify ===');
    if ($cfg['ref_num'] === '') {
        fwrite(STDERR, "Set SEP_REF_NUM to verify a real RefNum.\n");
        exit(1);
    }
    try {
        $gateway = new Gateway(new Config($cfg['terminal_id']));
        $verify = $gateway->client()->verifyTransaction($cfg['ref_num']);
        out('ResultCode', $verify->resultCode());
        out('OrginalAmount', $verify->originalAmount());
        out('RRN', $verify->rrn());
        out('TraceNo', $verify->traceNo());
        out('MaskedPan', $verify->maskedPan());
        out('Raw', json_encode($verify->raw(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    } catch (SepException $e) {
        fwrite(STDERR, '[SEP][' . $e->errorCode() . '] ' . $e->getMessage() . "\n");
        exit(1);
    }
}

/**
 * @param array{terminal_id: string, amount: int, res_num: string, redirect_url: string, cell: string, ref_num: string} $cfg
 */
function demo_callback_complete(array $cfg): void
{
    out('=== completePayment with mock verify ===');
    $http = new MockClient();
    $http->enqueue(new Response(
        200,
        '{"ResultCode":0,"TransactionDetail":{"RefNum":"REF-CB-1","TerminalNumber":'
        . (int) $cfg['terminal_id']
        . ',"OrginalAmount":'
        . $cfg['amount']
        . ',"RRN":"1","StraceNo":"2"}}',
        [],
        [
            'ResultCode' => 0,
            'TransactionDetail' => [
                'RefNum' => 'REF-CB-1',
                'TerminalNumber' => (int) $cfg['terminal_id'],
                'OrginalAmount' => $cfg['amount'],
                'RRN' => '1',
                'StraceNo' => '2',
            ],
        ]
    ));

    $gateway = new Gateway(new Config($cfg['terminal_id']), $http);
    $result = $gateway->completePayment(
        [
            'State' => 'OK',
            'Status' => '2',
            'ResNum' => $cfg['res_num'],
            'RefNum' => 'REF-CB-1',
            'TerminalId' => $cfg['terminal_id'],
            'Amount' => (string) $cfg['amount'],
        ],
        $cfg['res_num'],
        $cfg['amount'],
        static fn (): bool => false
    );
    out('Success', $result->success());
    out('Message', $result->message());
    out('RefNum', $result->refNum());
}

/**
 * Offline demo: inject a PSR-18 client through Psr18Client.
 *
 * @param array{terminal_id: string, amount: int, res_num: string, redirect_url: string, cell: string, ref_num: string} $cfg
 */
function demo_psr18(array $cfg): void
{
    out('=== PSR-18 injection (offline) ===');

    if (! interface_exists(\Psr\Http\Client\ClientInterface::class)
        || ! class_exists(\Nyholm\Psr7\Factory\Psr17Factory::class)
    ) {
        fwrite(STDERR, "Run: composer install  (in this package directory)\n");
        exit(1);
    }

    $psr17 = new \Nyholm\Psr7\Factory\Psr17Factory();
    $psr18 = new class ($psr17) implements \Psr\Http\Client\ClientInterface {
        private \Nyholm\Psr7\Factory\Psr17Factory $factory;

        public function __construct(\Nyholm\Psr7\Factory\Psr17Factory $factory)
        {
            $this->factory = $factory;
        }

        public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
        {
            $body = [
                'status' => 1,
                'token' => 'tok_from_psr18',
            ];

            return $this->factory->createResponse(200)
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('X-IPG-Url', 'https://neo-pg.sep.ir/transaction/init')
                ->withBody($this->factory->createStream((string) json_encode($body)));
        }
    };

    // Outside WordPress:  new GuzzleHttp\Client(['timeout' => 45, 'verify' => true])
    // Inside WordPress:   any PSR-18 adapter over wp_remote_request()
    $http = new Psr18Client($psr18, $psr17, $psr17);
    $gateway = new Gateway(new Config($cfg['terminal_id']), $http);
    $token = $gateway->startPayment([
        'amount' => $cfg['amount'],
        'currency' => 'IRR',
        'res_num' => $cfg['res_num'],
        'redirect_url' => $cfg['redirect_url'],
        'cell_number' => $cfg['cell'],
    ]);

    out('Token', $token->token());
    out('Form URL', $token->formUrl());
    out('NOTE', 'Host injects Psr\\Http\\Client\\ClientInterface via Psr18Client; library never depends on Guzzle or WP.');
    echo "\n--- Outside WordPress (Guzzle) ---\n";
    echo <<<'PHP'
$psr17 = new Nyholm\Psr7\Factory\Psr17Factory();
// Prefer constructor defaults for timeout/TLS (PSR-18 has no per-request options).
$guzzle = new GuzzleHttp\Client(['timeout' => 45, 'verify' => true]);
$http = new WPDev\SepGateway\Http\Psr18Client($guzzle, $psr17, $psr17);
$gateway = new WPDev\SepGateway\Gateway(new WPDev\SepGateway\Config($terminalId), $http);

PHP;
    echo "\n--- Inside WordPress (PSR-18 over wp_remote_*) ---\n";
    echo <<<'PHP'
$psr17 = new Nyholm\Psr7\Factory\Psr17Factory();
// Build/inject a PSR-18 client that wraps wp_remote_request() with your timeout/sslverify.
$wp = new /* your */ WpPsr18Client(['timeout' => 45, 'sslverify' => true]);
// Optional 4th arg maps Config timeout/verifySsl into host-specific request options.
$http = new WPDev\SepGateway\Http\Psr18Client($wp, $psr17, $psr17);
$gateway = new WPDev\SepGateway\Gateway(new WPDev\SepGateway\Config($terminalId), $http);

PHP;
}

function out(string $label, $value = null): void
{
    if ($value === null) {
        echo $label, "\n";
        return;
    }
    if (is_bool($value)) {
        $value = $value ? 'true' : 'false';
    } elseif (is_array($value)) {
        $value = json_encode($value, JSON_UNESCAPED_UNICODE);
    }
    echo str_pad($label, 28), ': ', $value, "\n";
}
