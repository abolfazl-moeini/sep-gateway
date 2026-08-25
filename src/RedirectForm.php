<?php
declare(strict_types=1);

namespace WPDev\SepGateway;

use WPDev\SepGateway\Dto\TokenResult;
use WPDev\SepGateway\Exception\SepException;

/**
 * Buyer redirect helpers for classic SEP OnlinePG.
 *
 * Preferred: auto-submit POST form with Token (+ GetMethod only when true).
 * Alternative: GET SendToken URL (callback always POST; GetMethod unavailable).
 */
final class RedirectForm
{
    /**
     * @param bool|null $getMethod Defaults to the value used in the token request
     */
    public static function fromTokenResult(
        TokenResult $token,
        string $message = 'Redirecting to SEP (Saman Bank)...',
        ?bool $getMethod = null
    ): string {
        return self::render(
            $token->token(),
            $token->formUrl(),
            $message,
            $getMethod ?? $token->getMethod()
        );
    }

    /**
     * @param bool $getMethod When true, SEP posts callback as GET/query string
     */
    public static function render(
        string $token,
        string $actionUrl = Config::FORM_URL,
        string $message = 'Redirecting to SEP (Saman Bank)...',
        bool $getMethod = false
    ): string {
        $token = trim($token);
        if ($token === '') {
            throw new SepException('Payment token is missing.', 'sep_missing_token');
        }
        if ($actionUrl === '' || ! Rules::isAllowedIpgUrl($actionUrl)) {
            $actionUrl = Config::FORM_URL;
        }

        $action = htmlspecialchars($actionUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $tokenAttr = htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $msg = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $getMethodField = $getMethod
            ? "\n    <input type=\"hidden\" name=\"GetMethod\" value=\"true\">"
            : '';

        return <<<HTML
<p>{$msg}</p>
<form id="sep_payment_form" method="post" action="{$action}">
    <input type="hidden" name="Token" value="{$tokenAttr}">{$getMethodField}
    <noscript><button type="submit">Pay</button></noscript>
</form>
<script>document.getElementById("sep_payment_form").submit();</script>
HTML;
    }

    /**
     * Classic GET redirect URL (SendToken). Callback is always POST.
     *
     * Prefer POST form when GetMethod is needed.
     */
    public static function sendTokenUrl(string $token): string
    {
        $token = trim($token);
        if ($token === '') {
            throw new SepException('Payment token is missing.', 'sep_missing_token');
        }

        return Config::SEND_TOKEN_URL . '?token=' . rawurlencode($token);
    }
}
