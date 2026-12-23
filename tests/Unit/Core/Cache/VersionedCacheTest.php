<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Cache;

use App\Config\SettingsRegistry;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class VersionedCacheTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;

    /** Directory holding {@see $epochPath}; owned by this test so the atomic write can rename. */
    private string $epochDir;

    /** Epoch file for the cache under test; written only by tests that swap the database. */
    private string $epochPath;

    protected function setUp(): void
    {
        // A directory of our own rather than sys_get_temp_dir() itself: DatabaseEpoch
        // writes a sibling temp file and renames it into place, and on a Windows host
        // C:\Windows\Temp refuses the rename with "Access is denied" even though it
        // allows the write.
        $this->epochDir = $this->createTemporaryDirectory('versioned-cache-epoch');
        $this->epochPath = $this->epochDir . '/database-epoch';
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('PRAGMA journal_mode=WAL');
        // Mirrors CacheSchema::ensure()'s cache_versions DDL. The store
        // CacheVersionRepository reads and writes.
        $this->db->exec('CREATE TABLE IF NOT EXISTS cache_versions (
            namespace  TEXT PRIMARY KEY,
            version    INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
    }

    private function createVersionRepo(): CacheVersionRepository
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        $logger = self::createStub(LoggerInterface::class);

        return new CacheVersionRepository($libraryDb, $logger, new SqliteRunnerFactory());
    }

    private function createCache(?CacheVersionRepository $repo = null): VersionedCache
    {
        $logger = self::createStub(LoggerInterface::class);
        // A path with no file on it is the honest default: it is what every installation
        // that has never restored a backup reads, and DatabaseEpoch answers '' for it.
        return new VersionedCache($repo ?? $this->createVersionRepo(), $logger, new DatabaseEpoch($this->epochPath));
    }

    //  get() memoizes loader

    public function testLoaderInvokedExactlyOnceAcrossRepeatedGetInOneRequest(): void
    {
        $cache = $this->createCache();
        $callCount = 0;

        $a = $cache->get('test_ns', 'key', static function () use (&$callCount): string {
            $callCount++;
            return 'loaded';
        });
        $b = $cache->get('test_ns', 'key', static function () use (&$callCount): string {
            $callCount++;
            return 'loaded';
        });

        self::assertSame('loaded', $a);
        self::assertSame('loaded', $b);
        self::assertSame(1, $callCount);
    }

    //  Self-write coherence (pitfall #4)

    public function testAfterBumpNextGetReInvokesLoader(): void
    {
        $cache = $this->createCache();
        $callCount = 0;

        $loader = static function () use (&$callCount): string {
            $callCount++;
            return 'v' . $callCount;
        };

        $a = $cache->get('test_ns', 'key', $loader);
        self::assertSame('v1', $a);
        self::assertSame(1, $callCount);

        // Bump invalidates the namespace. Next get() must reload.
        $bumpResult = $cache->bump('test_ns');
        self::assertTrue($bumpResult->isSuccess());

        $b = $cache->get('test_ns', 'key', $loader);
        self::assertSame('v2', $b);
        self::assertSame(2, $callCount);
    }

    //  Cross-worker regression (pitfall #2, #4)

    public function testCrossWorkerStaleDataFixedByBeginRequest(): void
    {
        // Simulate two workers sharing one DB (one CacheVersionRepository).
        $repo = $this->createVersionRepo();
        $cacheA = $this->createCache($repo);   // Worker A
        $cacheB = $this->createCache($repo);   // Worker B

        // Worker A loads data and caches it.
        $a1 = $cacheA->get('test_ns', 'key', fn(): string => 'first');
        self::assertSame('first', $a1);

        // Worker B bumps the version (simulates a config write by B).
        self::assertTrue($cacheB->bump('test_ns')->isSuccess());

        // Worker A still returns stale data because beginRequest() has not been called.
        $a2 = $cacheA->get('test_ns', 'key', fn(): string => 'STALE');
        self::assertSame('first', $a2);

        // Worker A begins a new request. This should cause a reload.
        $cacheA->beginRequest();
        $a3 = $cacheA->get('test_ns', 'key', fn(): string => 'fresh');

        self::assertSame('fresh', $a3);
    }

    //  Namespace isolation

    public function testBumpingNamespaceADoesNotInvalidateNamespaceB(): void
    {
        $cache = $this->createCache();

        $loaderA = static fn(): string => 'a-loaded';
        $loaderB = static fn(): string => 'b-loaded';

        $cache->get('ns_a', 'key', $loaderA);
        $cache->get('ns_b', 'key', $loaderB);

        // Bump ns_a only.
        self::assertTrue($cache->bump('ns_a')->isSuccess());

        // ns_b entry should still be fresh (loader not called again).
        $callCount = 0;
        $b = $cache->get('ns_b', 'key', static function () use (&$callCount): string {
            $callCount++;
            return 'reloaded';
        });
        self::assertSame('b-loaded', $b);
        self::assertSame(0, $callCount);
    }

    //  TTL expiry (CacheNamespace::ttlSeconds)

    /**
     * `field_population` is the one namespace that expires by age. It replaced a write-side
     * bump fired once per committed row, which drove that counter past 2.1M on a 700k-file
     * library and, because any background write invalidated everything, meant the cache
     * seldom lived long enough to spare anyone the multi-second recompute it exists for.
     */
    public function testATtlNamespaceIsServedFromCacheUntilItsTtlElapses(): void
    {
        $cache = $this->createClockDrivenCache();
        $loads = 0;
        $loader = static function () use (&$loads): string {
            $loads++;
            return 'v' . $loads;
        };

        self::assertSame('v1', $cache->get('field_population', 'k', $loader));

        // One second short of the TTL: still the cached value, no reload.
        $cache->seconds = SettingsRegistry::FIELD_POPULATION_CACHE_TTL_SECONDS - 1.0;
        self::assertSame('v1', $cache->get('field_population', 'k', $loader));
        self::assertSame(1, $loads);

        // Past it: recomputed.
        $cache->seconds = SettingsRegistry::FIELD_POPULATION_CACHE_TTL_SECONDS + 1.0;
        self::assertSame('v2', $cache->get('field_population', 'k', $loader));
        self::assertSame(2, $loads);
    }

    /** Every other namespace is bump-invalidated and must never expire on its own. */
    public function testANamespaceWithoutATtlNeverAgesOut(): void
    {
        $cache = $this->createClockDrivenCache();
        $loads = 0;
        $loader = static function () use (&$loads): string {
            $loads++;
            return 'v' . $loads;
        };

        self::assertSame('v1', $cache->get('style_presets', 'k', $loader));
        $cache->seconds = 86400.0 * 365;
        self::assertSame('v1', $cache->get('style_presets', 'k', $loader), 'a bump-invalidated namespace has no expiry');
        self::assertSame(1, $loads);
    }

    /**
     * The TTL is a backstop, not a replacement for invalidation: a completed unscoped
     * library scan still bumps `field_population`, and that must take effect at once
     * rather than waiting out the hour.
     */
    public function testABumpStillInvalidatesATtlNamespaceImmediately(): void
    {
        $cache = $this->createClockDrivenCache();
        $loads = 0;
        $loader = static function () use (&$loads): string {
            $loads++;
            return 'v' . $loads;
        };

        self::assertSame('v1', $cache->get('field_population', 'k', $loader));
        $cache->bump('field_population')->log(new ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertSame('v2', $cache->get('field_population', 'k', $loader), 'a bump beats a still-valid TTL');
    }

    public function testOnlyFieldPopulationDeclaresATtl(): void
    {
        self::assertSame(
            SettingsRegistry::FIELD_POPULATION_CACHE_TTL_SECONDS,
            CacheNamespace::ttlSeconds(CacheNamespace::FIELD_POPULATION),
        );

        foreach ([
            CacheNamespace::APP_SETTINGS,
            CacheNamespace::CONFIG_GLOBAL,
            CacheNamespace::STYLE_PRESETS,
            CacheNamespace::LIBRARY_PATHS,
            CacheNamespace::EXTENSION_GROUPS,
        ] as $namespace) {
            self::assertNull(
                CacheNamespace::ttlSeconds($namespace),
                $namespace . ' must stay bump-invalidated — its staleness is user-visible.',
            );
        }
    }

    //  $shouldStore

    /**
     * Without this, a transient failure cached under a TTL is pinned for the whole hour.
     * there is no longer a write-side bump to evict it. The value is still RETURNED, only
     * not stored.
     */
    public function testADeclinedValueIsReturnedButNotStored(): void
    {
        $cache = $this->createCache();
        $loads = 0;
        $loader = static function () use (&$loads): string {
            $loads++;
            return $loads === 1 ? 'transient-failure' : 'good';
        };
        $shouldStore = static fn(string $value): bool => $value !== 'transient-failure';

        self::assertSame('transient-failure', $cache->get('field_population', 'k', $loader, $shouldStore));
        self::assertSame('good', $cache->get('field_population', 'k', $loader, $shouldStore), 'the declined value was not cached');
        self::assertSame('good', $cache->get('field_population', 'k', $loader, $shouldStore), 'the accepted value was');
        self::assertSame(2, $loads);
    }

    /** A decline must also drop an entry already held under that key, never leave the old one. */
    public function testADeclinedValueEvictsAPreviouslyStoredEntry(): void
    {
        $cache = $this->createClockDrivenCache();
        $accept = static fn(string $value): bool => $value !== 'bad';

        self::assertSame('first', $cache->get('field_population', 'k', static fn(): string => 'first', $accept));

        // Age the entry out so the next get() re-runs the loader, which now fails.
        $cache->seconds = SettingsRegistry::FIELD_POPULATION_CACHE_TTL_SECONDS + 1.0;
        self::assertSame('bad', $cache->get('field_population', 'k', static fn(): string => 'bad', $accept));

        // The stale 'first' must be gone, not resurrected.
        self::assertSame('third', $cache->get('field_population', 'k', static fn(): string => 'third', $accept));
    }

    private function createClockDrivenCache(): ClockDrivenVersionedCache
    {
        return new ClockDrivenVersionedCache(
            $this->createVersionRepo(),
            self::createStub(LoggerInterface::class),
            new DatabaseEpoch($this->epochPath),
        );
    }

    //  A restored database invalidates every entry

    /**
     * The counters cannot express "this database is a different file". A restore brings
     * its own `cache_versions` rows, and they can land on the same numbers the memoised
     * entries were stored under. So a version comparison alone happily serves a value
     * loaded from a database that no longer exists.
     */
    public function testEveryEntryIsDroppedWhenTheDatabaseFileIsReplaced(): void
    {
        $cache = $this->createCache();
        $cache->beginRequest();

        $calls = 0;
        $loader = static function () use (&$calls): string {
            $calls++;
            return 'loaded';
        };

        $cache->get('test_ns', 'key', $loader);
        $cache->beginRequest();
        $cache->get('test_ns', 'key', $loader);
        self::assertSame(1, $calls, 'A plain new request must keep serving from the cache.');

        self::assertTrue((new DatabaseEpoch($this->epochPath))->bump()->isSuccess());
        $cache->beginRequest();
        $cache->get('test_ns', 'key', $loader);

        self::assertSame(2, $calls, 'The entry survived a restore, so it came from a database that is gone.');
    }

    //  An entry several namespaces and a state shape

    public function testAnEntryOfSeveralNamespacesIsLoadedAgainOnceAnyOfThemOrItsStateChanges(): void
    {
        $cache = $this->createCache();
        $otherWorker = $this->createCache();
        $calls = 0;
        $read = static function (string $state) use ($cache, &$calls): void {
            $cache->beginRequest();
            $cache->getWhileUnchanged(['first_ns', 'second_ns'], 'key', $state, static function () use (&$calls): string {
                $calls++;

                return 'loaded';
            });
        };

        $read('here');
        $read('here');
        self::assertSame(1, $calls, 'Nothing changed, so the entry stands.');

        self::assertTrue($otherWorker->bump('first_ns')->isSuccess());
        $read('here');
        self::assertSame(2, $calls, 'Another worker bumped the first namespace.');

        self::assertTrue($otherWorker->bump('second_ns')->isSuccess());
        $read('here');
        self::assertSame(3, $calls, 'Another worker bumped the second namespace.');

        self::assertTrue($otherWorker->bump('third_ns')->isSuccess());
        $read('here');
        self::assertSame(3, $calls, 'A namespace the entry does not name drops nothing.');

        $read('gone');
        self::assertSame(4, $calls, 'The state changed.');
        $read('here');
        self::assertSame(5, $calls, 'One entry is held per key, so the older state was let go.');
    }

    public function testARestoreDropsAnEntryOfSeveralNamespacesToo(): void
    {
        $cache = $this->createCache();
        $calls = 0;
        $read = static function () use ($cache, &$calls): void {
            $cache->beginRequest();
            $cache->getWhileUnchanged(['first_ns'], 'key', '', static function () use (&$calls): string {
                $calls++;

                return 'loaded';
            });
        };
        $read();
        $read();
        self::assertSame(1, $calls);

        self::assertTrue((new DatabaseEpoch($this->epochPath))->bump()->isSuccess());
        $read();

        self::assertSame(2, $calls);
    }

    /**
     * Only a *change* purges. Reading the same token on every boundary must not throw the
     * cache away. This runs on every request and every worker-loop iteration, and a purge
     * there would quietly turn the cache off.
     */
    public function testAnUnchangedEpochKeepsTheCache(): void
    {
        self::assertTrue((new DatabaseEpoch($this->epochPath))->bump()->isSuccess());

        $cache = $this->createCache();
        $calls = 0;
        $loader = static function () use (&$calls): string {
            $calls++;
            return 'loaded';
        };

        $cache->beginRequest();
        $cache->get('test_ns', 'key', $loader);
        for ($i = 0; $i < 5; $i++) {
            $cache->beginRequest();
            $cache->get('test_ns', 'key', $loader);
        }

        self::assertSame(1, $calls);
    }

    protected function tearDown(): void
    {

        parent::tearDown();
    }
}

/**
 * {@see VersionedCache} with a hand-driven clock so TTL expiry is testable without
 * sleeping out a real hour. `now()` is `protected` on the parent for exactly this, and
 * nothing else overrides it. Every other behavior here is the real implementation.
 */
final class ClockDrivenVersionedCache extends VersionedCache
{
    public float $seconds = 0.0;

    protected function now(): float
    {
        return $this->seconds;
    }
}
