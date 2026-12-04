<?php

declare(strict_types=1);

namespace App\Some\Service;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

final class BracketPrefixOffenders
{
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function run(): Result
    {
        $this->logger->info('[Foo] started');
        $this->logger->warning('[Foo] ' . 'failed');
        $this->logger->log(\App\Core\Models\LogLevel::Error, '[Foo] exploded');
        $this->logger->info('plain message');
        $this->logger->info('started', 'Foo');
        $this->logger->info(message: '[Foo] named');
        $this->logger->log(\App\Core\Models\LogLevel::Error, messages: '[Foo] named log');

        return Result::runtimeFailure('[Foo] boom');
    }

    public function ok(): Result
    {
        return Result::runtimeFailure('boom')->withCategory('Foo');
    }
}
