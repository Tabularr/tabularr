<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\EpisodeNotation;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidenceKind;
use PHPUnit\Framework\TestCase;

final class MatchEvidenceKindTest extends TestCase
{
    public function testEachNotationMapsToAnEvidenceKind(): void
    {
        self::assertSame(MatchEvidenceKind::SeasonEpisode, MatchEvidenceKind::fromNotation(EpisodeNotation::SeasonEpisode));
        self::assertSame(MatchEvidenceKind::CrossNotation, MatchEvidenceKind::fromNotation(EpisodeNotation::CrossNotation));
        self::assertSame(MatchEvidenceKind::EpisodeNumber, MatchEvidenceKind::fromNotation(EpisodeNotation::EpisodeWord));
        self::assertSame(MatchEvidenceKind::EpisodeNumber, MatchEvidenceKind::fromNotation(EpisodeNotation::BareNumber));
    }
}
