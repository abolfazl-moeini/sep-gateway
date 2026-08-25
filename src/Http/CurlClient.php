<?php
declare(strict_types=1);

namespace WPDev\SepGateway\Http;

use JsonException;
use WPDev\SepGateway\Exception\SepException;

/**
 * cURL-based JSON POST client (default transport; no PSR-18 / Guzzle / WP dependency).
 *
 * Prefer {@see Psr18Client} when the host already has a PSR-18 stack to inject.
 */
final class CurlClient implements ClientInterface
{
    public function postJson(
        string $url,
        $body,
        array $headers = [],
        int $timeoutSeconds = 45,
        bool $verifySsl = true
    ): Response {
        if (! function_exists('curl_init')) {
            throw new SepException('ext-curl is required for WPDev\\SepGateway\\Http\\CurlClient.', 'sep_curl_missing');
        }

        try {
            $payload = is_string($body)
                ? $body
                : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new SepException(
                'Unable to encode SEP request body as JSON.',
                'sep_json_encode',
                0,
                $e
            );
        }

        // Do not send Accept: application/json — SEP may treat it as Neo-PG and
        // return X-IPG-Url pointing at neo-pg.sep.ir (classic OnlinePG does not).
        $headerLines = ['Content-Type: application/json'];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new SepException('Unable to initialize cURL.', 'sep_curl_init');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
        ]);

        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            $errno = curl_errno($ch);
            curl_close($ch);
            throw new SepException(
                'SEP HTTP request failed: ' . ($err !== '' ? $err : 'unknown cURL error'),
                $errno === CURLE_OPERATION_TIMEDOUT ? 'sep_http_timeout' : 'sep_http_failed'
            );
        }

        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        $rawHeaders = (string) substr($raw, 0, $headerSize);
        $rawBody = (string) substr($raw, $headerSize);
        $parsedHeaders = $this->parseHeaders((string) $rawHeaders);
        $json = json_decode((string) $rawBody, true);

        return new Response(
            $status,
            (string) $rawBody,
            $parsedHeaders,
            is_array($json) ? $json : null
        );
    }

    /** @return array<string, string> */
    private function parseHeaders(string $raw): array
    {
        $headers = [];
        foreach (preg_split("/\r\n|\n|\r/", $raw) ?: [] as $line) {
            if ($line === '' || strpos($line, ':') === false) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $headers[trim($name)] = trim($value);
        }

        return $headers;
    }
}
