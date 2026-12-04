<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\MatchEvidence;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidenceKind;
use PHPUnit\Framework\TestCase;

final class MatchEvidenceTest extends TestCase
{
    public function testOnlyTheStemFollowsTheVideoName(): void
    {
        foreach (MatchEvidenceKind::cases() as $kind) {
            self::assertSame($kind === MatchEvidenceKind::ExactStem, (new MatchEvidence($kind, 'x'))->followsVideoName());
        }
    }

    public function testLabelsNameTheEvidence(): void
    {
        self::assertSame('Same name as the video', (new MatchEvidence(MatchEvidenceKind::ExactStem))->label());
        self::assertSame('Placed by you', (new MatchEvidence(MatchEvidenceKind::UserPlacement))->label());
        self::assertSame('1x03 in the name', (new MatchEvidence(MatchEvidenceKind::CrossNotation, '1x03'))->label());
        self::assertSame('S01E04 in the name', (new MatchEvidence(MatchEvidenceKind::SeasonEpisode, 'S01E04'))->label());
        self::assertSame('ep 5 in the name', (new MatchEvidence(MatchEvidenceKind::EpisodeNumber, 'ep 5'))->label());
    }
}
