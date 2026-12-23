<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\ReleaseLocks;

use App\MediaManager\ReleaseLocks\ReleaseLockKind;
use App\MediaManager\ReleaseLocks\ReleaseProfileTerm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The terms Tabularr writes into a release profile, matched as Sonarr and Radarr match them. */
final class ReleaseLockKindTest extends TestCase
{
    /** @return iterable<string, array{ReleaseLockKind, string, string, bool}> */
    public static function releases(): iterable
    {
        $group = ReleaseLockKind::ReleaseGroup;
        yield 'after a hyphen' => [$group, 'MARK', 'Show.S01E01.1080p.x264-MARK', true];
        yield 'in lowercase' => [$group, 'MARK', 'Show.S01E01.1080p.x264-mark', true];
        yield 'in brackets first' => [$group, 'MARK', '[MARK] Show - 01 [1080p]', true];
        yield 'a site after it' => [$group, 'MARK', 'Show.S01E01.x264-MARK[rartv]', true];
        yield 'a repost after it' => [$group, 'MARK', 'Show.S01E01.x264-MARK-Obfuscated', true];
        yield 'last in brackets' => [$group, 'Tigole', 'Show S01 (1080p BluRay x265 10bit Tigole)', true];
        yield 'last with no hyphen' => [$group, 'YIFY', 'Movie.2012.1080p.BluRay.x264.YIFY', true];
        yield 'a longer group' => [$group, 'MARK', 'Show.S01E01.x264-MARKET', false];
        yield 'a word of the title' => [$group, 'MARK', 'Mark.of.Cain.S01E01.x264-OTHER', false];
        yield 'no group' => [$group, 'MARK', 'Show.S01E01.1080p.WEB-DL', false];
        yield 'dots in the group' => [$group, 'E.N.D', 'Show.S01E01.x264-E.N.D', true];
        yield 'dots are no wildcard' => [$group, 'E.N.D', 'Show.S01E01.x264-EXNXD', false];
        yield 'a sign at the end' => [$group, 'GRP!', 'Show.S01E01.x264-GRP!', true];
        yield 'signs a pattern uses' => [$group, 'A+(B)/C', 'Show.S01E01.x264-A+(B)/C', true];
        $service = ReleaseLockKind::StreamingService;
        yield 'service' => [$service, 'AMZN', 'Show.S01E01.1080p.AMZN.WEB-DL.x264-MARK', true];
        yield 'other service' => [$service, 'AMZN', 'Show.S01E01.1080p.NF.WEB-DL.x264-MARK', false];
        yield 'service inside a word' => [$service, 'NF', 'Show.S01E01.Info.WEB-DL.x264-MARK', false];
        yield 'word service before WEB' => [$service, 'NOW', 'Show.S01E01.1080p.NOW.WEB-DL.x264-MARK', true];
        yield 'word service in a title' => [$service, 'NOW', 'Now.and.Then.S01E01.AMZN.WEB-DL.x264-MARK', false];
        $word = ReleaseLockKind::Word;
        yield 'word' => [$word, '1080p', 'Show.S01E01.1080p.WEB-DL.x264-MARK', true];
        yield 'word missing' => [$word, '1080p', 'Show.S01E01.720p.WEB-DL.x264-MARK', false];
        yield 'word inside another' => [$word, 'DUAL', 'Individual.S01E01.720p.x264-MARK', false];
    }

    #[DataProvider('releases')]
    public function testATermLetsTheRightReleasesThrough(ReleaseLockKind $kind, string $value, string $release, bool $passes): void
    {
        self::assertSame($passes, ReleaseProfileTerm::matches($kind->term($value), $release));
    }

    /** @return iterable<string, array{ReleaseLockKind, string, string, bool}> */
    public static function termsOfAPerson(): iterable
    {
        $group = ReleaseLockKind::ReleaseGroup;
        yield 'text with a hyphen' => [$group, '-MARK', 'MARK', true];
        yield 'text in brackets' => [$group, '[mark]', 'MARK', true];
        yield 'text alone' => [$group, 'mark', 'MARK', true];
        yield 'a pattern' => [$group, '/\bmark\b/i', 'MARK', true];
        yield 'another group' => [$group, '-GROUP', 'MARK', false];
        yield 'something else' => [$group, 'dual', 'MARK', false];
        yield 'what every release has' => [$group, '/./', 'MARK', false];
        yield 'a pattern nobody can read' => [$group, '/[/i', 'MARK', false];
        yield 'a switch nobody knows' => [$group, '/mark/iq', 'MARK', false];
        yield 'a service' => [ReleaseLockKind::StreamingService, 'amzn', 'AMZN', true];
        yield 'a word of the sample' => [ReleaseLockKind::Word, '/(?<![a-z0-9])End(?![a-z0-9])/i', 'End', true];
    }

    #[DataProvider('termsOfAPerson')]
    public function testATermIsReadForTheValueItAsksFor(ReleaseLockKind $kind, string $term, string $value, bool $asks): void
    {
        self::assertSame($asks, $kind->isAskedForBy($term, $value));
    }
}
