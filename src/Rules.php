<?php
declare(strict_types=1);

namespace WPDev\SepGateway;

/**
 * Pure SEP OnlinePG validation helpers (no I/O, framework-agnostic).
 */
final class Rules
{
    /**
     * Callback is successful when Status is 2 (or State is OK) and RefNum is present.
     *
     * @param array<string, mixed> $params
     */
    public static function isSuccessfulCallback(array $params): bool
    {
        $ref = trim((string) ($params['RefNum'] ?? ''));
        if ($ref === '') {
            return false;
        }
        $status = (string) ($params['Status'] ?? '');
        $state = strtoupper(trim((string) ($params['State'] ?? '')));

        return $status === '2' || $state === 'OK';
    }

    /**
     * Merchant order number (ResNum) must equal the host order/reservation id.
     */
    public static function resNumMatchesOrder(string $resNum, $orderId): bool
    {
        $resNum = trim($resNum);
        $orderId = trim((string) $orderId);

        return $resNum !== '' && $orderId !== '' && hash_equals($orderId, $resNum);
    }

    /**
     * When the bank posts Amount, it must match the expected IRR total.
     *
     * @param array<string, mixed> $params
     */
    public static function callbackAmountMatches(array $params, int $expectedIrr): bool
    {
        if (! array_key_exists('Amount', $params) || $params['Amount'] === '' || $params['Amount'] === null) {
            return true;
        }

        return (int) $params['Amount'] === $expectedIrr;
    }

    /**
     * Read TerminalId from the callback only.
     *
     * MID is intentionally ignored: SEP may echo a Merchant ID there, which must
     * never be compared to Config::terminalId() (TerminalId ≠ MID).
     *
     * @param array<string, mixed> $params
     */
    public static function callbackTerminalId(array $params): string
    {
        return trim((string) ($params['TerminalId'] ?? ''));
    }

    /**
     * True when callback TerminalId is empty or equals the configured TerminalId.
     * Missing TerminalId is tolerated; MID alone never fails or authenticates.
     *
     * @param array<string, mixed> $params
     */
    public static function callbackTerminalMatches(array $params, string $terminalId): bool
    {
        $callbackTerminal = self::callbackTerminalId($params);
        if ($callbackTerminal === '') {
            return true;
        }

        return hash_equals($terminalId, $callbackTerminal);
    }

    /**
     * Only follow Neo-PG / OnlinePG hosts under SEP / Shaparak HTTPS domains.
     * Rejects userinfo (https://user:pass@host/...) which filter_var still accepts.
     */
    public static function isAllowedIpgUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme !== 'https' || $host === '') {
            return false;
        }

        return $host === 'sep.shaparak.ir'
            || self::endsWith($host, '.shaparak.ir')
            || $host === 'sep.ir'
            || self::endsWith($host, '.sep.ir');
    }

    /**
     * @param array<string, mixed> $verify
     */
    public static function verifiedAmountMatches(array $verify, int $expectedIrr): bool
    {
        $code = (int) ($verify['ResultCode'] ?? -999);
        if (! in_array($code, [0, 2], true)) {
            return false;
        }
        $detail = is_array($verify['TransactionDetail'] ?? null) ? $verify['TransactionDetail'] : [];
        if (! isset($detail['OrginalAmount'])) {
            return false;
        }

        return (int) $detail['OrginalAmount'] === $expectedIrr;
    }

    /**
     * When verify echoes RefNum / TerminalNumber, they must match the request context.
     *
     * @param array<string, mixed> $verify
     */
    public static function verifyDetailMatches(array $verify, string $refNum, int $terminalNumber): bool
    {
        $detail = is_array($verify['TransactionDetail'] ?? null) ? $verify['TransactionDetail'] : [];
        if ($detail === []) {
            return true;
        }
        if (isset($detail['RefNum']) && ! hash_equals($refNum, (string) $detail['RefNum'])) {
            return false;
        }
        if (isset($detail['TerminalNumber']) && (int) $detail['TerminalNumber'] !== $terminalNumber) {
            return false;
        }

        return true;
    }

    /**
     * Strip tags from bank-provided error text before surfacing to users/logs.
     */
    public static function sanitizeBankMessage(string $message): string
    {
        return self::stripAllTags($message);
    }

    /**
     * Normalize callback GET/POST scalars (framework-agnostic sanitizer).
     *
     * Line breaks are collapsed so bank values cannot forge log/note lines.
     *
     * @param array<string, mixed> $source
     * @return array<string, string>
     */
    public static function normalizeCallbackParams(array $source): array
    {
        $out = [];
        foreach ($source as $key => $value) {
            if (! is_scalar($value)) {
                continue;
            }
            $clean = self::stripAllTags((string) $value);
            $out[(string) $key] = trim((string) preg_replace('/\s+/u', ' ', $clean));
        }

        return $out;
    }

    /**
     * Drop script/style element bodies, then strip remaining markup.
     * (Behaviour aligned with WordPress wp_strip_all_tags, no WP dependency.)
     */
    private static function stripAllTags(string $text): string
    {
        $text = (string) preg_replace('@<(script|style)[^>]*?>.*?</\1>@si', '', $text);

        return trim(strip_tags($text));
    }

    private static function endsWith(string $haystack, string $needle): bool
    {
        if ($needle === '') {
            return true;
        }

        return (string) substr($haystack, -strlen($needle)) === $needle;
    }
}
