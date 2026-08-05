<?php
declare(strict_types=1);

namespace SepGateway;

use SepGateway\Exception\SepException;

/**
 * Immutable SEP terminal configuration.
 *
 * TerminalId must be the numeric SEP terminal number — never Merchant ID (MID).
 */
final class Config
{
    public const TOKEN_URL = 'https://sep.shaparak.ir/onlinepg/onlinepg';
    public const VERIFY_URL = 'https://sep.shaparak.ir/verifyTxnRandomSessionkey/ipg/VerifyTransaction';
    public const REVERSE_URL = 'https://sep.shaparak.ir/verifyTxnRandomSessionkey/ipg/ReverseTransaction';
    public const FORM_URL = 'https://sep.shaparak.ir/OnlinePG/OnlinePG';
    /** GET redirect; Callback is always POST (GetMethod not available). */
    public const SEND_TOKEN_URL = 'https://sep.shaparak.ir/OnlinePG/SendToken';

    /** Minimum Amount accepted by SEP (IRR). */
    public const MIN_AMOUNT_IRR = 2000;

    /** TokenExpiryInMin allowed range (minutes). Default on SEP is 20. */
    public const TOKEN_EXPIRY_MIN = 20;
    public const TOKEN_EXPIRY_MAX = 3600;

    /** RedirectUrl max length (characters). With GetMethod=true: 1538. */
    public const REDIRECT_URL_MAX_LENGTH = 2083;
    public const REDIRECT_URL_MAX_LENGTH_GET_METHOD = 1538;

    /** ResNum1…ResNum4 max length for reporting fields. */
    public const RES_NUM_EXTRA_MAX_LENGTH = 50;

    private readonly string $terminalId;
    private readonly int $httpTimeoutSeconds;
    private readonly bool $verifySsl;

    public function __construct(
        string $terminalId,
        int $httpTimeoutSeconds = 45,
        bool $verifySsl = true,
    ) {
        $terminalId = trim($terminalId);
        if ($terminalId === '' || ! preg_match('/^\d+$/', $terminalId)) {
            throw new SepException(
                'SEP terminal must be a non-empty numeric TerminalId (not MID).',
                'sep_invalid_terminal'
            );
        }
        $this->terminalId = $terminalId;
        $this->httpTimeoutSeconds = max(1, $httpTimeoutSeconds);
        $this->verifySsl = $verifySsl;
    }

    public function terminalId(): string
    {
        return $this->terminalId;
    }

    public function terminalNumber(): int
    {
        return (int) $this->terminalId;
    }

    public function httpTimeoutSeconds(): int
    {
        return $this->httpTimeoutSeconds;
    }

    public function verifySsl(): bool
    {
        return $this->verifySsl;
    }
}
