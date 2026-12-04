<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Exclusions;

use App\Config\Config;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LoggerInterface;
use App\Library\Exclusions\AppFolder;
use App\Library\Exclusions\AppFolderPlace;
use App\Library\Exclusions\AppFolderPlaces;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Extensions\ExtensionGroupService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class ScanExclusionPolicyFactoryTest extends TestCase
{
    private Config&Stub $config;
    private ExtensionGroupService&MockObject $groups;
    private LoggerInterface&MockObject $logger;
    private AppFolderPlaces&Stub $places;

    protected function setUp(): void
    {
        $this->config = self::createStub(Config::class);
        $this->groups = $this->createMock(ExtensionGroupService::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->places = self::createStub(AppFolderPlaces::class);
    }

    public function testAnInstallThatConfiguredNothingGetsTheEmptyPolicy(): void
    {
        // All SIX raw strings blank, only-lists included. The short-circuit has to see
        // them too, or a policy would be compiled for an install that configured nothing.
        $this->settings('', '', '', '');
        // The short-circuit that keeps an untouched install free: no group read either.
        $this->groups->expects(self::never())->method('getMergedGroups');

        $policy = $this->factory()->current();

        self::assertFalse($policy->hasIgnoreRules());
        self::assertFalse($policy->hasEnrichmentRules());
    }

    /**
     * A field holding nothing but whitespace is an unconfigured field.
     *
     * The short-circuit trims each of the six raw strings before comparing (`:86`-`:88`),
     * and a settings box someone typed a space into is the ordinary way one ends up
     * blank-but-not-empty. Without the trim that install compiles a policy, and, worse,
     * an only-list of `[]` on the tier-A side, which the policy reads as "index
     * everything" only because the empty list is checked first.
     */
    public function testAFieldHoldingOnlyWhitespaceCountsAsUnconfigured(): void
    {
        $this->settings('  ', "\n", ' ', "\t", '   ', ' ');
        $this->groups->expects(self::never())->method('getMergedGroups');

        $policy = $this->factory()->current();

        self::assertFalse($policy->hasIgnoreRules());
        self::assertFalse($policy->hasEnrichmentRules());
    }

    /**
     * Every usable pattern in a field survives, not just the first.
     *
     * `usablePatterns()` returns the whole list it accumulated; capping it at one
     * (`:169` ArrayOneItem) leaves the second and later globs of a multi-line exclusion
     * box silently inert, and the box is written one pattern per line, so having several
     * is the normal case rather than the corner.
     */
    public function testEveryUsablePatternInAFieldSurvivesNotJustTheFirst(): void
    {
        $this->settings('', "*/.trash/*\n*/extras/*\n*/sample/*", '', '');
        $this->groups->method('getMergedGroups')->willReturn([]);

        $policy = $this->factory()->current();

        self::assertTrue($policy->isIgnored('/media/.trash/old.mkv'));
        self::assertTrue($policy->isIgnored('/media/Heat/Extras/x.mkv'), 'The second pattern applies too.');
        self::assertTrue($policy->isIgnored('/media/Heat/Sample/x.mkv'), 'And the third.');
    }

    public function testEachFieldLandsInItsOwnTier(): void
    {
        $this->settings('nfo', '*/.trash/*', 'jpg', '*/extras/*');
        $this->groups->method('getMergedGroups')->willReturn([]);

        $policy = $this->factory()->current();

        self::assertTrue($policy->isIgnored('/media/heat.nfo'));
        self::assertTrue($policy->isIgnored('/media/.trash/old.mkv'));
        self::assertFalse($policy->suppressesEnrichment('/media/heat.nfo'));

        self::assertTrue($policy->suppressesEnrichment('/media/poster.jpg'));
        self::assertTrue($policy->suppressesEnrichment('/media/Heat/Extras/x.mkv'));
        self::assertFalse($policy->isIgnored('/media/poster.jpg'));
    }

    public function testGroupReferencesResolveThroughTheExtensionGroups(): void
    {
        $this->settings('@text', '', '@image', '');
        $this->groups->method('getMergedGroups')->willReturn([
            'text'  => ['nfo', 'txt'],
            'image' => ['jpg', 'png'],
        ]);

        $policy = $this->factory()->current();

        self::assertTrue($policy->isIgnored('/media/heat.txt'));
        self::assertTrue($policy->suppressesEnrichment('/media/poster.png'));
        self::assertSame(['jpg', 'png'], $policy->noEnrichExtensions());
    }

    public function testAnUnknownGroupIsWarnedAboutRatherThanExcludingNothingQuietly(): void
    {
        $this->settings('@vidoe', '', '', '');
        $this->groups->method('getMergedGroups')->willReturn(['video' => ['mkv']]);

        $this->logger->expects(self::atLeastOnce())
            ->method('warning')
            ->with(self::stringContains('unknown extension group'));

        $policy = $this->factory()->current();

        self::assertFalse($policy->isIgnored('/media/heat.mkv'));
    }

    public function testEachOnlyListLandsInItsOwnTierAndNarrowsIt(): void
    {
        $this->settings('', '', '', '', '@video, srt', 'mkv');
        $this->groups->method('getMergedGroups')->willReturn(['video' => ['mkv', 'mp4']]);

        $policy = $this->factory()->current();

        // Tier A admits the only-list and nothing else.
        self::assertFalse($policy->isIgnored('/media/heat.mkv'));
        self::assertFalse($policy->isIgnored('/media/heat.srt'));
        self::assertTrue($policy->isIgnored('/media/heat.iso'), 'an extension nobody listed is what only a whitelist can catch');

        // Tier B's own only-list is narrower still, and independent of Tier A's.
        self::assertFalse($policy->suppressesEnrichment('/media/heat.mkv'));
        self::assertTrue($policy->suppressesEnrichment('/media/heat.srt'));
        self::assertSame(['mkv'], $policy->enrichOnlyExtensions());
    }

    /**
     *  The degradation direction, and the reason this is the one that gets a test.
     *
     * An unknown group in an EXCLUDE field excludes nothing. Annoying. The same typo in an
     * only-list resolves to an empty only-list, and an empty only-list means "everything".
     * Fail-open is the only acceptable reading: the alternative, treating a group that
     * resolved to nothing as an only-list matching nothing, would hide a user's entire
     * library because they typed `@vidoe`.
     */
    public function testAnOnlyListThatResolvesToNothingIndexesEverythingRatherThanNothing(): void
    {
        $this->settings('', '', '', '', '@vidoe');
        $this->groups->method('getMergedGroups')->willReturn(['video' => ['mkv']]);

        $this->logger->expects(self::atLeastOnce())
            ->method('warning')
            ->with(self::stringContains('unknown extension group'));

        $policy = $this->factory()->current();

        self::assertFalse($policy->isIgnored('/media/heat.mkv'));
        self::assertFalse($policy->isIgnored('/media/heat.iso'), 'a typo must never hide the library');
        self::assertFalse($policy->hasIgnoreRules(), 'the only-list is simply OFF');
    }

    /**
     * The settings page refuses a malformed pattern on save, so one can only arrive here
     * by another route. A hand-edited `app_settings` row, a restored bundle. Whichever it
     * was, a scan that dies mid-library is a far worse outcome than one rule not applying.
     */
    public function testAMalformedPatternIsDroppedWithAWarningAndTheRestStillApply(): void
    {
        $this->settings('', "*/cd[12/*\n*/.trash/*", '', '');
        $this->groups->method('getMergedGroups')->willReturn([]);

        $this->logger->expects(self::atLeastOnce())
            ->method('warning')
            ->with(self::stringContains('unusable pattern'));

        $policy = $this->factory()->current();

        self::assertTrue($policy->isIgnored('/media/.trash/x.mkv'), 'the usable rule beside it still works');
        self::assertFalse($policy->isIgnored('/media/cd1/x.mkv'));
    }

    /**
     * The policy is asked per file, so it must be compiled once, and through the cache
     * namespace a settings save already bumps, so every FrankenPHP worker picks a change
     * up on its next request without invalidation code of its own.
     */
    public function testThePolicyIsBuiltOncePerCacheGeneration(): void
    {
        $this->settings('nfo', '', '', '');
        $this->groups->expects(self::once())->method('getMergedGroups')->willReturn([]);

        $factory = $this->factory();
        $first = $factory->current();
        $second = $factory->current();

        self::assertSame($first, $second);
    }

    public function testItCachesUnderTheNamespaceASettingsSaveInvalidates(): void
    {
        $this->settings('nfo', '', '', '');
        $this->groups->method('getMergedGroups')->willReturn([]);

        $asked = new \ArrayObject();
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(static function (string $ns, string $key, callable $loader) use ($asked): mixed {
            $asked->offsetSet($key, $ns);

            return $loader();
        });

        $factory = new ScanExclusionPolicyFactory($this->config, $this->groups, $cache, $this->logger, $this->places);

        self::assertTrue($factory->current()->isIgnored('/media/heat.nfo'));
        self::assertSame(['scan_exclusion_policy' => CacheNamespace::APP_SETTINGS], $asked->getArrayCopy());
    }

    /** It holds on an install with no exclusion rules, which is most of them. */
    public function testAChosenTrashOrTempFolderInsideALibraryIsLeftOut(): void
    {
        $this->settings('', '', '', '');
        $this->places->method('configured')->willReturn([
            AppFolder::Trash->value => new AppFolderPlace(['/media/Movies/Deleted Files']),
            AppFolder::Temp->value => new AppFolderPlace(['/media/Movies/Work']),
        ]);
        $this->places->method('roots')->willReturn(['/media/Movies']);

        $policy = $this->factory()->current();

        self::assertTrue($policy->isIgnored('/media/Movies/Deleted Files/Heat.mkv'));
        self::assertTrue($policy->isIgnored('/media/Movies/Work/Heat.a1b2c3d4.mkv'));
        self::assertTrue($policy->isIgnoredDirectory('/media/Movies/Work'));
        self::assertFalse($policy->isIgnored('/media/Movies/Heat (1995)/Heat.mkv'));
        self::assertFalse($policy->hasIgnoreRules(), 'the folders of the app are not a rule a person wrote');
    }

    private function settings(
        string $ignoreExtensions,
        string $ignorePatterns,
        string $noEnrichExtensions,
        string $noEnrichPatterns,
        string $indexOnlyExtensions = '',
        string $enrichOnlyExtensions = '',
    ): void {
        $this->config->method('settingString')->willReturnMap([
            ['library.exclude.ignore_extensions', $ignoreExtensions],
            ['library.exclude.ignore_patterns', $ignorePatterns],
            ['library.exclude.no_enrich_extensions', $noEnrichExtensions],
            ['library.exclude.no_enrich_patterns', $noEnrichPatterns],
            ['library.index.only_extensions', $indexOnlyExtensions],
            ['library.enrich.only_extensions', $enrichOnlyExtensions],
        ]);
    }

    /** The rules a save would store: a posted field wins, and an absent one keeps its stored value. */
    public function testIndexRulesOfASaveKeepTheStoredValueOfAnAbsentField(): void
    {
        $this->settings('nfo', '*/Extras/*', 'txt', '');
        $this->groups->method('getMergedGroups')->willReturn([]);

        $policy = $this->factory()->withIndexRules(['library.exclude.ignore_patterns' => "*/Sample/*\n[broken"]);

        self::assertSame(['nfo'], $policy->ignoreExtensions());
        self::assertSame(['*/sample/*'], $policy->ignoreGlobs());
        self::assertSame([], $policy->indexOnlyExtensions());
        self::assertFalse($policy->hasEnrichmentRules());
    }

    /** A factory over a real per-instance VersionedCache stand-in that memoises by key. */
    private function factory(): ScanExclusionPolicyFactory
    {
        $cache = self::createStub(VersionedCache::class);
        $entries = new \ArrayObject();
        $cache->method('get')->willReturnCallback(
            static function (string $namespace, string $key, callable $loader) use ($entries): mixed {
                $full = $namespace . '::' . $key;
                if (!$entries->offsetExists($full)) {
                    $entries->offsetSet($full, $loader());
                }
                return $entries->offsetGet($full);
            },
        );

        return new ScanExclusionPolicyFactory($this->config, $this->groups, $cache, $this->logger, $this->places);
    }
}
