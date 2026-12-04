<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;

abstract class AbstractException extends \Exception
{
    private readonly string $logLevel;
    /** @var array<string, mixed> */
    protected readonly array $context;

    /**
     * @param string $message
     * @param LoggerInterface|null $logger
     * @param string $logLevel
     * @param array<string, mixed> $context
     * @param int $code
     * @param \Throwable|null $previous
     */
    public function __construct(
        string           $message,
        ?LoggerInterface $logger = null,
        string      $logLevel = 'error',
        array       $context = [],
        int         $code = 0,
        ?\Throwable $previous = null,
    ) {
        $this->context = $context;
        // The requested level is checked against the message-level vocabulary only when a
        // logger is supplied. An unknown level becomes 'error'.
        if ($logger !== null) {
            $this->logLevel = (LogLevel::tryFrom(strtolower($logLevel)) ?? LogLevel::Error)->value;
        } else {
            $this->logLevel = 'error';
        }

        parent::__construct($message, $code, $previous);
    }

    public function getLogLevel(): string
    {
        return $this->logLevel;
    }

    /** @return array<string, mixed> */
    public function getContext(): array
    {
        return $this->context;
    }
}
