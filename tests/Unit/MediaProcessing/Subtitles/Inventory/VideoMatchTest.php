<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\MatchEvidence;
use App\MediaProcessing\Subtitles\Inventory\MatchEvidenceKind;
use App\MediaProcessing\Subtitles\Inventory\MatchOutcome;
use App\MediaProcessing\Subtitles\Inventory\VideoMatch;
use App\MediaProcessing\Subtitles\Inventory\VideoMatchCandidate;
use PHPUnit\Framework\TestCase;

final class VideoMatchTest extends TestCase
{
    public function testAMatchCarriesItsVideosAndEvidence(): void
    {
        $candidate = new VideoMatchCandidate(4, 'Show', [[1, 4]]);
        $evidence = new MatchEvidence(MatchEvidenceKind::ExactStem);

        $match = VideoMatch::matched([$candidate], $evidence);

        self::assertTrue($match->isMatched());
        self::assertSame(MatchOutcome::Matched, $match->outcome);
        self::assertSame([$candidate], $match->videos);
        self::assertSame($evidence, $match->evidence);
        self::assertSame('', $match->reason);
    }

    public function testAMissCarriesItsReasonAndNoEvidence(): void
    {
        $match = VideoMatch::unmatched(MatchOutcome::Ambiguous, '2 videos match S01E04.');

        self::assertFalse($match->isMatched());
        self::assertSame(MatchOutcome::Ambiguous, $match->outcome);
        self::assertSame([], $match->videos);
        self::assertNull($match->evidence);
        self::assertSame('2 videos match S01E04.', $match->reason);
    }
}
