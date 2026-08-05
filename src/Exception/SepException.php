<?php
declare(strict_types=1);

namespace WPDev\SepGateway\Exception;

use RuntimeException;

final class SepException extends RuntimeException
{
    /** @var string */
    private $errorCode;

    public function __construct(
        string $message,
        string $errorCode = 'sep_error',
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
        $this->errorCode = $errorCode;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
