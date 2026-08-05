<?php
declare(strict_types=1);

namespace WPDev\SepGateway;

use WPDev\SepGateway\Dto\PaymentResult;
use WPDev\SepGateway\Dto\TokenResult;
use WPDev\SepGateway\Dto\VerifyResult;
use WPDev\SepGateway\Exception\SepException;
use WPDev\SepGateway\Http\ClientInterface;

/**
 * High-level SEP payment flow (framework-agnostic).
 *
 * Host app responsibilities (inject via callables / storage):
 * - Persist token / form URL against the order
 * - Enforce RefNum uniqueness (anti double-spend)
 * - Mark the order paid after PaymentResult::success()
 *
 * HTTP transport (2nd constructor arg):
 * - omit → CurlClient
 * - MockClient → tests / offline
 * - Psr18Client(Guzzle|WpAdapter, factories) → inject any PSR-18 stack
 */
final class Gateway
{
    private Client $client;
    private Config $config;

    public function __construct(
        Config $config,
        ?ClientInterface $http = null
    ) {
        $this->config = $config;
        $this->client = new Client($config, $http);
    }

    public function client(): Client
    {
        return $this->client;
    }

    /**
     * Start payment: convert amount → request token.
     *
     * @param array{
     *   amount: float|int|string,
     *   currency?: string,
     *   currency_mode?: string,
     *   res_num: string,
     *   redirect_url: string,
     *   cell_number?: string,
     *   token_expiry_in_min?: int,
     *   wage?: int,
     *   affective_amount?: int,
     *   hashed_card_number?: string,
     *   res_num1?: string,
     *   res_num2?: string,
     *   res_num3?: string,
     *   res_num4?: string,
     *   get_method?: bool
     * } $input
     */
    public function startPayment(array $input): TokenResult
    {
        $amountIrr = Amount::toIrr(
            $input['amount'] ?? 0,
            (string) ($input['currency'] ?? 'IRR'),
            (string) ($input['currency_mode'] ?? Amount::MODE_AUTO)
        );

        $request = [
            'amount' => $amountIrr,
            'res_num' => (string) ($input['res_num'] ?? ''),
            'redirect_url' => (string) ($input['redirect_url'] ?? ''),
            'cell_number' => (string) ($input['cell_number'] ?? ''),
        ];
        foreach ([
            'token_expiry_in_min',
            'wage',
            'affective_amount',
            'hashed_card_number',
            'res_num1',
            'res_num2',
            'res_num3',
            'res_num4',
            'get_method',
        ] as $optional) {
            if (array_key_exists($optional, $input)) {
                $request[$optional] = $input[$optional];
            }
        }

        return $this->client->requestToken($request);
    }

    /**
     * Complete payment from SEP callback params.
     *
     * @param array<string, mixed> $callbackRaw GET or POST from SEP
     * @param callable(string $refNum): bool $refNumAlreadyUsed return true if RefNum was used by another order
     */
    public function completePayment(
        array $callbackRaw,
        $expectedOrderId,
        int $expectedAmountIrr,
        callable $refNumAlreadyUsed
    ): PaymentResult {
        $params = Rules::normalizeCallbackParams($callbackRaw);

        if (! Rules::isSuccessfulCallback($params)) {
            $state = (string) ($params['State'] ?? 'unknown');
            $status = $state === 'CanceledByUser' ? 'cancelled' : 'failed';

            return PaymentResult::fail($status, 'SEP callback rejected: ' . $state, $params);
        }

        $refNum = (string) ($params['RefNum'] ?? '');
        $resNum = (string) ($params['ResNum'] ?? '');
        if (! Rules::resNumMatchesOrder($resNum, $expectedOrderId)) {
            return PaymentResult::fail('failed', 'SEP callback ResNum mismatch.', $params);
        }
        if (! Rules::callbackAmountMatches($params, $expectedAmountIrr)) {
            return PaymentResult::fail('failed', 'SEP callback Amount mismatch.', $params);
        }

        if (! Rules::callbackTerminalMatches($params, $this->config->terminalId())) {
            return PaymentResult::fail('failed', 'SEP callback TerminalId mismatch.', $params);
        }

        if ($refNumAlreadyUsed($refNum)) {
            return PaymentResult::fail('failed', 'SEP RefNum already used (double spend blocked).', $params);
        }

        try {
            $verify = $this->client->verifyTransaction($refNum);
        } catch (SepException $e) {
            return PaymentResult::fail(
                'failed',
                'SEP verify failed: ' . Rules::sanitizeBankMessage($e->getMessage()),
                $params
            );
        }

        $raw = $verify->raw();
        if (! Rules::verifiedAmountMatches($raw, $expectedAmountIrr)) {
            return PaymentResult::fail('failed', 'SEP verify amount mismatch.', $params, $raw);
        }
        if (! Rules::verifyDetailMatches($raw, $refNum, $this->config->terminalNumber())) {
            return PaymentResult::fail('failed', 'SEP verify RefNum/TerminalNumber mismatch.', $params, $raw);
        }

        $rrn = $verify->rrn() !== '' ? $verify->rrn() : (string) ($params['RRN'] ?? '');
        $trace = $verify->traceNo() !== '' ? $verify->traceNo() : (string) ($params['TraceNo'] ?? '');

        return PaymentResult::ok($refNum, $rrn, $trace, $params, $raw);
    }

    /**
     * Reverse a verified transaction (optional; within ~50 minutes per SEP docs).
     */
    public function reversePayment(string $refNum): VerifyResult
    {
        return $this->client->reverseTransaction($refNum);
    }
}
