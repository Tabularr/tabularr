<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Exclusions;

use App\Library\Exclusions\ScanExclusionPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScanExclusionPolicyTest extends TestCase
{
    public function testAnUnconfiguredPolicyExcludesNothing(): void
    {
        $policy = ScanExclusionPolicy::none();

        self::assertFalse($policy->isIgnored('/media/movies/heat.nfo'));
        self::assertFalse($policy->suppressesEnrichment('/media/movies/heat.nfo'));
        self::assertFalse($policy->hasIgnoreRules());
        self::assertFalse($policy->hasEnrichmentRules());
        self::assertSame([], $policy->noEnrichExtensions());
        self::assertSame([], $policy->noEnrichGlobs());
    }

    public function testTheTwoTiersAreIndependent(): void
    {
        // The whole point of two tiers: a file can be un-indexed, un-enriched, both, or
        // neither, and one rule set must never leak into the other's answer.
        $policy = ScanExclusionPolicy::fromLists(['nfo'], [], ['jpg'], []);

        self::assertTrue($policy->isIgnored('/media/heat.nfo'));
        self::assertFalse($policy->suppressesEnrichment('/media/heat.nfo'));

        self::assertTrue($policy->suppressesEnrichment('/media/poster.jpg'));
        self::assertFalse($policy->isIgnored('/media/poster.jpg'));

        self::assertFalse($policy->isIgnored('/media/heat.mkv'));
        self::assertFalse($policy->suppressesEnrichment('/media/heat.mkv'));
    }

    public function testExtensionMatchingIgnoresCaseOnBothSides(): void
    {
        $policy = ScanExclusionPolicy::fromLists(['NFO'], [], [], []);

        self::assertTrue($policy->isIgnored('/media/heat.nfo'));
        self::assertTrue($policy->isIgnored('/media/heat.NFO'));
        self::assertTrue($policy->isIgnored('/media/heat.Nfo'));
    }

    /**
     * The agreement that makes the SQL half of Tier B correct: `extensionOf()` has to
     * return what the scanner wrote into `media_files.file_extension`, or a file could be
     * skipped in memory and still selected by the query on every scan.
     */
    #[DataProvider('extensionCases')]
    public function testExtensionOfMirrorsTheStoredColumnRule(string $path, string $expected): void
    {
        self::assertSame($expected, ScanExclusionPolicy::extensionOf($path));
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function extensionCases(): array
    {
        return [
            ['/media/heat.mkv', 'mkv'],
            ['/media/heat.MKV', 'mkv'],
            ['/media/heat.sample.mkv', 'mkv'],
            ['/media/README', ''],
            // A dot-file has no extension by this rule. Hiding those is the
            // "Skip hidden files" toggle's job, and conflating the two would make
            // `nfo` in the exclusion box also swallow a file literally named `.nfo`.
            ['/media/.nfo', ''],
            ['/media/heat.', ''],
            ['/media/dir.v2/heat', ''],
            // A ONE-character extension is the boundary the `strlen($filename) - 1` test
            // sits on: shift that bound by one either way and `.b` reads as a trailing
            // dot, so every `.m`/`.b` file falls outside an only-list that names it.
            ['/media/heat.b', 'b'],
            ['/media/a.b', 'b'],
        ];
    }

    /**
     * A policy configured with PATH GLOBS alone still reports itself as configured.
     *
     * `hasIgnoreRules()` / `hasEnrichmentRules()` are three-term ORs (`:218`, `:223`) and
     * the callers use them to decide whether to consult the policy at all. Changing the
     * precedence so the regex term only counts alongside an extension list makes a
     * pattern-only install report "no rules" and skip its own exclusions entirely, and
     * every existing fixture pairs a pattern with an extension list, so nothing saw it.
     */
    public function testAPolicyConfiguredWithPathRulesAloneStillReportsItselfConfigured(): void
    {
        $ignoreOnly = ScanExclusionPolicy::fromLists([], ['*/.trash/*'], [], []);
        self::assertTrue($ignoreOnly->hasIgnoreRules(), 'A tier-A path rule is a rule.');
        self::assertFalse($ignoreOnly->hasEnrichmentRules());

        $enrichOnly = ScanExclusionPolicy::fromLists([], [], [], ['*/extras/*']);
        self::assertTrue($enrichOnly->hasEnrichmentRules(), 'A tier-B path rule is a rule.');
        self::assertFalse($enrichOnly->hasIgnoreRules());

        $onlyListOnly = ScanExclusionPolicy::fromLists([], [], [], [], ['mkv'], ['mkv']);
        self::assertTrue($onlyListOnly->hasIgnoreRules());
        self::assertTrue($onlyListOnly->hasEnrichmentRules());
    }

    public function testAPatternIsMatchedAgainstTheWholePathNotTheFilename(): void
    {
        $policy = ScanExclusionPolicy::fromLists([], ['*/extras/*'], [], []);

        self::assertTrue($policy->isIgnored('/media/movies/Heat/Extras/deleted.mkv'));
        self::assertFalse($policy->isIgnored('/media/movies/Heat/deleted.mkv'));
    }

    public function testWindowsSeparatorsAreNormalizedBeforeMatching(): void
    {
        // Patterns are written with forward slashes because that is what the database
        // stores; a caller handing over a native Windows path must still get the same
        // verdict, or the walk and the DB would disagree about the same file.
        $policy = ScanExclusionPolicy::fromLists([], ['*/extras/*'], [], []);

        self::assertTrue($policy->isIgnored('C:\\media\\movies\\Heat\\Extras\\deleted.mkv'));
    }

    public function testAnUnusablePatternIsDroppedRatherThanKillingTheRun(): void
    {
        // A hand-edited app_settings row or a bundle from a newer version can carry one.
        // The good rule beside it must keep working.
        $policy = ScanExclusionPolicy::fromLists([], ['*/cd[12/*', '*/extras/*'], [], []);

        self::assertTrue($policy->isIgnored('/media/movies/Heat/extras/x.mkv'));
        self::assertFalse($policy->isIgnored('/media/movies/Heat/cd1/x.mkv'));
    }

    public function testADroppedPatternIsNotHandedToSql(): void
    {
        // If an unusable pattern reached the query it would be a SQL-side GLOB whose
        // meaning nothing in PHP agrees with. Exactly the drift the equivalence test
        // exists to stop.
        $policy = ScanExclusionPolicy::fromLists([], [], [], ['*/cd[12/*', '*/extras/*']);

        self::assertSame(['*/extras/*'], $policy->noEnrichGlobs());
    }

    public function testTheSqlProjectionCarriesEveryTierBRule(): void
    {
        $policy = ScanExclusionPolicy::fromLists([], [], ['NFO', 'txt'], ['*/Extras/*']);

        self::assertSame(['nfo', 'txt'], $policy->noEnrichExtensions(), 'extensions reach SQL lowercased');
        self::assertSame(['*/extras/*'], $policy->noEnrichGlobs(), 'globs reach SQL lowercased');
        self::assertTrue($policy->hasEnrichmentRules());
    }

    public function testAnAllDigitExtensionStaysAStringOnTheWayToSql(): void
    {
        // PHP turns an all-digit array key into an int; bound as an integer it would never
        // equal the TEXT column, so `.1` split files would silently keep being probed.
        $policy = ScanExclusionPolicy::fromLists([], [], ['1', '001'], []);

        self::assertSame(['1', '001'], $policy->noEnrichExtensions());
        self::assertTrue($policy->suppressesEnrichment('/media/archive.1'));
    }

    public function testAPolicyWithOnlyIgnoreRulesReportsNoEnrichmentRules(): void
    {
        // Guards the short-circuit every Tier-B call site leans on: an install that only
        // hides NFO files must not start paying for exclusion clauses in the gap-fill.
        $policy = ScanExclusionPolicy::fromLists(['nfo'], ['*/extras/*'], [], []);

        self::assertTrue($policy->hasIgnoreRules());
        self::assertFalse($policy->hasEnrichmentRules());
    }

    // Only-lists

    // The half a blacklist cannot express. "Only index audio and video" has to catch the
    // extension nobody anticipated, `iso`, `part`, `exe`, which is precisely what an
    // exclude list never does.

    public function testAnEmptyOnlyListChangesNothing(): void
    {
        // The default every install has, spelled out: passing [] for both must leave the
        // two tiers behaving exactly as they did before only-lists existed.
        $policy = ScanExclusionPolicy::fromLists(['nfo'], [], ['jpg'], [], [], []);

        self::assertTrue($policy->isIgnored('/media/heat.nfo'));
        self::assertFalse($policy->isIgnored('/media/heat.mkv'));
        self::assertTrue($policy->suppressesEnrichment('/media/poster.jpg'));
        self::assertFalse($policy->suppressesEnrichment('/media/heat.mkv'));
    }

    public function testATierAOnlyListAdmitsWhatItListsAndIgnoresEverythingElse(): void
    {
        $policy = ScanExclusionPolicy::fromLists([], [], [], [], ['mkv', 'flac'], []);

        self::assertFalse($policy->isIgnored('/media/heat.mkv'));
        self::assertFalse($policy->isIgnored('/media/track.flac'));
        self::assertTrue($policy->isIgnored('/media/disc.iso'), 'the unanticipated extension is the whole point');
        self::assertTrue($policy->isIgnored('/media/heat.nfo'));
        // Tier B is untouched by a Tier-A only-list.
        self::assertFalse($policy->suppressesEnrichment('/media/disc.iso'));
    }

    public function testATierBOnlyListSuppressesEnrichmentForEverythingElse(): void
    {
        $policy = ScanExclusionPolicy::fromLists([], [], [], [], [], ['mkv']);

        self::assertFalse($policy->suppressesEnrichment('/media/heat.mkv'));
        self::assertTrue($policy->suppressesEnrichment('/media/poster.jpg'));
        // ...and the file is still indexed. That is what makes this tier B.
        self::assertFalse($policy->isIgnored('/media/poster.jpg'));
    }

    public function testAnOnlyListAndAnExcludeListComposeByAnd(): void
    {
        // Listed in both: the exclude list still wins, because "only these" answers which
        // extensions are eligible, not which are exempt.
        $policy = ScanExclusionPolicy::fromLists(['mkv'], [], ['mp4'], [], ['mkv', 'avi'], ['mp4', 'mkv']);

        self::assertTrue($policy->isIgnored('/media/heat.mkv'), 'whitelisted AND blacklisted is still excluded');
        self::assertFalse($policy->isIgnored('/media/heat.avi'));
        self::assertTrue($policy->suppressesEnrichment('/media/heat.mp4'));
        self::assertFalse($policy->suppressesEnrichment('/media/heat.mkv'));
    }

    /**
     * A path glob still applies on top of an only-list. The AND is over all of a tier's
     * rules, not just its two extension lists.
     */
    public function testAnExcludeGlobStillAppliesInsideAnOnlyList(): void
    {
        $policy = ScanExclusionPolicy::fromLists([], ['*/extras/*'], [], [], ['mkv'], []);

        self::assertFalse($policy->isIgnored('/media/Heat/heat.mkv'));
        self::assertTrue($policy->isIgnored('/media/Heat/Extras/deleted.mkv'));
    }

    /**
     * A file with no extension by {@see ScanExclusionPolicy::extensionOf()} is never in
     * an only-list, so a configured only-list leaves all of them out. Deliberate. It is
     * the correct reading of "only index audio and video", and said out loud in the
     * field's hint rather than special-cased here.
     *
     * @param string $path A name whose extension is `''`.
     */
    #[DataProvider('extensionlessNames')]
    public function testAFileWithNoExtensionFallsOutsideAnyOnlyList(string $path): void
    {
        $policy = ScanExclusionPolicy::fromLists([], [], [], [], ['mkv'], ['mkv']);

        self::assertTrue($policy->isIgnored($path));
        self::assertTrue($policy->suppressesEnrichment($path));
    }

    /** @return list<array{0: string}> */
    public static function extensionlessNames(): array
    {
        return [
            ['/media/README'],
            ['/media/.nfo'],
            ['/media/heat.'],
        ];
    }

    public function testAnOnlyListIsNormalizedLikeEveryOtherExtensionList(): void
    {
        // An unfolded entry fails silently and enormously here: `'MKV'` in the set would
        // make the in-memory check exclude every real .mkv while the SQL IN clause matched
        // none of them.
        $policy = ScanExclusionPolicy::fromLists([], [], [], [], ['.MKV', ' Flac '], ['.MKV']);

        self::assertFalse($policy->isIgnored('/media/heat.mkv'));
        self::assertFalse($policy->isIgnored('/media/track.FLAC'));
        self::assertTrue($policy->isIgnored('/media/heat.avi'));
        self::assertSame(['mkv'], $policy->enrichOnlyExtensions());
    }

    public function testAnOnlyListAloneIsEnoughToCountAsAConfiguredRule(): void
    {
        // Every consumer short-circuits on these two, so an only-list that did not report
        // itself would be compiled and then never asked.
        $indexOnly = ScanExclusionPolicy::fromLists([], [], [], [], ['mkv'], []);
        self::assertTrue($indexOnly->hasIgnoreRules());
        self::assertFalse($indexOnly->hasEnrichmentRules());

        $enrichOnly = ScanExclusionPolicy::fromLists([], [], [], [], [], ['mkv']);
        self::assertTrue($enrichOnly->hasEnrichmentRules());
        self::assertFalse($enrichOnly->hasIgnoreRules());
    }

    public function testAnAllDigitOnlyListExtensionStaysAStringOnTheWayToSql(): void
    {
        // Same int-key cast as the exclude list, and the same consequence if it is missed:
        // bound as an integer, `1` never equals the TEXT column, so an IN clause built from
        // it would match nothing and the gap-fill would go silent.
        $policy = ScanExclusionPolicy::fromLists([], [], [], [], [], ['1', '001']);

        self::assertSame(['1', '001'], $policy->enrichOnlyExtensions());
        self::assertFalse($policy->suppressesEnrichment('/media/archive.1'));
        self::assertTrue($policy->suppressesEnrichment('/media/heat.mkv'));
    }

    public function testTheUnconfiguredPolicyHasNoOnlyListEither(): void
    {
        self::assertSame([], ScanExclusionPolicy::none()->enrichOnlyExtensions());
    }

    // Directories

    /**
     * A folder name has no extension, so a Tier-A only-list would call every directory
     * ignored if directories went through {@see ScanExclusionPolicy::isIgnored()}. The one
     * caller that asks about a directory is the watcher, on an inotify `ISDIR` event, and
     * an atomic `mv` of a season folder into the library raises exactly that event and
     * nothing else. No per-file events follow it. Answering "ignored" there loses the
     * whole show.
     *
     * Mutation check: point `WatchDuty` back at `isIgnored()` for an ISDIR line and
     * `WatchDutyTest::testADirectoryEventSurvivesATierAOnlyList` fails.
     */
    public function testADirectoryIsNotJudgedByAnOnlyList(): void
    {
        $policy = ScanExclusionPolicy::fromLists([], [], [], [], ['mkv'], []);

        self::assertTrue($policy->isIgnored('/media/TV/Show/Season 01'), 'the file question says yes...');
        self::assertFalse(
            $policy->isIgnoredDirectory('/media/TV/Show/Season 01'),
            '...and the directory question, which is the one the watcher asks, says no',
        );
    }

    /** Nor by an exclude-extension list. A folder called `Artwork.jpg` is still a folder. */
    public function testADirectoryIsNotJudgedByAnExcludeExtensionListEither(): void
    {
        $policy = ScanExclusionPolicy::fromLists(['jpg'], [], [], [], [], []);

        self::assertFalse($policy->isIgnoredDirectory('/media/Music/Artist/Artwork.jpg'));
    }

    /**
     * The path globs DO apply: they are the only Tier-A rules ever written with a folder in
     * mind, and dropping a watch event inside an excluded tree is exactly what they are for.
     */
    public function testAPathGlobStillExcludesADirectory(): void
    {
        $policy = ScanExclusionPolicy::fromLists([], ['*/extras/*'], [], [], ['mkv'], []);

        self::assertTrue($policy->isIgnoredDirectory('/media/Heat/Extras/Deleted Scenes'));
        self::assertFalse($policy->isIgnoredDirectory('/media/Heat/Season 01'));
    }

    public function testAnInstallWithNoPathRulesNeverCallsADirectoryIgnored(): void
    {
        self::assertFalse(ScanExclusionPolicy::none()->isIgnoredDirectory('/media/Heat'));
    }

    /**
     * A NAS recycle bin or snapshot is ignored with no rule configured, so a row indexed
     * inside one is retired and a watch event on one is dropped.
     */
    public function testASystemFolderIsIgnoredOnEveryInstall(): void
    {
        $policy = ScanExclusionPolicy::none();

        self::assertTrue($policy->isIgnored('/volume1/video/#snapshot/TV/Show/ep.mkv'));
        self::assertTrue($policy->isIgnoredDirectory('/volume1/video/@eaDir'));
        self::assertFalse($policy->isIgnored('/volume1/video/TV/Show/ep.mkv'));
    }
}
