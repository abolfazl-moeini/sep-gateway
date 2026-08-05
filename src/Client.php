<?php
declare(strict_types=1);

namespace WPDev\SepGateway;

use WPDev\SepGateway\Dto\TokenResult;
use WPDev\SepGateway\Dto\VerifyResult;
use WPDev\SepGateway\Exception\SepException;
use WPDev\SepGateway\Http\ClientInterface;
use WPDev\SepGateway\Http\CurlClient;
use WPDev\SepGateway\Http\Response;

/**
 * Low-level SEP OnlinePG API (token, verify, reverse).
 */
final class Client
{
    /**
     * Transport failures worth retrying: the bank may have processed the
     * request even when the response never arrived (docs §10.3).
     */
    private const RETRYABLE_ERRORS = ['sep_http_timeout', 'sep_http_failed'];

    private ClientInterface $http;
    private Config $config;

    public function __construct(
        Config $config,
        ?ClientInterface $http = null
    ) {
        $this->config = $config;
        $this->http = $http ?? new CurlClient();
    }

    /**
     * Request a payment token.
     *
     * @param array{
     *   amount: int,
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
     * } $request
     */
    public function requestToken(array $request): TokenResult
    {
        $amount = (int) ($request['amount'] ?? 0);
        $resNum = trim((string) ($request['res_num'] ?? ''));
        $redirectUrl = trim((string) ($request['redirect_url'] ?? ''));
        $getMethod = (bool) ($request['get_method'] ?? false);

        if (! Amount::meetsMinimum($amount)) {
            throw new SepException(
                sprintf('Payment amount must be at least %d IRR for SEP.', Config::MIN_AMOUNT_IRR),
                'sep_amount_too_low'
            );
        }
        if ($resNum === '') {
            throw new SepException('ResNum is required.', 'sep_missing_res_num');
        }
        if ($redirectUrl === '' || filter_var($redirectUrl, FILTER_VALIDATE_URL) === false) {
            throw new SepException('RedirectUrl must be a valid URL.', 'sep_invalid_redirect');
        }
        $maxRedirectLen = $getMethod
            ? Config::REDIRECT_URL_MAX_LENGTH_GET_METHOD
            : Config::REDIRECT_URL_MAX_LENGTH;
        if (strlen($redirectUrl) > $maxRedirectLen) {
            throw new SepException(
                sprintf('RedirectUrl must be at most %d characters.', $maxRedirectLen),
                'sep_redirect_too_long'
            );
        }

        $payload = [
            'action' => 'token',
            'TerminalId' => $this->config->terminalId(),
            'Amount' => $amount,
            'ResNum' => $resNum,
            'RedirectUrl' => $redirectUrl,
        ];
        $cell = Phone::toCellNumber($request['cell_number'] ?? null);
        if ($cell !== '') {
            $payload['CellNumber'] = $cell;
        }
        if (isset($request['token_expiry_in_min'])) {
            $expiry = (int) $request['token_expiry_in_min'];
            if ($expiry < Config::TOKEN_EXPIRY_MIN || $expiry > Config::TOKEN_EXPIRY_MAX) {
                throw new SepException(
                    sprintf(
                        'TokenExpiryInMin must be between %d and %d.',
                        Config::TOKEN_EXPIRY_MIN,
                        Config::TOKEN_EXPIRY_MAX
                    ),
                    'sep_invalid_token_expiry'
                );
            }
            $payload['TokenExpiryInMin'] = $expiry;
        }
        if (isset($request['wage'])) {
            $wage = (int) $request['wage'];
            if ($wage < 0) {
                throw new SepException('Wage must be a non-negative integer.', 'sep_invalid_wage');
            }
            $payload['Wage'] = $wage;
        }
        if (isset($request['affective_amount'])) {
            $affective = (int) $request['affective_amount'];
            if ($affective < 0) {
                throw new SepException('AffectiveAmount must be a non-negative integer.', 'sep_invalid_affective');
            }
            $payload['AffectiveAmount'] = $affective;
        }
        $hashed = trim((string) ($request['hashed_card_number'] ?? ''));
        if ($hashed !== '') {
            // Docs: MD5 of card number(s); up to 10 cards separated by | ; or ,
            $payload['HashedCardNumber'] = $hashed;
        }
        foreach (['res_num1' => 'ResNum1', 'res_num2' => 'ResNum2', 'res_num3' => 'ResNum3', 'res_num4' => 'ResNum4'] as $key => $apiKey) {
            if (! isset($request[$key])) {
                continue;
            }
            $extra = trim((string) $request[$key]);
            if ($extra === '') {
                continue;
            }
            $extraLen = function_exists('mb_strlen') ? mb_strlen($extra) : strlen($extra);
            if ($extraLen > Config::RES_NUM_EXTRA_MAX_LENGTH) {
                throw new SepException(
                    sprintf('%s must be at most %d characters.', $apiKey, Config::RES_NUM_EXTRA_MAX_LENGTH),
                    'sep_invalid_res_num_extra'
                );
            }
            $payload[$apiKey] = $extra;
        }

        $response = $this->post(Config::TOKEN_URL, $payload, false);
        $body = $response->json() ?? [];
        $status = (int) ($body['status'] ?? 0);
        $token = (string) ($body['token'] ?? '');
        if ($status !== 1 || $token === '') {
            $desc = Rules::sanitizeBankMessage((string) ($body['errorDesc'] ?? ''));
            throw new SepException(
                $desc !== '' ? $desc : 'Could not initialize SEP payment.',
                'sep_token_rejected'
            );
        }

        $formUrl = Config::FORM_URL;
        $neo = $response->header('x-ipg-url');
        if ($neo !== '' && Rules::isAllowedIpgUrl($neo)) {
            $formUrl = $neo;
        }

        return new TokenResult($token, $formUrl, $body, $getMethod);
    }

    /**
     * Verify a successful callback RefNum (retry once on transport failure).
     *
     * Body uses TerminalNumber (not TerminalId). ResultCode 0 = success, 2 = already verified.
     */
    public function verifyTransaction(string $refNum): VerifyResult
    {
        return $this->postRefNumTransaction(
            Config::VERIFY_URL,
            $refNum,
            'sep_verify_failed',
            'Unable to verify payment.'
        );
    }

    /**
     * Reverse a previously verified transaction (optional; within ~50 minutes).
     *
     * Body is identical to Verify: RefNum + TerminalNumber.
     */
    public function reverseTransaction(string $refNum): VerifyResult
    {
        return $this->postRefNumTransaction(
            Config::REVERSE_URL,
            $refNum,
            'sep_reverse_failed',
            'Unable to reverse payment.'
        );
    }

    /**
     * Shared Verify / Reverse request (same body + ResultCode contract).
     */
    private function postRefNumTransaction(
        string $url,
        string $refNum,
        string $failureCode,
        string $defaultMessage
    ): VerifyResult {
        $refNum = trim($refNum);
        if ($refNum === '') {
            throw new SepException('RefNum is required for verify/reverse.', 'sep_missing_ref_num');
        }

        $payload = [
            'RefNum' => $refNum,
            'TerminalNumber' => $this->config->terminalNumber(),
        ];
        $response = $this->post($url, $payload, true);
        $body = $response->json() ?? [];
        $code = (int) ($body['ResultCode'] ?? -999);
        // 0 = success, 2 = already verified/reversed (idempotent retry)
        if (! in_array($code, [0, 2], true)) {
            $message = Rules::sanitizeBankMessage((string) ($body['ResultDescription'] ?? ''));
            throw new SepException(
                $message !== '' ? $message : $defaultMessage,
                $failureCode
            );
        }

        $detail = is_array($body['TransactionDetail'] ?? null) ? $body['TransactionDetail'] : [];

        return new VerifyResult($code, $detail, $body);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function post(string $url, array $payload, bool $retryTransport): Response
    {
        $attempts = $retryTransport ? 2 : 1;
        $last = null;
        for ($i = 0; $i < $attempts; $i++) {
            try {
                $response = $this->http->postJson(
                    $url,
                    $payload,
                    [],
                    $this->config->httpTimeoutSeconds(),
                    $this->config->verifySsl()
                );
            } catch (SepException $e) {
                $last = $e;
                if (! $retryTransport || ! in_array($e->errorCode(), self::RETRYABLE_ERRORS, true)) {
                    throw $e;
                }
                continue;
            }

            if (! $response->isSuccessStatus()) {
                throw new SepException(
                    sprintf('SEP gateway HTTP error %d.', $response->statusCode()),
                    'sep_http'
                );
            }
            if ($response->json() === null) {
                throw new SepException('Invalid gateway response.', 'sep_bad_json');
            }

            return $response;
        }

        throw $last ?? new SepException('Invalid gateway response.', 'sep_http');
    }
}
