<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\SentenceEnd;
use PHPUnit\Framework\TestCase;

/**
 * A sentence that ends on a name gets its full stop only when the name does not end one already,
 * so an episode titled "The End?" is never followed by a second mark, and fragments joined into
 * sentences keep the mark a name ends in.
 */
final class SentenceEndTest extends TestCase
{
    public function testAFullStopFollowsOnlyANameThatEndsNoSentence(): void
    {
        self::assertSame('Kodocha (1996) is set.', SentenceEnd::of('Kodocha (1996) is set'));
        self::assertSame('S01E22 The End?', SentenceEnd::of('S01E22 The End?'));
        self::assertSame('S02E05 Really! Sincerely Really!', SentenceEnd::of('S02E05 Really! Sincerely Really!'));
        self::assertSame('S02E02 The First Kiss Ruined My Life.', SentenceEnd::of('S02E02 The First Kiss Ruined My Life.'));
        self::assertSame('He said "Stop!"', SentenceEnd::of('He said "Stop!"'));
        self::assertSame('', SentenceEnd::of(''));
    }

    public function testAColonFollowsOnlyANameThatEndsNoSentence(): void
    {
        self::assertSame('Two files are set to S01E07 Pilot:', SentenceEnd::withMark('Two files are set to S01E07 Pilot', ':'));
        self::assertSame('Two files are set to S01E07 Has Just Begun!', SentenceEnd::withMark('Two files are set to S01E07 Has Just Begun!', ':'));
    }

    public function testFragmentsJoinIntoSentencesAndTheLastStaysOpen(): void
    {
        self::assertSame('1 mark moved. It shows S01E22 The End? Plex reads it again', SentenceEnd::joined(['1 mark moved', '', 'It shows S01E22 The End?', 'Plex reads it again']));
        self::assertSame('', SentenceEnd::joined(['', '']));
    }
}
