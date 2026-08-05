<?php
declare(strict_types=1);

namespace SepGateway\Dto;

final class TokenResult
{
    /**
     * @param array<string, mixed> $raw
     * @param bool $getMethod GetMethod chosen at token time; the redirect form must repeat it
     */
    public function __construct(
        private readonly string $token,
        private readonly string $formUrl,
        private readonly array $raw = [],
        private readonly bool $getMethod = false,
    ) {
    }

    public function token(): string
    {
        return $this->token;
    }

    public function formUrl(): string
    {
        return $this->formUrl;
    }

    /**
     * True when the callback was requested as GET (RedirectUrl limited to 1538 chars).
     */
    public function getMethod(): bool
    {
        return $this->getMethod;
    }

    /** @return array<string, mixed> */
    public function raw(): array
    {
        return $this->raw;
    }
}
