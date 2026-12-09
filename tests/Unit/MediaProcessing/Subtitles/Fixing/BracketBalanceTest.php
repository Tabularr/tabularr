<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\BracketBalance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The guard every text rule of the fixer passes its change through.
 *
 * Mirrors: src/MediaProcessing/Subtitles/Fixing/BracketBalance.php
 */
final class BracketBalanceTest extends TestCase
{
    #[DataProvider('changes')]
    public function testAChangeIsKeptOnlyWhenItKeepsThePairsOfTheSource(string $before, string $after, bool $kept): void
    {
        self::assertSame($kept, BracketBalance::keeps($before, $after));
        self::assertSame($kept ? $after : $before, BracketBalance::keep($before, $after));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function changes(): iterable
    {
        yield 'a pair removed whole' => ['Hello [] there', 'Hello there', true];
        yield 'a stray opening bracket removed' => ['[tense music[]', '[tense music]', true];
        yield 'a doubled pair made single' => ['[[music]]', '[music]', true];
        yield 'an opening bracket removed that a later cue may close' => ["music]\nHello [", 'music]' . "\n" . 'Hello', true];
        yield 'italics written as brackets' => ['<i>door creaks', '[door creaks', true];
        yield 'a text with no brackets' => ['Hello there', 'Hello, there', true];
        yield 'a closing parenthesis of a nested pair removed' => ['(sighs (quietly))', '(sighs (quietly)', false];
        yield 'the closing parenthesis of a smiley in a pair removed' => ['(laughs :)', '(laughs ', false];
        yield 'an opening bracket removed before its closing one' => ['[door] creaks', 'door] creaks', false];
        yield 'a closing bracket added to one the source left open' => ['[door creaks', '[door creaks]', false];
        yield 'an opening bracket added to one the source left unopened' => ['door creaks]', '[door creaks]', false];
    }

    public function testCountsTheBracketsNothingPairsAtTheEndAndInsideAText(): void
    {
        self::assertSame(1, BracketBalance::openAtEnd('[tense music', '[', ']'));
        self::assertSame(0, BracketBalance::openAtEnd('[a] [b]', '[', ']'));
        self::assertSame(1, BracketBalance::unopenedIn('tense music]', '[', ']'));
        self::assertSame(0, BracketBalance::unopenedIn('(a) b', '(', ')'));
    }
}
