<?php

declare(strict_types=1);

namespace App\Realtime\RowMutation;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureTransport;

/**
 * Central publisher for row-level DOM mutations.
 *
 * Every caller that tells the browser to replace, insert or remove a media-table row
 * delegates to this service. It builds the Mercure payload, publishes to the supplied topic
 * and logs the result, so no caller calls ->log() itself.
 */
final class RowMutationPublisher
{
    public function __construct(
        private readonly MercureTransport $transport,
        private readonly ResultHandler    $resultHandler,
    ) {}

    /**
     * Publish a row mutation event to a single Mercure topic.
     *
     * @return Result<null>
     */
    public function publish(RowMutationEvent $event, string $topic): Result
    {
        return $this->transport->publish([$topic], $event->toArray())
            ->log($this->resultHandler, __METHOD__);
    }
}
