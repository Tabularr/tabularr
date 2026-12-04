<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Support;

use App\Config\SettingsRegistry;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerScopeCost;
use App\MediaServer\Support\MediaServerScopeDispatch;
use PHPUnit\Framework\TestCase;

/**
 * The scoped-pass strategy decision, which both media-server syncs route through.
 *
 * The case that motivated this object is {@see testOneUnresolvedTitleNoLongerPoisonsTheResolvedOnes}:
 * the predecessor rule was all-or-nothing per connection, so a single never-synced title
 * turned the whole connection back into a full library walk. Disabling the fast path
 * precisely on new content.
 */
final class MediaServerScopeDispatchTest extends TestCase
{
    private const array TARGETABLE = ['movie', 'series'];

    /** Library sizes large enough that fetching by id always wins below the ceiling. */
    private const array LARGE_LIBRARIES = ['1' => 1_000_000, '2' => 1_000_000, '4' => 1_000_000, '5' => 1_000_000];

    /** The live Plex library of 3,285 files that a flat 300 ms per item walked from 14 changed titles. */
    private const array SMALL_PLEX_LIBRARY = ['10' => 3_285];

    /**
     * Fixed costs of 300 ms per fetched item and 1.1 ms per walked file, with the given
     * ceiling and library sizes, so the arithmetic of a test does not move with a measurement.
     *
     * @param array<array-key, int> $libraryFiles
     */
    private static function cost(int $maxTargetedItems = SettingsRegistry::MEDIASERVER_MAX_TARGETED_ITEMS, array $libraryFiles = self::LARGE_LIBRARIES): MediaServerScopeCost
    {
        return new MediaServerScopeCost(300_000, 1_100, $maxTargetedItems, static fn(array $ids): array => array_intersect_key($libraryFiles, array_flip($ids)));
    }

    /**
     * A server type's measured costs and the registry's ceiling, with the given library sizes.
     *
     * @param array<array-key, int> $libraryFiles
     */
    private static function measured(string $type, array $libraryFiles): MediaServerScopeCost
    {
        return MediaServerScopeCost::measured(
            MediaServerService::from($type)->scopeCosts(),
            static fn(array $ids): array => array_intersect_key($libraryFiles, array_flip($ids)),
        );
    }

    /**
     * A title with one remote item, or none when `$remoteId` is null.
     *
     * @return array{title: string|null, kind: string|null, title_path: string|null, remote_items: list<array{remote_id: string, library_type: string|null, remote_library_id: string|null}>}
     */
    private static function title(?string $remoteId, ?string $type, ?string $libraryId, ?string $path): array
    {
        return [
            'title'        => null,
            'kind'         => null,
            'title_path'   => $path,
            'remote_items' => $remoteId === null ? [] : [self::item($remoteId, $type, $libraryId)],
        ];
    }

    /**
     * @return array{remote_id: string, library_type: string|null, remote_library_id: string|null}
     */
    private static function item(string $remoteId, ?string $type, ?string $libraryId): array
    {
        return ['remote_id' => $remoteId, 'library_type' => $type, 'remote_library_id' => $libraryId];
    }

    public function testEmptyScopeIsAnInertNoOp(): void
    {
        $dispatch = MediaServerScopeDispatch::decide([], self::TARGETABLE, self::cost(), ['/media/TV']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_NONE, $dispatch->strategy);
        self::assertFalse($dispatch->hasTargeted());
        self::assertFalse($dispatch->hasWalk(), 'nothing in scope must not trigger a walk');
    }

    /**
     * The unresolved titles are the ones never synced for the connection and the ones with an
     * item of a library type that cannot be read by id, and they match the count `decide()`
     * reports.
     */
    public function testTheUnresolvedTitlesAreTheOnesThatCannotBeReadById(): void
    {
        $inScope = [
            7 => self::title('555', 'series', '4', '/media/TV/Show A'),
            8 => self::title(null, null, null, '/media/TV/New Show'),
            9 => self::title('557', 'music', '6', '/media/Music/Album'),
        ];

        $unresolved = MediaServerScopeDispatch::unresolvedTitles($inScope, self::TARGETABLE);

        self::assertSame([8, 9], array_keys($unresolved));
        self::assertSame(2, MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(), ['/media'])->unresolvedCount);
    }

    public function testEveryTitleResolvedTargetsAndWalksNothing(): void
    {
        $inScope = [
            7 => self::title('555', 'series', '4', '/media/TV/Show A'),
            8 => self::title('556', 'movie', '2', '/media/Movies/Film B'),
        ];

        $dispatch = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(), ['/media/TV']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_TARGETED, $dispatch->strategy);
        self::assertSame([7, 8], array_keys($dispatch->targeted));
        self::assertFalse($dispatch->hasWalk(), 'no unresolved title means no walk at all');
    }

    /**
     * The regression this object exists for. One never-synced title flipped the
     * entire connection to a section walk; the other two must still be fetched by id,
     * and the walk must be narrowed to the newcomer's own path rather than the caller's
     * whole scope.
     */
    public function testOneUnresolvedTitleNoLongerPoisonsTheResolvedOnes(): void
    {
        $inScope = [
            7 => self::title('555', 'series', '4', '/media/TV/Show A'),
            8 => self::title('556', 'series', '4', '/media/TV/Show B'),
            9 => self::title(null, null, null, '/media/TV/Brand New Show'),
        ];

        $dispatch = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(), ['/media/TV', '/media/Movies']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_SPLIT, $dispatch->strategy);
        self::assertSame([7, 8], array_keys($dispatch->targeted), 'the already-synced titles are still targeted');
        self::assertSame(['/media/TV/Brand New Show'], $dispatch->fallbackPaths, 'the walk is narrowed to the unresolved title');
        self::assertSame(1, $dispatch->unresolvedCount);
    }

    /**
     * Narrowing must never under-walk. An unresolved title with no canonical path cannot
     * be located, so the walk falls back to the caller's full scope. The resolved titles
     * are still targeted, but nothing is silently excluded.
     */
    public function testAnUnresolvedTitleWithoutAPathWalksTheFullScope(): void
    {
        $inScope = [
            7 => self::title('555', 'series', '4', '/media/TV/Show A'),
            9 => self::title(null, null, null, null),
        ];
        $scope = ['/media/TV', '/media/Movies'];

        $dispatch = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(), $scope);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_SPLIT, $dispatch->strategy);
        self::assertSame($scope, $dispatch->fallbackPaths, 'an unlocatable title must widen the walk, never shrink it');
        self::assertSame([7], array_keys($dispatch->targeted));
    }

    /** A non-targetable library type (music, or a legacy null) is treated as unresolved. */
    public function testMusicAndUnknownTypesAreNotTargetable(): void
    {
        $inScope = [
            7 => self::title('555', 'album', '9', '/media/Music/Artist/Album'),
            8 => self::title('556', null, '4', '/media/TV/Legacy Row'),
        ];

        $dispatch = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(), ['/media']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_WALK, $dispatch->strategy);
        self::assertFalse($dispatch->hasTargeted(), 'a stored remote id alone does not make a title targetable');
        self::assertSame(['/media'], $dispatch->fallbackPaths);
    }

    /**
     * The two causes of an empty resolved set are not interchangeable, and the log has
     * to say which one fired.
     *
     * "never synced" is transient. The next pass clears it. "outside the targetable
     * types" is structural and can never clear: music carries `album`, so a wave-2 music
     * pass reports `resolved=0 unresolved=<every album>` on every scan for the rest of
     * time. The old reason named both and committed to neither, and read as the first it
     * accuses the preceding pass of having written nothing, which is how job 2's
     * post-mortem started out hunting a write-visibility bug that was not there.
     */
    public function testTheReasonSeparatesNeverSyncedFromNonTargetableTypes(): void
    {
        $inScope = [
            7 => self::title('555', 'album', '9', '/media/Music/Artist/Album'),
            8 => self::title('556', 'album', '9', '/media/Music/Artist/Other'),
            9 => self::title(null, null, null, '/media/TV/Brand New Show'),
        ];

        $dispatch = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(), ['/media']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_WALK, $dispatch->strategy);
        self::assertStringContainsString('1 never synced for this connection', $dispatch->reason);
        self::assertStringContainsString('2 of a library type outside [movie, series]', $dispatch->reason);
    }

    /**
     * A title the connection has never synced arrives from the LEFT JOIN with a null
     * `library_type` as well as a null `remote_id`. Classifying on type first would file
     * every never-synced movie under "non-targetable". The exact inversion of the fact
     * the reason exists to carry.
     */
    public function testANeverSyncedTitleIsNotBlamedOnItsNullLibraryType(): void
    {
        $inScope = [
            7 => self::title(null, null, null, '/media/TV/Brand New Show'),
            8 => self::title(null, null, null, '/media/Movies/Brand New Film'),
        ];

        $dispatch = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(), ['/media']);

        self::assertStringContainsString('2 never synced for this connection', $dispatch->reason);
        self::assertStringContainsString('0 of a library type outside', $dispatch->reason);
    }

    public function testResolvedCountAboveTheCeilingFallsBackToTheWalk(): void
    {
        $inScope = [];
        for ($i = 1; $i <= 4; $i++) {
            $inScope[$i] = self::title((string) (500 + $i), 'series', '4', '/media/TV/Show ' . $i);
        }

        $dispatch = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(3), ['/media/TV']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_WALK, $dispatch->strategy);
        self::assertFalse($dispatch->hasTargeted());
        self::assertStringContainsString('exceed the targeted ceiling', $dispatch->reason);
    }

    /** The documented kill-switch: a ceiling of 0 forces the walk for any non-empty set. */
    public function testACeilingOfZeroForcesTheWalkEverywhere(): void
    {
        $inScope = [7 => self::title('555', 'series', '4', '/media/TV/Show A')];

        $dispatch = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(0), ['/media/TV']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_WALK, $dispatch->strategy);
    }

    /** Two unresolved titles under one folder contribute that folder once, not twice. */
    public function testNarrowedPathsAreDeduplicated(): void
    {
        $inScope = [
            7 => self::title('555', 'series', '4', '/media/TV/Show A'),
            8 => self::title(null, null, null, '/media/TV/Show B'),
            9 => self::title(null, null, null, '/media/TV/Show B'),
        ];

        $dispatch = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(), ['/media/TV']);

        self::assertSame(['/media/TV/Show B'], $dispatch->fallbackPaths);
    }

    /** A title in two libraries is targeted with both of its remote items. */
    public function testATitleInTwoLibrariesIsTargetedWithBothItems(): void
    {
        $inScope = [
            7 => ['title' => null, 'kind' => null, 'title_path' => '/media/TV/Documentary', 'remote_items' => [
                self::item('400', 'series', '4'),
                self::item('500', 'series', '5'),
            ]],
        ];

        $dispatch = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(), ['/media/TV']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_TARGETED, $dispatch->strategy);
        self::assertSame(['400', '500'], array_column($dispatch->targeted[7]['remote_items'], 'remote_id'));
        self::assertSame(2, $dispatch->targetedItemCount);
        self::assertStringContainsString('targeted=1 targeted_items=2', $dispatch->describe());
    }

    /**
     * A title whose items are not all targetable walks its own path. Fetching only the
     * targetable item would let the title-scoped sweep treat a partial fetch as complete.
     */
    public function testATitleWithOneUntargetableItemWalksItsPath(): void
    {
        $inScope = [
            7 => self::title('555', 'series', '4', '/media/TV/Show A'),
            8 => ['title' => null, 'kind' => null, 'title_path' => '/media/TV/Mixed', 'remote_items' => [
                self::item('400', 'series', '4'),
                self::item('500', null, '5'),
            ]],
        ];

        $dispatch = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(), ['/media/TV']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_SPLIT, $dispatch->strategy);
        self::assertSame([7], array_keys($dispatch->targeted));
        self::assertSame(['/media/TV/Mixed'], $dispatch->fallbackPaths);
        self::assertStringContainsString('0 never synced', MediaServerScopeDispatch::decide([8 => $inScope[8]], self::TARGETABLE, self::cost(), ['/media/TV'])->reason);
    }

    /** The ceiling counts remote items, so thirty titles in two libraries each exceed a ceiling of 50. */
    public function testTheCeilingCountsRemoteItemsRatherThanTitles(): void
    {
        $inScope = [];
        for ($i = 1; $i <= 30; $i++) {
            $inScope[$i] = ['title' => null, 'kind' => null, 'title_path' => '/media/TV/Show ' . $i, 'remote_items' => [
                self::item((string) (400 + $i), 'series', '4'),
                self::item((string) (500 + $i), 'series', '5'),
            ]];
        }

        $dispatch = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(50), ['/media/TV']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_WALK, $dispatch->strategy);
        self::assertStringContainsString('60 remote items across 30 resolved titles exceed the targeted ceiling of 50', $dispatch->reason);
        self::assertSame(
            MediaServerScopeDispatch::STRATEGY_TARGETED,
            MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(60), ['/media/TV'])->strategy,
            'a ceiling equal to the item count still targets',
        );
    }

    /**
     * The decision has to be readable in a log line. It was previously invisible, which
     * is why a run that walked 102,207 items looked like one that fetched three.
     */
    public function testDescribeCarriesTheStrategyAndTheReason(): void
    {
        $inScope = [
            7 => self::title('555', 'series', '4', '/media/TV/Show A'),
            9 => self::title(null, null, null, '/media/TV/New'),
        ];

        $describe = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(), ['/media/TV'])->describe();

        self::assertStringContainsString('strategy=split', $describe);
        self::assertStringContainsString('in_scope=2', $describe);
        self::assertStringContainsString('resolved=1', $describe);
        self::assertStringContainsString('unresolved=1', $describe);
        self::assertStringContainsString('reason="', $describe);
    }

    /** Empty, unresolved, ceiling-bound, and targeted decisions retain their independent counts. */
    public function testEmptyAndUnresolvedScopesRetainAllCounts(): void
    {
        $empty = MediaServerScopeDispatch::decide([], self::TARGETABLE, self::cost(), ['/media']);
        self::assertSame([0, 0, 0, 0], [$empty->inScopeCount, $empty->resolvedCount, $empty->unresolvedCount, $empty->targetedItemCount]);
        $unresolved = MediaServerScopeDispatch::decide([1 => self::title(null, null, null, '/media/New')], self::TARGETABLE, self::cost(), ['/media']);
        self::assertSame([1, 0, 1, 0], [$unresolved->inScopeCount, $unresolved->resolvedCount, $unresolved->unresolvedCount, $unresolved->targetedItemCount]);
        $targeted = MediaServerScopeDispatch::decide([1 => self::title('100', 'movie', '1', '/media/Known')], self::TARGETABLE, self::cost(), ['/media']);
        self::assertSame(0, $targeted->unresolvedCount);
        $capped = MediaServerScopeDispatch::decide([1 => self::title('100', 'movie', '1', '/media/Known')], self::TARGETABLE, self::cost(0), ['/media']);
        self::assertSame(0, $capped->targetedItemCount);
    }

    /** A narrowed walk covers every unresolved title once and retains a broad fallback for blank paths. */
    public function testSplitScopeTrimsAndDeduplicatesUnresolvedPaths(): void
    {
        $scope = [
            1 => self::title('100', 'movie', '1', '/media/Known'),
            2 => self::title(null, null, null, ' /media/New '),
            3 => self::title(null, null, null, '/media/New'),
        ];
        $split = MediaServerScopeDispatch::decide($scope, self::TARGETABLE, self::cost(), ['/media']);
        self::assertSame(['/media/New'], $split->fallbackPaths);
        $scope[3]['title_path'] = '   ';
        self::assertSame(['/media'], MediaServerScopeDispatch::decide($scope, self::TARGETABLE, self::cost(), ['/media'])->fallbackPaths);
    }

    /**
     * Fifty-three resolved series in one show library of 37,908 files. Fetching them costs
     * about 16 s against about 42 s for the walk, so they are fetched by id.
     */
    public function testFiftyThreeTitlesInALargeLibraryAreFetchedById(): void
    {
        $inScope = self::seriesInLibrary(53, '4');

        $dispatch = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(libraryFiles: ['4' => 37_908]), ['/media/TV']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_TARGETED, $dispatch->strategy);
        self::assertCount(53, $dispatch->targeted);
        self::assertSame(15_900, $dispatch->targetedEstimateMs);
        self::assertSame(41_998, $dispatch->walkEstimateMs);
        self::assertStringContainsString('targeted_estimate_ms=15,900 walk_estimate_ms=41,998', $dispatch->describe());
    }

    /** The same titles in a library of 1,000 files cost more to fetch than the walk, so it walks. */
    public function testTitlesInASmallLibraryWalkWhenTheWalkIsCheaper(): void
    {
        $inScope = self::seriesInLibrary(53, '4');

        $dispatch = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(libraryFiles: ['4' => 1_000]), ['/media/TV']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_WALK, $dispatch->strategy);
        self::assertSame(['/media/TV'], $dispatch->fallbackPaths);
        self::assertFalse($dispatch->hasTargeted());
        self::assertStringContainsString('fetching 53 remote items by ID costs more than walking the 1,000 files of their 1 library', $dispatch->reason);
    }

    /** The walk estimate sums every library the resolved items live in, and only those. */
    public function testTheWalkEstimateSumsTheItemsLibraries(): void
    {
        $asked = [];
        $cost = new MediaServerScopeCost(300_000, 1_100, 2_000, static function (array $ids) use (&$asked): array {
            $asked = $ids;
            return ['4' => 500, '5' => 600, '9' => 1_000_000];
        });
        $inScope = self::seriesInLibrary(2, '4') + [10 => self::title('900', 'movie', '5', '/media/Movies/Film')];

        $dispatch = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, $cost, ['/media']);

        self::assertSame(['4', '5'], $asked);
        self::assertSame(MediaServerScopeDispatch::STRATEGY_TARGETED, $dispatch->strategy);
        self::assertSame(900, $dispatch->targetedEstimateMs);
    }

    /** A scope past the ceiling walks even when the walk is estimated far dearer, and asks no size. */
    public function testTheCeilingHoldsWhateverTheWalkCosts(): void
    {
        $asked = false;
        $cost = new MediaServerScopeCost(1, 1_000_000, 2_000, static function () use (&$asked): array {
            $asked = true;
            return ['4' => 1_000_000];
        });

        $dispatch = MediaServerScopeDispatch::decide(self::seriesInLibrary(2_001, '4'), self::TARGETABLE, $cost, ['/media/TV']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_WALK, $dispatch->strategy);
        self::assertStringContainsString('2,001 remote items across 2,001 resolved titles exceed the targeted ceiling of 2,000', $dispatch->reason);
        self::assertFalse($asked, 'the ceiling decides before any library size is read');
    }

    /** With no library size known the walk cannot be priced, so the fetch below the ceiling stands. */
    public function testUnknownLibrarySizesKeepTheFetch(): void
    {
        $dispatch = MediaServerScopeDispatch::decide(self::seriesInLibrary(3, '4'), self::TARGETABLE, self::cost(libraryFiles: []), ['/media/TV']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_TARGETED, $dispatch->strategy);
        self::assertNull($dispatch->walkEstimateMs);
        self::assertStringContainsString('walk_estimate_ms=unknown', $dispatch->describe());
    }

    /** An estimate tie walks, because fetching is chosen only when it is cheaper. */
    public function testAnEstimateTieWalks(): void
    {
        $cost = new MediaServerScopeCost(1_000, 1_000, 2_000, static fn(): array => ['4' => 3]);

        $dispatch = MediaServerScopeDispatch::decide(self::seriesInLibrary(4, '4'), self::TARGETABLE, $cost, ['/media/TV']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_WALK, $dispatch->strategy);
        self::assertSame([4, 4], [$dispatch->targetedEstimateMs, $dispatch->walkEstimateMs]);
    }

    /**
     * Opening a library costs at least one fetched item, so one title in a library of two
     * files is fetched by id rather than walked.
     */
    public function testEachWalkedLibraryCostsAtLeastOneFetchedItem(): void
    {
        $dispatch = MediaServerScopeDispatch::decide(self::seriesInLibrary(1, '4'), self::TARGETABLE, self::cost(libraryFiles: ['4' => 2]), ['/media/TV']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_TARGETED, $dispatch->strategy);
        self::assertSame([300, 302], [$dispatch->targetedEstimateMs, $dispatch->walkEstimateMs]);
    }

    /**
     * Twenty changed titles in a small Plex library are fetched by id at Plex's measured cost.
     * The flat 300 ms per item that covered the slowest server walked the same scope.
     */
    public function testASmallPlexLibraryFetchesTwentyChangedTitles(): void
    {
        $inScope = self::seriesInLibrary(20, '10');

        $plex = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::measured('plex', self::SMALL_PLEX_LIBRARY), ['/media/TV']);
        $flat = MediaServerScopeDispatch::decide($inScope, self::TARGETABLE, self::cost(libraryFiles: self::SMALL_PLEX_LIBRARY), ['/media/TV']);

        self::assertSame(MediaServerScopeDispatch::STRATEGY_TARGETED, $plex->strategy);
        self::assertCount(20, $plex->targeted);
        self::assertSame([3_500, 3_788], [$plex->targetedEstimateMs, $plex->walkEstimateMs]);
        self::assertSame(MediaServerScopeDispatch::STRATEGY_WALK, $flat->strategy);
    }

    /**
     * Each server type breaks even at its own count. In the same 3,285-file library Plex walks
     * at 22 titles. Jellyfin fetches up to 33, because its walk costs 3.5 times Plex's per file.
     */
    public function testJellyfinBreaksEvenAtADifferentCountThanPlex(): void
    {
        $strategy = static fn(string $type, int $titles): string => MediaServerScopeDispatch::decide(
            self::seriesInLibrary($titles, '10'),
            self::TARGETABLE,
            self::measured($type, self::SMALL_PLEX_LIBRARY),
            ['/media/TV'],
        )->strategy;

        self::assertSame(
            [MediaServerScopeDispatch::STRATEGY_TARGETED, MediaServerScopeDispatch::STRATEGY_WALK],
            [$strategy('plex', 21), $strategy('plex', 22)],
        );
        self::assertSame(
            [MediaServerScopeDispatch::STRATEGY_TARGETED, MediaServerScopeDispatch::STRATEGY_WALK],
            [$strategy('jellyfin', 33), $strategy('jellyfin', 34)],
        );
        self::assertNotEquals(MediaServerService::from('plex')->scopeCosts(), MediaServerService::from('jellyfin')->scopeCosts());
    }

    /** The measured costs keep the registry's ceiling, so 2,001 items walk on every server type. */
    public function testTheCeilingHoldsAtEachServersMeasuredCost(): void
    {
        foreach (['plex', 'jellyfin', 'emby'] as $type) {
            $atCeiling = MediaServerScopeDispatch::decide(self::seriesInLibrary(SettingsRegistry::MEDIASERVER_MAX_TARGETED_ITEMS, '4'), self::TARGETABLE, self::measured($type, self::LARGE_LIBRARIES), ['/media/TV']);
            $past = MediaServerScopeDispatch::decide(self::seriesInLibrary(SettingsRegistry::MEDIASERVER_MAX_TARGETED_ITEMS + 1, '4'), self::TARGETABLE, self::measured($type, self::LARGE_LIBRARIES), ['/media/TV']);

            self::assertSame(MediaServerScopeDispatch::STRATEGY_TARGETED, $atCeiling->strategy, $type);
            self::assertSame(MediaServerScopeDispatch::STRATEGY_WALK, $past->strategy, $type);
            self::assertStringContainsString('exceed the targeted ceiling of 2,000', $past->reason, $type);
        }
    }

    /**
     * Resolved series titles, one remote item each, in the given library.
     *
     * @return array<int, array{title: string|null, kind: string|null, title_path: string|null, remote_items: list<array{remote_id: string, library_type: string|null, remote_library_id: string|null}>}>
     */
    private static function seriesInLibrary(int $count, string $libraryId): array
    {
        $inScope = [];
        for ($i = 1; $i <= $count; $i++) {
            $inScope[$i] = self::title((string) (10_000 + $i), 'series', $libraryId, '/media/TV/Show ' . $i);
        }

        return $inScope;
    }
}
