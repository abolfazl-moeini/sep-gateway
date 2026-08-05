<?php
declare(strict_types=1);

namespace WPDev\SepGateway\Http;

use WPDev\SepGateway\Exception\SepException;

/**
 * Deterministic HTTP client for playground / unit tests (no network).
 *
 * Queue responses FIFO. Optionally capture the last request for assertions.
 */
final class MockClient implements ClientInterface
{
    /** @var list<Response|SepException> */
    private array $queue = [];

    /** @var array{url: string, body: mixed, headers: array<string, string>, timeout: int, verify_ssl: bool}|null */
    private ?array $lastRequest = null;

    /**
     * @param Response|SepException $response
     */
    public function enqueue($response): void
    {
        if (! $response instanceof Response && ! $response instanceof SepException) {
            throw new SepException(
                'MockClient accepts only Response or SepException.',
                'sep_mock_invalid_response'
            );
        }
        $this->queue[] = $response;
    }

    /**
     * @param array<string, mixed> $json
     * @param array<string, string> $headers
     */
    public function enqueueJson(array $json, int $status = 200, array $headers = []): void
    {
        $this->enqueue(new Response(
            $status,
            (string) json_encode($json, JSON_UNESCAPED_UNICODE),
            $headers,
            $json
        ));
    }

    /** @return array{url: string, body: mixed, headers: array<string, string>, timeout: int, verify_ssl: bool}|null */
    public function lastRequest(): ?array
    {
        return $this->lastRequest;
    }

    public function postJson(
        string $url,
        $body,
        array $headers = [],
        int $timeoutSeconds = 45,
        bool $verifySsl = true
    ): Response {
        $this->lastRequest = [
            'url' => $url,
            'body' => $body,
            'headers' => $headers,
            'timeout' => $timeoutSeconds,
            'verify_ssl' => $verifySsl,
        ];
        if ($this->queue === []) {
            throw new SepException('MockClient queue is empty.', 'sep_mock_empty');
        }
        $next = array_shift($this->queue);
        if ($next instanceof SepException) {
            throw $next;
        }

        return $next;
    }
}
