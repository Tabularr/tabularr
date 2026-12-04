<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\EpisodeNotation;
use PHPUnit\Framework\TestCase;

final class EpisodeNotationTest extends TestCase
{
    public function testOnlyTheSeasonNotationsCarryASeason(): void
    {
        self::assertTrue(EpisodeNotation::SeasonEpisode->carriesSeason());
        self::assertTrue(EpisodeNotation::CrossNotation->carriesSeason());
        self::assertFalse(EpisodeNotation::EpisodeWord->carriesSeason());
        self::assertFalse(EpisodeNotation::BareNumber->carriesSeason());
    }
}
