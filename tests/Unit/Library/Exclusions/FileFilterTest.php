<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Exclusions;

use App\Config\Cli\RunOptions;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Logging\LoggerInterface;
use App\Library\Exclusions\FileFilter;
use App\Library\Exclusions\ScanExclusionPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileFilterTest extends TestCase
{
    /**
     * @param array{
     *     includeExtensions?: list<string>, excludeExtensions?: list<string>,
     *     includeNames?: list<string>, excludeNames?: list<string>,
     *     includePaths?: list<string>, excludePaths?: list<string>,
     *     skipHidden?: bool
     * } $rules
     * @param list<Library> $libraries
     */
    private function filterFor(
        array                $rules,
        ?ScanExclusionPolicy $exclusions = null,
        ?LoggerInterface     $logger = null,
        array                $libraries = [],
    ): FileFilter {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getIncludeExtensions')->willReturn($rules['includeExtensions'] ?? []);
        $runOptions->method('getExcludeExtensions')->willReturn($rules['excludeExtensions'] ?? []);
        $runOptions->method('getIncludeFilenames')->willReturn($rules['includeNames'] ?? []);
        $runOptions->method('getExcludeFilenames')->willReturn($rules['excludeNames'] ?? []);
        $runOptions->method('getIncludePaths')->willReturn($rules['includePaths'] ?? []);
        $runOptions->method('getExcludePaths')->willReturn($rules['excludePaths'] ?? []);
        $runOptions->method('isSkipHidden')->willReturn($rules['skipHidden'] ?? false);

        return FileFilter::fromRunOptions($runOptions, $exclusions, $logger, $libraries);
    }

    /**
     * A logger that only remembers its warnings, so a test can say how many were written
     * and what they said.
     *
     * @param list<string> $warnings
     */
    private function recordingLogger(array &$warnings): LoggerInterface
    {
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(
            static function (string|array $message) use (&$warnings): void {
                // Only the string form: this class writes one sentence, and a warning
                // that arrived as an array would fail the counts below rather than hide.
                if (is_string($message)) {
                    $warnings[] = $message;
                }
            },
        );

        return $logger;
    }

    public function testAcceptsEverythingWhenNoRules(): void
    {
        $filter = $this->filterFor([]);
        $this->assertTrue($filter->accepts('/media/tv/Show/ep.mkv'));
    }

    //  Tier A: standing library policy, not per-run options

    public function testATierAExtensionNeverReachesTheIndex(): void
    {
        $filter = $this->filterFor([], ScanExclusionPolicy::fromLists(['nfo'], [], [], []));

        $this->assertFalse($filter->accepts('/media/movies/Heat/heat.nfo'));
        $this->assertTrue($filter->accepts('/media/movies/Heat/heat.mkv'));
    }

    public function testATierAPathGlobNeverReachesTheIndex(): void
    {
        $filter = $this->filterFor([], ScanExclusionPolicy::fromLists([], ['*/.trash/*'], [], []));

        $this->assertFalse($filter->accepts('/media/movies/.trash/old.mkv'));
        $this->assertTrue($filter->accepts('/media/movies/Heat/heat.mkv'));
    }

    public function testTierBRulesDoNotAffectDiscovery(): void
    {
        // The distinction the two tiers exist for: "never enrich" still gets indexed, so
        // the walk must hand it over. Enforcing Tier B here would silently collapse the
        // feature into a single tier.
        $filter = $this->filterFor([], ScanExclusionPolicy::fromLists([], [], ['nfo'], ['*/extras/*']));

        $this->assertTrue($filter->accepts('/media/movies/Heat/heat.nfo'));
        $this->assertTrue($filter->accepts('/media/movies/Heat/Extras/deleted.mkv'));
    }

    public function testATierAOnlyListKeepsEverythingElseOutOfTheWalk(): void
    {
        // The walk needs no code of its own for this: it asks isIgnored(), and the policy
        // carries the only-list. This test is what says so.
        $filter = $this->filterFor([], ScanExclusionPolicy::fromLists([], [], [], [], ['mkv', 'flac'], []));

        $this->assertTrue($filter->accepts('/media/movies/Heat/heat.mkv'));
        $this->assertTrue($filter->accepts('/media/music/track.FLAC'));
        $this->assertFalse($filter->accepts('/media/movies/Heat/heat.iso'));
        $this->assertFalse($filter->accepts('/media/movies/Heat/README'));
    }

    public function testTierAIsCheckedIndependentlyOfThePerRunIncludeList(): void
    {
        // A per-run `--include-ext mkv,nfo` must not be able to re-admit a file the
        // install has said it does not index: the two rule sets answer different
        // questions, and standing policy wins.
        $filter = $this->filterFor(
            ['includeExtensions' => ['mkv', 'nfo']],
            ScanExclusionPolicy::fromLists(['nfo'], [], [], []),
        );

        $this->assertTrue($filter->accepts('/x/a.mkv'));
        $this->assertFalse($filter->accepts('/x/a.nfo'));
    }

    public function testIncludeExtensionsActAsAllowlist(): void
    {
        $filter = $this->filterFor(['includeExtensions' => ['mkv', 'mp4']]);
        $this->assertTrue($filter->accepts('/x/a.mkv'));
        $this->assertTrue($filter->accepts('/x/a.MP4'));
        $this->assertFalse($filter->accepts('/x/a.avi'));
    }

    public function testExcludeExtensionsRejectMatches(): void
    {
        $filter = $this->filterFor(['excludeExtensions' => ['nfo']]);
        $this->assertFalse($filter->accepts('/x/a.nfo'));
        $this->assertTrue($filter->accepts('/x/a.mkv'));
    }

    public function testLiteralFilenamePatternIsEscapedNotTreatedAsRegex(): void
    {
        // "sample.mkv" as a literal must not match "sampleXmkv" (the dot is escaped).
        $filter = $this->filterFor(['excludeNames' => ['sample.mkv']]);
        $this->assertFalse($filter->accepts('/x/sample.mkv'));
        $this->assertTrue($filter->accepts('/x/sampleXmkv.mkv'));
    }

    public function testDelimitedRegexFilenamePatternIsHonored(): void
    {
        // A pattern whose final character is its delimiter is treated as a real
        // regex (this matches the historical anyRegexMatch() behavior; trailing
        // flags like /…/i are NOT supported and fall through to literal handling).
        $filter = $this->filterFor(['excludeNames' => ['/^Trailer/']]);
        $this->assertFalse($filter->accepts('/x/Trailer-1.mkv'));
        $this->assertTrue($filter->accepts('/x/Movie.mkv'));
    }

    public function testAPatternWithTrailingRegexFlagsIsARegexWithThoseFlags(): void
    {
        // The four options are documented `<regex>`, and a regex's modifiers come after
        // its closing delimiter. So "/^trailer/i" is the case-insensitive regex it looks
        // like. It used to be escaped and matched literally, which meant it matched the
        // text "/^trailer/i" and therefore no filename that has ever existed.
        $filter = $this->filterFor(['excludeNames' => ['/^trailer/i']]);

        $this->assertFalse($filter->accepts('/x/Trailer-1.mkv'), 'the i modifier is honored');
        $this->assertTrue($filter->accepts('/x/Movie.mkv'));
        $this->assertTrue($filter->accepts('/x/The-Trailer.mkv'), 'and so is the anchor');
    }

    /**
     *  The trap this whole family exists for, on every option that can carry it.
     *
     * `FileFilter::looksLikeRegex()` reads a pattern whose first character recurs as its
     * last as a delimited regex. So a Unix directory written the natural way, `/media/tv/`,
     * *is* one: delimiter `/`, body `media`, and `tv/` read as modifiers. PCRE refuses it
     * ("Unknown modifier 't'"), `matchesAny()` suppresses the warning because the pattern is
     * user input, and the call returned false for every file there is. As an EXCLUDE rule
     * that quietly excluded nothing; as an INCLUDE rule it quietly filtered out the whole
     * run. Both spellings must now mean the same thing.
     *
     * The filename options carry the same trap with a different character: `.` is a legal
     * delimiter and the one separator basenames really do contain, so `.S01.E01.` is
     * "delimiter `.`, body `S01`, modifiers `E01.`" and fails identically.
     *
     * @param 'includeNames'|'excludeNames'|'includePaths'|'excludePaths' $rule
     */
    #[DataProvider('bothSpellingsProvider')]
    public function testBothSpellingsOfAPathFilterMeanTheSameThing(
        string $rule,
        string $regexShaped,
        string $plain,
        string $matching,
        string $other,
    ): void {
        $isInclude = str_starts_with($rule, 'include');

        foreach ([$regexShaped, $plain] as $spelling) {
            $filter = $this->filterFor([$rule => [$spelling]]);

            self::assertSame(
                $isInclude,
                $filter->accepts($matching),
                "'$spelling' must match $matching",
            );
            self::assertSame(
                $isInclude,
                !$filter->accepts($other),
                "'$spelling' must not match $other",
            );
        }
    }

    /** @return iterable<string, array{string, string, string, string, string}> */
    public static function bothSpellingsProvider(): iterable
    {
        $tv = '/media/tv/Show.S01.E01.mkv';
        $movie = '/media/movies/Heat.S02.E05.mkv';

        foreach (['includePaths', 'excludePaths'] as $rule) {
            yield "$rule, a directory with a trailing slash" => [$rule, '/media/tv/', '/media/tv', $tv, $movie];
        }
        foreach (['includeNames', 'excludeNames'] as $rule) {
            yield "$rule, a dotted filename fragment" => [$rule, '.S01.E01.', '.S01.E01', $tv, $movie];
        }
    }

    /**
     * And a pattern that IS a valid delimited regex with a modifier keeps being one. The
     * fix above must not have been "treat everything as a literal", which would break
     * every filter anyone wrote on purpose.
     */
    public function testAValidDelimitedRegexWithAModifierStillMatchesAsARegex(): void
    {
        $filter = $this->filterFor(['includePaths' => ['/tv/i']]);

        self::assertTrue($filter->accepts('/media/TV/Show/ep.mkv'), 'the i modifier is honored');
        self::assertTrue($filter->accepts('/media/tv/Show/ep.mkv'));
        self::assertFalse($filter->accepts('/media/movies/Heat/heat.mkv'));
    }

    /**
     * The half of the fix that keeps the *advice* honest. The failure message tells the
     * user to write `/media/tv` instead, which is only good advice if that spelling is
     * read as a literal rather than as "delimiter `/`, body `media`, modifiers `tv`". The
     * modifier letters are what separate the two, and `t` is not one.
     */
    public function testTheSpellingTheErrorRecommendsIsItselfUsable(): void
    {
        self::assertNull(FileFilter::regexError('#/media/tv/#'), 'a compiling regex has no error');
        self::assertSame("Unknown modifier 't'", FileFilter::regexError('/media/tv/'));
        self::assertSame('/media/tv', FileFilter::literalSpellingOf('/media/tv/'));
        self::assertNull(FileFilter::regexError(FileFilter::literalSpellingOf('/media/tv/')));
    }

    /**
     * An ordinary word that happens to start and end with the same letter was a regex too,
     * delimited by that letter, which PCRE refuses outright ("Delimiter must not be
     * alphanumeric or backslash"). So `exclude-filename sames` matched nothing at all. A
     * legal delimiter is never alphanumeric, so this is now simply a literal, with no
     * warning to write about it.
     */
    public function testAWordThatStartsAndEndsWithTheSameLetterIsALiteral(): void
    {
        $warnings = [];
        $filter = $this->filterFor(['excludeNames' => ['sames']], null, $this->recordingLogger($warnings));

        self::assertFalse($filter->accepts('/x/the-sames-cut.mkv'));
        self::assertTrue($filter->accepts('/x/other.mkv'));
        self::assertSame([], $warnings, 'a plain word is not a broken regex');
        self::assertNull(FileFilter::regexError('sames'));
    }

    /**
     * The warning names the pattern and PCRE's own reason, and is written once per
     * compile. Not once per file. A walk visits hundreds of thousands of paths; a line
     * per path would be the log, and the run.
     */
    public function testABrokenPatternIsReportedOncePerCompileNamingTheReason(): void
    {
        $warnings = [];
        $filter = $this->filterFor(['excludePaths' => ['/media/tv/']], null, $this->recordingLogger($warnings));

        foreach (['/media/tv/a.mkv', '/media/tv/b.mkv', '/media/movies/c.mkv'] as $path) {
            $filter->accepts($path);
        }

        self::assertCount(1, $warnings, 'compiled once, so reported once');

        // The whole sentence, not a substring of it. This one is not incidental log text
        // the house rule tells you to leave alone: naming the option, the pattern, PCRE's
        // own reason and the spelling that works is the entire remedy a user gets for a
        // filter that has quietly stopped meaning what they typed.
        self::assertSame(
            "exclude-paths pattern '/media/tv/' is not a valid regex (Unknown modifier 't');"
            . ' matching it literally instead. Write /media/tv to say so explicitly.',
            $warnings[0],
        );
    }

    /**
     *  The three shapes that are not a delimited regex, each of which was silently
     * matching nothing before, and none of which may now be reported as broken either.
     * a warning about an ordinary path is noise that teaches people to ignore the real one.
     *
     * @param non-empty-string $pattern
     */
    #[DataProvider('notADelimitedRegexProvider')]
    public function testAPatternThatIsNotADelimitedRegexIsMatchedLiterallyAndInSilence(
        string $pattern,
        string $matching,
    ): void {
        $warnings = [];
        $filter = $this->filterFor(['excludePaths' => [$pattern]], null, $this->recordingLogger($warnings));

        self::assertSame([], $warnings, "'$pattern' is a literal, not a broken regex");
        self::assertFalse($filter->accepts($matching), "'$pattern' must match it literally");
        self::assertTrue($filter->accepts('/srv/other/file.mkv'));
        self::assertNull(FileFilter::regexError($pattern));
    }

    /** @return iterable<string, array{string, string}> */
    public static function notADelimitedRegexProvider(): iterable
    {
        // A backslash and whitespace are the two characters PCRE names alongside
        // alphanumerics as illegal delimiters, so neither can open a regex.
        yield 'a Windows path fragment' => ['\media\tv\\', 'C:\media\tv\Show\ep.mkv'];
        yield 'a padded fragment'       => [' tv ', '/media/a tv b/ep.mkv'];
        // Only an OPENING delimiter: `strrpos()` finds it back at position 0, so there is
        // nothing closing it and `mix` is a directory, not three modifier letters.
        yield 'an unclosed delimiter'   => ['/mix', '/srv/mix/ep.mkv'];
        // A closing delimiter followed by something that is not a modifier run. `h` is not
        // a modifier, so the run is `hi` and not `i`. The delimiter is never part of it.
        yield 'a two-letter last segment' => ['/media/tv/hi', '/media/tv/hi/ep.mkv'];
    }

    /**
     * The advice for a pattern that is regex-shaped but does not *end* in its delimiter:
     * dropping the closing one would leave it just as broken, so the opening one goes
     * instead and what remains is plain text.
     */
    public function testTheAdviceForAPatternThatDoesNotEndInItsDelimiterDropsTheOpeningOne(): void
    {
        self::assertStringContainsString(
            'missing closing parenthesis',
            (string) FileFilter::regexError('/(unclosed/i'),
        );
        self::assertSame('(unclosed/i', FileFilter::literalSpellingOf('/(unclosed/i'));
        self::assertNull(FileFilter::regexError('(unclosed/i'));
    }

    /** One warning per broken pattern, and none for the patterns beside them that compile. */
    public function testOnlyTheBrokenPatternsAreReported(): void
    {
        $warnings = [];
        $this->filterFor(
            ['excludePaths' => ['/media/tv/', '/media/movies', '/x/y/'], 'includeNames' => ['/tv/i']],
            null,
            $this->recordingLogger($warnings),
        );

        self::assertCount(2, $warnings);
        self::assertStringContainsString('/media/tv/', $warnings[0]);
        self::assertStringContainsString('/x/y/', $warnings[1]);
    }

    /**
     * A run with no logger still filters. The argument is optional so that
     * {@see FileFilter::fromRunOptions()} stays usable from a context that has none, and a
     * broken pattern must degrade to a literal there too rather than to a fatal.
     */
    public function testABrokenPatternIsStillReadLiterallyWithNoLoggerToTell(): void
    {
        $filter = $this->filterFor(['excludePaths' => ['/media/tv/']]);

        self::assertFalse($filter->accepts('/media/tv/Show/ep.mkv'));
        self::assertTrue($filter->accepts('/media/movies/Heat/heat.mkv'));
    }

    public function testIncludeNamesActAsAllowlist(): void
    {
        $filter = $this->filterFor(['includeNames' => ['/S\d\dE\d\d/']]);
        $this->assertTrue($filter->accepts('/x/Show S01E01.mkv'));
        $this->assertFalse($filter->accepts('/x/Show.mkv'));
    }

    public function testPathPatternsMatchAgainstFullPath(): void
    {
        $filter = $this->filterFor(['excludePaths' => ['/extras/']]);
        $this->assertFalse($filter->accepts('/media/tv/Show/extras/clip.mkv'));
        $this->assertTrue($filter->accepts('/media/tv/Show/Season 01/ep.mkv'));
    }

    public function testSkipHiddenRejectsDotSegments(): void
    {
        $filter = $this->filterFor(['skipHidden' => true]);
        $this->assertFalse($filter->accepts('/media/tv/.hidden/ep.mkv'));
        $this->assertFalse($filter->accepts('/media/tv/Show/.ep.mkv'));
        $this->assertTrue($filter->accepts('/media/tv/Show/ep.mkv'));
    }

    /**
     * The toggle judges the part of the path below its library root. A title named with a
     * leading dot is indexed, and so is a whole library kept under a dot folder.
     */
    public function testSkipHiddenJudgesThePathBelowTheLibraryRoot(): void
    {
        $libraries = [
            new Library('tv', 'TV', '', [new LibraryPath('/media/tv', 'tv', 1, null, false)]),
            new Library('anime', 'Anime', '', [new LibraryPath('/home/me/.media/Anime', 'tv', 1, null, false)]),
        ];
        $filter = $this->filterFor(['skipHidden' => true], libraries: $libraries);

        $this->assertTrue($filter->accepts('/media/tv/.hack SIGN/Season 01/ep.mkv'));
        $this->assertTrue($filter->accepts('/home/me/.media/Anime/Show/ep.mkv'));
        $this->assertFalse($filter->accepts('/media/tv/Show/.actors/actor.jpg'));
        $this->assertFalse($filter->accepts('/media/tv/.DS_Store'));
        $this->assertTrue($filter->hidesDirectory('/media/tv/Show/.actors'));
        $this->assertFalse($filter->hidesDirectory('/media/tv/.hack SIGN'));
    }

    /** With the toggle off nothing is hidden, a dot folder inside a title included. */
    public function testWithSkipHiddenOffNoDirectoryIsHidden(): void
    {
        $libraries = [new Library('tv', 'TV', '', [new LibraryPath('/media/tv', 'tv', 1, null, false)])];
        $filter = $this->filterFor([], libraries: $libraries);

        $this->assertFalse($filter->hidesDirectory('/media/tv/Show/.actors'));
        $this->assertTrue($filter->accepts('/media/tv/Show/.actors/actor.jpg'));
    }

    /** A NAS recycle bin is Tier A on every install, with no rule configured. */
    public function testAFileInsideASystemFolderIsNeverAccepted(): void
    {
        $filter = $this->filterFor([]);

        $this->assertFalse($filter->accepts('/media/tv/#recycle/Show/ep.mkv'));
        $this->assertFalse($filter->accepts('T:/$RECYCLE.BIN/S-1-5-21/ep.mkv'));
    }

    public function testEmptyPatternsAreIgnored(): void
    {
        // Empty pattern strings must be dropped, not compiled into a regex that
        // matches everything.
        $filter = $this->filterFor(['excludeNames' => ['', '']]);
        $this->assertTrue($filter->accepts('/x/a.mkv'));
    }

    /**
     * An include list is an allowlist: a path that matches passes and one that does not is
     * refused. Inverted, it is precisely the set of files nobody asked for. And every
     * assertion that only names an EXCLUDE rule is satisfied either way.
     */
    public function testAnIncludePathListAdmitsWhatItMatchesAndNothingElse(): void
    {
        $filter = $this->filterFor(['includePaths' => ['/media/tv']]);

        $this->assertTrue($filter->accepts('/media/tv/Show/ep.mkv'));
        $this->assertFalse($filter->accepts('/media/movies/Heat/heat.mkv'));
    }

    /**
     * A blank pattern in the middle of a list is dropped, not a full stop: everything
     * after it must still compile. A settings textarea produces empty lines routinely.
     */
    public function testABlankPatternDoesNotSwallowThePatternsAfterIt(): void
    {
        $filter = $this->filterFor(['excludeNames' => ['', 'sample', 'trailer']]);

        $this->assertFalse($filter->accepts('/media/tv/Show/sample.mkv'));
        $this->assertFalse($filter->accepts('/media/tv/Show/trailer.mkv'), 'the last pattern compiles too');
        $this->assertTrue($filter->accepts('/media/tv/Show/ep.mkv'));
    }

    /**
     * A pattern is only treated as a regex when it is long enough to be one. Two
     * characters cannot delimit anything, and `//` read as a regex is the empty pattern.
     * which matches every filename there is, so one stray line in an exclude list would
     * exclude the entire library.
     */
    public function testATwoCharacterPatternIsALiteralNotAnEmptyRegex(): void
    {
        $filter = $this->filterFor(['excludeNames' => ['//']]);

        $this->assertTrue($filter->accepts('/media/tv/Show/ep.mkv'));
    }
}
