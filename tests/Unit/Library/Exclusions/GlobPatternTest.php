<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Exclusions;

use App\Library\Exclusions\GlobPattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The glob dialect itself. Its SQL twin is pinned separately by
 * {@see GlobPatternSqliteEquivalenceTest}; this file pins what the pattern means.
 */
final class GlobPatternTest extends TestCase
{
    /**
     * @return list<array{0: string, 1: string, 2: bool}>
     */
    public static function matchCases(): array
    {
        return [
            // A pattern is anchored, and `*` crosses directory separators, which is what
            // makes the anchoring painless.
            ['*.nfo', '/media/movies/heat (1995)/heat.nfo', true],
            ['*.nfo', '/media/movies/heat (1995)/heat.mkv', false],
            ['*.nfo', '/media/nfo/heat.mkv', false],
            ['*/extras/*', '/media/movies/heat (1995)/extras/deleted.mkv', true],
            ['*/extras/*', '/media/movies/heat (1995)/heat.mkv', false],

            // Anchoring is real: a bare literal matches only the whole path.
            ['heat.mkv', '/media/movies/heat.mkv', false],
            ['/media/movies/heat.mkv', '/media/movies/heat.mkv', true],

            // Case is ignored on both halves.
            ['*.NFO', '/media/Heat.nfo', true],
            ['*/Extras/*', '/media/heat/extras/x.mkv', true],

            // `?` is exactly one character and does not cross into "any run".
            ['/media/cd?/x.mkv', '/media/cd1/x.mkv', true],
            ['/media/cd?/x.mkv', '/media/cd12/x.mkv', false],

            // Character classes, including negation with `^` (SQLite's spelling).
            ['/media/cd[12]/x.mkv', '/media/cd2/x.mkv', true],
            ['/media/cd[12]/x.mkv', '/media/cd3/x.mkv', false],
            ['/media/cd[0-9]/x.mkv', '/media/cd7/x.mkv', true],
            ['/media/cd[^0-9]/x.mkv', '/media/cda/x.mkv', true],
            ['/media/cd[^0-9]/x.mkv', '/media/cd7/x.mkv', false],

            // Regex metacharacters in a pattern are literal, so a user who types a regex
            // out of habit gets a pattern that matches nothing rather than one that
            // matches everything.
            ['*.(mkv|avi)', '/media/x.mkv', false],
            ['*.(mkv|avi)', '/media/x.(mkv|avi)', true],
            ['*+.mkv', '/media/xxx.mkv', false],

            // A dot is a dot.
            ['*/a.mkv', '/media/aXmkv', false],
        ];
    }

    #[DataProvider('matchCases')]
    public function testPatternMatchesExactlyWhatItSays(string $pattern, string $path, bool $expected): void
    {
        $regex = GlobPattern::compile($pattern);

        self::assertIsString($regex, 'pattern should compile: ' . $pattern);
        self::assertSame(
            $expected,
            preg_match($regex, strtolower($path)) === 1,
            sprintf('pattern "%s" against "%s"', $pattern, $path),
        );
    }

    public function testAnUnclosedCharacterClassIsRefusedRatherThanGuessedAt(): void
    {
        self::assertNull(GlobPattern::compile('/media/cd[12/x.mkv'));
        self::assertSame(
            'Unclosed "[". A character class must be closed with "]".',
            GlobPattern::validate('/media/cd[12/x.mkv'),
        );
    }

    public function testAnEmptyPatternIsNotAWildcard(): void
    {
        // The failure that matters: if an empty field compiled to `/^.*$/` it would
        // exclude the entire library the moment someone cleared the box.
        self::assertNull(GlobPattern::compile(''));
        self::assertNull(GlobPattern::compile('   '));
        self::assertSame('Pattern is empty.', GlobPattern::validate('  '));
    }

    public function testAUsablePatternValidatesClean(): void
    {
        self::assertNull(GlobPattern::validate('*/Extras/*'));
        self::assertNull(GlobPattern::validate('*.nfo'));
    }

    public function testNothingAUserCanTypeProducesACatastrophicallyBacktrackingRegex(): void
    {
        // The reason this is a glob and not a regex: the classic killer pattern reaches
        // the compiler as literal text, so it costs one linear scan rather than minutes.
        $regex = GlobPattern::compile('(a+)+$');
        self::assertIsString($regex);

        $subject = str_repeat('a', 40) . 'b';
        $start = hrtime(true);
        preg_match($regex, $subject);
        $elapsedMs = (hrtime(true) - $start) / 1_000_000;

        self::assertLessThan(50.0, $elapsedMs, 'a user-supplied pattern must not be able to blow up matching');
        self::assertSame(PREG_NO_ERROR, preg_last_error());
    }

    public function testTheSqliteFormIsTheLowercasedPatternItself(): void
    {
        self::assertSame('*/extras/*', GlobPattern::toSqliteGlob('  */Extras/*  '));
    }
}
