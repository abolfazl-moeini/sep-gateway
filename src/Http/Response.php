<?php
declare(strict_types=1);

namespace WPDev\SepGateway\Http;

final class Response
{
    private int $statusCode;
    private string $body;
    private array $headers;
    private ?array $json;

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $json
     */
    public function __construct(
        int $statusCode,
        string $body,
        array $headers = [],
        ?array $json = null
    ) {
        $this->statusCode = $statusCode;
        $this->body = $body;
        $this->headers = $headers;
        $this->json = $json;
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function body(): string
    {
        return $this->body;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function header(string $name): string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return trim((string) $value);
            }
        }

        return '';
    }

    /** @return array<string, mixed>|null */
    public function json(): ?array
    {
        return $this->json;
    }

    public function isSuccessStatus(): bool
    {
        return $this->statusCode >= 200 && $this->statusCode < 300;
    }
}
