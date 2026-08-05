<?php
declare(strict_types=1);

namespace WPDev\SepGateway\Dto;

final class VerifyResult
{
    private int $resultCode;
    private array $detail;
    private array $raw;

    /**
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $detail
     */
    public function __construct(
        int $resultCode,
        array $detail,
        array $raw
    ) {
        $this->resultCode = $resultCode;
        $this->detail = $detail;
        $this->raw = $raw;
    }

    public function resultCode(): int
    {
        return $this->resultCode;
    }

    /** @return array<string, mixed> */
    public function detail(): array
    {
        return $this->detail;
    }

    /** @return array<string, mixed> */
    public function raw(): array
    {
        return $this->raw;
    }

    public function refNum(): string
    {
        return (string) ($this->detail['RefNum'] ?? '');
    }

    public function rrn(): string
    {
        return (string) ($this->detail['RRN'] ?? '');
    }

    public function traceNo(): string
    {
        return (string) ($this->detail['StraceNo'] ?? '');
    }

    /**
     * Amount sent to the gateway (API spelling is OrginalAmount — no "i" after g).
     */
    public function originalAmount(): int
    {
        return (int) ($this->detail['OrginalAmount'] ?? 0);
    }

    /** Actual amount deducted (discount / AffectiveAmount flows). */
    public function affectiveAmount(): int
    {
        return (int) ($this->detail['AffectiveAmount'] ?? 0);
    }

    public function maskedPan(): string
    {
        return (string) ($this->detail['MaskedPan'] ?? '');
    }

    public function hashedPan(): string
    {
        return (string) ($this->detail['HashedPan'] ?? '');
    }

    /** Trace date/time (API key StraceDate — leading S). */
    public function traceDate(): string
    {
        return (string) ($this->detail['StraceDate'] ?? '');
    }

    public function terminalNumber(): int
    {
        return (int) ($this->detail['TerminalNumber'] ?? 0);
    }

    public function success(): bool
    {
        return (bool) ($this->raw['Success'] ?? false);
    }

    public function resultDescription(): string
    {
        return (string) ($this->raw['ResultDescription'] ?? '');
    }
}
