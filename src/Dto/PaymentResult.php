<?php
declare(strict_types=1);

namespace WPDev\SepGateway\Dto;

/**
 * Outcome of a full callback → verify completion flow.
 */
final class PaymentResult
{
    private bool $success;
    private string $status;
    private string $message;
    private string $refNum;
    private string $rrn;
    private string $traceNo;
    private array $callback;
    private array $verifyRaw;

    /**
     * @param array<string, mixed> $callback
     * @param array<string, mixed> $verifyRaw
     */
    public function __construct(
        bool $success,
        string $status,
        string $message,
        string $refNum = '',
        string $rrn = '',
        string $traceNo = '',
        array $callback = [],
        array $verifyRaw = []
    ) {
        $this->success = $success;
        $this->status = $status;
        $this->message = $message;
        $this->refNum = $refNum;
        $this->rrn = $rrn;
        $this->traceNo = $traceNo;
        $this->callback = $callback;
        $this->verifyRaw = $verifyRaw;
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
