<?php

declare(strict_types=1);

namespace Tests\Support\Realtime;

use App\Core\Models\Result;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use Override;

/**
 * A Mercure publisher that reaches no hub and keeps the IDs of each MediaInfo read it is asked to
 * announce, and each event it is asked to publish with its topic, for the tests of a service that
 * publishes them.
 */
final class RecordingMercurePublisher extends MercurePublisher
{
    /** @var list<list<int>> The IDs of each announcement, in order. */
    public array $mediaInfoRead = [];

    /** @var list<array{topic: string, event: array<string, mixed>}> Each event with its topic, in order. */
    public array $events = [];

    public function __construct() {}

    /** @param list<int> $mediaFileIds */
    #[Override]
    public function publishMediaInfoRead(array $mediaFileIds): Result
    {
        $this->mediaInfoRead[] = $mediaFileIds;

        return Result::success();
    }

    #[Override]
    public function publishEvent(string $topic, MercureEvent $event): Result
    {
        $this->events[] = ['topic' => $topic, 'event' => $event->toArray()];

        return Result::success();
    }
}
