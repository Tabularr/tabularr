<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Tasks\User\Find\FindAbnormalEpisodeSize;
use Tests\Support\AbstractEpisodeMetricFinderTest;

/** Exercises the finder with independent size and bitrate measurements. */
final class FindAbnormalEpisodeSizeTest extends AbstractEpisodeMetricFinderTest
{
    /** @return class-string<FindAbnormalEpisodeSize> */
    #[\Override]
    protected function finderClass(): string
    {
        return FindAbnormalEpisodeSize::class;
    }

    /** @return 'filesize' */
    #[\Override]
    protected function metric(): string
    {
        return 'filesize';
    }
}
