<?php
declare(strict_types=1);

namespace SepGateway\Dto;

/**
 * Outcome of a full callback → verify completion flow.
 */
final class PaymentResult
{
    /**
     * @param array<string, mixed> $callback
     * @param array<string, mixed> $verifyRaw
     */
    public function __construct(
        private readonly bool $success,
        private readonly string $status,
        private readonly string $message,
        private readonly string $refNum = '',
        private readonly string $rrn = '',
        private readonly string $traceNo = '',
        private readonly array $callback = [],
        private readonly array $verifyRaw = [],
    ) {
    }

    public static function ok(
        string $refNum,
        string $rrn,
        string $traceNo,
        array $callback,
        array $verifyRaw
    ): self {
        return new self(true, 'paid', 'Payment verified.', $refNum, $rrn, $traceNo, $callback, $verifyRaw);
    }

    public static function fail(string $status, string $message, array $callback = [], array $verifyRaw = []): self
    {
        return new self(false, $status, $message, '', '', '', $callback, $verifyRaw);
    }

    public function success(): bool
    {
        return $this->success;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function message(): string
    {
        return $this->message;
    }

    public function refNum(): string
    {
        return $this->refNum;
    }

    public function rrn(): string
    {
        return $this->rrn;
    }

    public function traceNo(): string
    {
        return $this->traceNo;
    }

    /** @return array<string, mixed> */
    public function callback(): array
    {
        return $this->callback;
    }

    /** @return array<string, mixed> */
    public function verifyRaw(): array
    {
        return $this->verifyRaw;
    }
}
