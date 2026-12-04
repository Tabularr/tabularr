<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Tasks\User\Find\FindAbnormalEpisodeBitrate;
use Tests\Support\AbstractEpisodeMetricFinderTest;

/** Exercises the finder with independent size and bitrate measurements. */
final class FindAbnormalEpisodeBitrateTest extends AbstractEpisodeMetricFinderTest
{
    /** @return class-string<FindAbnormalEpisodeBitrate> */
    #[\Override]
    protected function finderClass(): string
    {
        return FindAbnormalEpisodeBitrate::class;
    }

    /** @return 'bitrate' */
    #[\Override]
    protected function metric(): string
    {
        return 'bitrate';
    }
}
