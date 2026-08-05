<?php
declare(strict_types=1);

namespace SepGateway\Exception;

use RuntimeException;

final class SepException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $errorCode = 'sep_error',
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
