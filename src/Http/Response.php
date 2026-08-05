<?php
declare(strict_types=1);

namespace SepGateway\Http;

final class Response
{
    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $json
     */
    public function __construct(
        private readonly int $statusCode,
        private readonly string $body,
        private readonly array $headers = [],
        private readonly ?array $json = null,
    ) {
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
