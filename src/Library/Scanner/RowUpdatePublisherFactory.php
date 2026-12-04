<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;

/**
 * The stateless factory for MercureRowUpdatePublisher.
 *
 * NoNewOfInjectableClassRule allows a factory to call `new`, which is why the construction
 * lives here rather than at file scope in bin/library-scan.php.
 */
final class RowUpdatePublisherFactory
{
    public function __construct(
        private readonly \App\Core\Utils\MonotonicClock $monotonicClock,
        private readonly MercurePublisher     $mercurePublisher,
        private readonly LoggerInterface      $logger,
        private readonly ResultHandler        $resultHandler,
    ) {}

    /** Builds a Mercure-backed row-update publisher bound to a scan job id. */
    public function create(string $scanJobId): MercureRowUpdatePublisher
    {
        $this->logger->debug('create: scanJobId=' . $scanJobId, LogCategory::forClass(self::class));
        return new MercureRowUpdatePublisher(
            $this->monotonicClock,
            $this->mercurePublisher,
            $this->logger,
            $this->resultHandler,
            $scanJobId,
        );
    }
}
