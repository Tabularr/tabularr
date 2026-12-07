<?php

declare(strict_types=1);

namespace Tests\Support\Realtime;

use App\Core\Models\Result;
use App\Realtime\Mercure\MercurePublisher;
use Override;

/**
 * A Mercure publisher that reaches no hub and keeps the IDs of each MediaInfo read it is asked to
 * announce, for the tests of a service that publishes them.
 */
final class RecordingMercurePublisher extends MercurePublisher
{
    /** @var list<list<int>> The IDs of each announcement, in order. */
    public array $mediaInfoRead = [];

    public function __construct() {}

    /** @param list<int> $mediaFileIds */
    #[Override]
    public function publishMediaInfoRead(array $mediaFileIds): Result
    {
        $this->mediaInfoRead[] = $mediaFileIds;

        return Result::success();
    }
}
