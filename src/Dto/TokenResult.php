<?php
declare(strict_types=1);

namespace WPDev\SepGateway\Dto;

final class TokenResult
{
    private string $token;
    private string $formUrl;
    private array $raw;
    private bool $getMethod;

    /**
     * @param array<string, mixed> $raw
     * @param bool $getMethod GetMethod chosen at token time; the redirect form must repeat it
     */
    public function __construct(
        string $token,
        string $formUrl,
        array $raw = [],
        bool $getMethod = false
    ) {
        $this->token = $token;
        $this->formUrl = $formUrl;
        $this->raw = $raw;
        $this->getMethod = $getMethod;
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
