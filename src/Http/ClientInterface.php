<?php
declare(strict_types=1);

namespace SepGateway\Http;

/**
 * Library HTTP transport used by SepGateway\Client (not PSR-18 itself).
 *
 * Built-ins:
 * - CurlClient — default zero-config transport (ext-curl)
 * - MockClient — tests / offline
 * - Psr18Client — wrap any PSR-18 client + PSR-17 factories for DI
 *   (Guzzle, Symfony HttpClient bridge, WP wp_remote adapter, etc.)
 */
interface ClientInterface
{
    /**
     * POST JSON to $url and return a decoded library Response.
     *
     * Implementations must surface transport failures as SepException with
     * error codes sep_http_timeout or sep_http_failed so verify/reverse can retry,
     * and must not let foreign exception types escape. Deterministic failures
     * (malformed request, encoding) use non-retryable codes instead.
     *
     * @param array<string, string> $headers Extra headers (Content-Type / Accept are set by clients)
     * @param array<string, mixed>|string $body Array is JSON-encoded; string is sent as-is
     */
    public function postJson(
        string $url,
        array|string $body,
        array $headers = [],
        int $timeoutSeconds = 45,
        bool $verifySsl = true
    ): Response;
}
