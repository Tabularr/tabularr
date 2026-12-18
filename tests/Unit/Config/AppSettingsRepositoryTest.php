<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\AppSettingsRepository;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use SQLite3;

#[AllowMockObjectsWithoutExpectations]
final class AppSettingsRepositoryTest extends TestCase
{
    /**
     * A plain settings key for the no-op guard tests. Deliberately not a
     * `media_table.*` one. Those are owned by MediaControlRegistry and hardcoding
     * one here trips MediaTableStateMustUseRegistryRule. The guard is key-agnostic,
     * so the real motivating caller (rememberedState) is named in the docblocks instead.
     */
    private const string KEY = 'ui.default_sort_field';

    private SqliteConnection $db;
    private VersionedCache&MockObject $versionedCache;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(
            "CREATE TABLE app_settings (
                setting_key   TEXT PRIMARY KEY,
                setting_value TEXT    NOT NULL DEFAULT '',
                deleted_at    TEXT,
                created_at    TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at    TEXT    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );

        $this->versionedCache = $this->createMock(VersionedCache::class);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testUpsertRawSavesAndBumpsAppSettings(): void
    {
        $this->versionedCache->expects($this->once())
            ->method('bump')
            ->with(CacheNamespace::APP_SETTINGS)
            ->willReturn(Result::successWithInt(1));

        $repo = $this->createRepository();

        self::assertTrue($repo->upsertRaw('general.timezone', 'Europe/Berlin')->isSuccess());

        $all = $repo->getAll();
        self::assertTrue($all->isSuccess());
        /** @var array<string, mixed> $settings */
        $settings = $all->getValue();
        self::assertSame('Europe/Berlin', $settings['general.timezone'] ?? null);
    }

    public function testUpsertJsonBumpsAppSettings(): void
    {
        // upsertJson delegates to upsertRaw (one bump) and bumps again itself, so the
        // shared success path invalidates APP_SETTINGS twice. Both are recorded here.
        $this->versionedCache->expects($this->exactly(2))
            ->method('bump')
            ->with(CacheNamespace::APP_SETTINGS)
            ->willReturn(Result::successWithInt(1));

        $repo = $this->createRepository();

        self::assertTrue($repo->upsertJson('ui.some_map', ['a' => 1])->isSuccess());
    }

    // no-op guard

    /**
     * Re-saving an identical value must not write and must not bump.
     *
     * The bump is the expensive half: it invalidates APP_SETTINGS for *every*
     * FrankenPHP worker, so each re-reads all ~99 settings on its next request.
     * `MediaTableController::rememberedState()` re-saves its six persistent controls
     * on every page load regardless of whether anything changed, so this guard is the
     * difference between 6 writes + 6 bumps + 2 full settings reloads per page load
     * and nothing at all.
     */
    public function testReSavingAnIdenticalValueNeitherWritesNorBumps(): void
    {
        $this->versionedCache->expects($this->once())
            ->method('bump')
            ->willReturn(Result::successWithInt(1));

        $repo = $this->createRepository();
        $this->seed($repo, self::KEY, 'folder');
        $writtenAt = $this->updatedAtFor(self::KEY);

        $changed = $this->didWrite($repo->upsertRaw(self::KEY, 'folder'));

        self::assertFalse($changed, 'A no-op upsert reports that nothing changed.');
        self::assertSame($writtenAt, $this->updatedAtFor(self::KEY), 'updated_at must not be touched.');
    }

    public function testAChangedValueStillWritesAndBumps(): void
    {
        $this->versionedCache->expects($this->exactly(2))
            ->method('bump')
            ->willReturn(Result::successWithInt(1));

        $repo = $this->createRepository();
        $this->seed($repo, self::KEY, 'folder');

        self::assertTrue($this->didWrite($repo->upsertRaw(self::KEY, 'flat')));
        self::assertSame('flat', $this->storedValueFor(self::KEY));
    }

    /**
     * Metadata arguments do not change a value whose bytes already match.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function metadataChangeProvider(): array
    {
        return [
            'value_type changed' => ['7', 'int', 'ui'],
            'category changed'   => ['7', 'string', 'tasks'],
        ];
    }

    #[DataProvider('metadataChangeProvider')]
    public function testMetadataArgumentsDoNotWriteWhenValueMatches(string $value, string $valueType, string $category): void
    {
        $this->versionedCache->expects($this->once())
            ->method('bump')
            ->willReturn(Result::successWithInt(1));

        $repo = $this->createRepository();
        $this->seed($repo, 'ui.rows', '7');

        self::assertFalse($this->didWrite($repo->upsertRaw('ui.rows', $value)));
    }

    /**
     * The registry owns descriptions, so a nullable caller description cannot cause a write.
     */
    public function testANullDescriptionDoesNotDefeatTheGuard(): void
    {
        $this->versionedCache->expects($this->once())
            ->method('bump')
            ->willReturn(Result::successWithInt(1));

        $repo = $this->createRepository();
        $this->seed($repo, 'ui.rows', '7', 'string', 'ui', 'Rows per page.');

        self::assertFalse($this->didWrite($repo->upsertRaw('ui.rows', '7')));
    }

    public function testAChangedDescriptionDoesNotWriteWhenValueMatches(): void
    {
        $this->versionedCache->expects($this->once())
            ->method('bump')
            ->willReturn(Result::successWithInt(1));

        $repo = $this->createRepository();
        $this->seed($repo, 'ui.rows', '7', 'string', 'ui', 'Rows per page.');

        self::assertFalse($this->didWrite($repo->upsertRaw('ui.rows', '7')));
    }

    /** A soft-deleted row must be revived, never mistaken for "already current". */
    public function testASoftDeletedRowIsRewrittenEvenWhenTheValueMatches(): void
    {
        $this->versionedCache->expects($this->exactly(2))
            ->method('bump')
            ->willReturn(Result::successWithInt(1));

        $repo = $this->createRepository();
        $this->seed($repo, 'ui.rows', '7');
        $this->db->exec("UPDATE app_settings SET deleted_at = CURRENT_TIMESTAMP WHERE setting_key = 'ui.rows'");

        self::assertTrue($this->didWrite($repo->upsertRaw('ui.rows', '7')));
        self::assertSame('7', $this->storedValueFor('ui.rows'));
    }

    /** upsertJson's own extra bump is gated too, or JSON settings would bypass the guard. */
    public function testReSavingIdenticalJsonNeitherWritesNorBumps(): void
    {
        $this->versionedCache->expects($this->exactly(2))
            ->method('bump')
            ->willReturn(Result::successWithInt(1));

        $repo = $this->createRepository();
        self::assertTrue($repo->upsertJson('ui.some_map', ['a' => 1])->isSuccess());

        self::assertFalse($this->didWrite($repo->upsertJson('ui.some_map', ['a' => 1])));
    }

    /** Settings written together bring a retired row back, keep every other row, and invalidate once. */
    public function testSettingsWrittenTogetherAreReadTogetherByTheirTypes(): void
    {
        $this->versionedCache->expects($this->exactly(2))
            ->method('bump')
            ->with(CacheNamespace::APP_SETTINGS)
            ->willReturn(Result::successWithInt(1));
        $repo = $this->createRepository();
        $this->seed($repo, 'one_store.kept_aside_live_total', '5');
        $this->db->exec("UPDATE app_settings SET deleted_at = CURRENT_TIMESTAMP");
        self::assertSame([], $repo->getByKeys(['one_store.kept_aside_live_total'])->getValue());

        self::assertTrue($repo->upsertTogether(['one_store.kept_aside_affected' => '7', 'one_store.kept_aside_live_total' => '9', 'one_store.kept_aside_at' => 'now'])->isSuccess());

        $read = $repo->getByKeys(['one_store.kept_aside_affected', 'one_store.kept_aside_live_total', 'not-stored'])->getValue();
        ksort($read);
        self::assertSame(['one_store.kept_aside_affected' => 7, 'one_store.kept_aside_live_total' => 9], $read);
        self::assertSame('now', $this->storedValueFor('one_store.kept_aside_at'));
    }

    /** A value that is not text a JSON document can hold is refused rather than saved as nothing. */
    public function testSettingsThatCannotBeEncodedTogetherAreRefused(): void
    {
        $this->versionedCache->expects($this->never())->method('bump');

        self::assertTrue($this->createRepository()->upsertTogether(['ui.rows' => "\xe9"])->isFailure());
    }

    public function testSoftDeleteKeysRetiresOnlyNamedLiveSettingsAndBumpsOnce(): void
    {
        $this->versionedCache->expects($this->exactly(3))
            ->method('bump')
            ->with(CacheNamespace::APP_SETTINGS)
            ->willReturn(Result::successWithInt(1));

        $repo = $this->createRepository();
        $this->seed($repo, 'obsolete.preference', 'old');
        $this->seed($repo, 'ui.rows', '7');

        $result = $repo->softDeleteKeys(['obsolete.preference', 'not-stored']);

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue());
        $all = $repo->getAll();
        self::assertTrue($all->isSuccess());
        self::assertSame(['ui.rows' => '7'], $all->getValue());
    }

    /** Writes a starting value, asserting it landed so the seeding Result is consumed. */
    private function seed(
        AppSettingsRepository $repo,
        string $key,
        string $value,
        string $valueType = 'string',
        string $category = 'ui',
        ?string $description = null,
    ): void {
        self::assertTrue($repo->upsertRaw($key, $value)->isSuccess());
    }

    /**
     * Asserts the upsert succeeded and returns whether it actually wrote.
     *
     * @param Result<bool> $result
     */
    private function didWrite(Result $result): bool
    {
        self::assertTrue($result->isSuccess());

        return $result->getValue() === true;
    }

    // claimUntil(): the cross-worker mutex

    /**
     *  Of two callers arriving on an unclaimed key, exactly one wins.
     *
     * This is the whole reason the method exists. A caller that read the key and then acted on it
     * would let every FrankenPHP worker that boots in the same millisecond read "not claimed" and
     * act at once, as the start that applies a restore's settings would, see
     * {@see \App\Backup\RestoredSettings::applyIfWaiting()}. Only a single statement settles that.
     */
    public function testOnlyOneOfTwoSimultaneousClaimsWins(): void
    {
        $this->versionedCache->method('bump')->willReturn(Result::successWithInt(1));
        $repo = $this->createRepository();

        $first = $repo->claimUntil('restore.waiting_settings_claim', 120);
        $second = $repo->claimUntil('restore.waiting_settings_claim', 120);

        self::assertTrue($first->isSuccess());
        self::assertTrue($second->isSuccess());
        self::assertTrue($first->getValue(), 'The first caller must take the claim.');
        self::assertFalse($second->getValue(), 'The second caller must be turned away while the claim is held.');
    }

    /** Two workers that read version A may race, but only one may claim version B. */
    public function testOnlyOneVersionCompareAndSetWinsAndLaterVersionsCanBeClaimed(): void
    {
        $this->versionedCache->method('bump')->willReturn(Result::successWithInt(1));
        $repo = $this->createRepository();
        self::assertTrue($repo->compareAndSetString('app.last_seen_version', '', 'A')->getValue());

        // Simulates two startup workers that both completed their read before either
        // attempted the write.
        $firstWorker = $repo->compareAndSetString('app.last_seen_version', 'A', 'B');
        $secondWorker = $repo->compareAndSetString('app.last_seen_version', 'A', 'B');

        self::assertTrue($firstWorker->isSuccess());
        self::assertTrue($secondWorker->isSuccess());
        self::assertTrue($firstWorker->getValue());
        self::assertFalse($secondWorker->getValue());
        self::assertSame('B', $this->storedValueFor('app.last_seen_version'));

        self::assertFalse(
            $repo->compareAndSetString('app.last_seen_version', 'B', 'B')->getValue(),
            'A restart on the current version must not create a new claim.',
        );
        self::assertTrue(
            $repo->compareAndSetString('app.last_seen_version', 'B', 'C')->getValue(),
            'A genuine subsequent version remains claimable exactly once.',
        );
    }

    /**
     * A claim whose deadline has passed is takeable, or a worker killed mid-work would
     * block the job forever. Nothing releases a claim on behalf of a dead process.
     */
    public function testAnExpiredClaimIsTakenOver(): void
    {
        $this->versionedCache->method('bump')->willReturn(Result::successWithInt(1));
        $repo = $this->createRepository();

        self::assertTrue($repo->claimUntil('sync.claim', 120)->getValue());

        // Backdate the deadline: the same state a process that died holding it leaves.
        $this->db->exec("UPDATE app_settings SET setting_value = '1' WHERE setting_key = 'sync.claim'");

        self::assertTrue(
            $repo->claimUntil('sync.claim', 120)->getValue(),
            'An expired claim must be takeable, or a crash blocks the work permanently.',
        );
    }

    /** Releasing hands the claim straight on, rather than making the next caller wait. */
    public function testAReleasedClaimIsImmediatelyAvailableAgain(): void
    {
        $this->versionedCache->method('bump')->willReturn(Result::successWithInt(1));
        $repo = $this->createRepository();

        self::assertTrue($repo->claimUntil('sync.claim', 120)->getValue());
        self::assertFalse($repo->claimUntil('sync.claim', 120)->getValue());

        self::assertTrue($repo->releaseClaim('sync.claim')->isSuccess());

        self::assertTrue(
            $repo->claimUntil('sync.claim', 120)->getValue(),
            'After a release the next caller must be able to claim without waiting the deadline out.',
        );
    }

    /** Registry metadata is independent of the category a claim caller passes. */
    public function testClaimCategoryComesFromRegistry(): void
    {
        $this->versionedCache->method('bump')->willReturn(Result::successWithInt(1));
        $repo = $this->createRepository();

        self::assertTrue($repo->claimUntil('restore.waiting_settings_claim', 120)->isSuccess());
        $rows = $repo->listRaw()->getValue();
        self::assertIsArray($rows);
        self::assertIsArray($rows[0]);
        self::assertSame('backups', $rows[0]['category']);
    }

    /**
     * A zero or negative TTL still blocks the next caller for at least a second.
     *
     * `$now + max(1, $ttlSeconds)` is the floor, and it is load-bearing: the conflict
     * predicate is `CAST(setting_value AS INTEGER) <= :now`, so a deadline of exactly
     * `$now` is already expired and every worker in the same second wins the claim,
     * which is the stampede `claimUntil()` exists to prevent. Relaxing the floor to
     * `max(0, …)` (`:134`) does exactly that, and nothing held it because every fixture
     * passed 120.
     */
    public function testAClaimWithNoTtlStillTurnsTheNextCallerAway(): void
    {
        $this->versionedCache->method('bump')->willReturn(Result::successWithInt(1));
        $repo = $this->createRepository();

        self::assertTrue($repo->claimUntil('sync.claim', 0)->getValue());
        self::assertFalse(
            $repo->claimUntil('sync.claim', 0)->getValue(),
            'A zero TTL must still hold the claim for the second it takes to notice.',
        );
        self::assertFalse($repo->claimUntil('sync.claim', -30)->getValue(), 'A negative TTL is floored, not honored.');
    }

    /**
     * Only the caller that actually took the claim invalidates the settings cache.
     *
     * `if ($won) { bump(); }` in `claimUntil()` (`:167`/`:168`) and the paired
     * `isSuccess() && getValue()` gate in `releaseClaim()` (`:200`/`:201`) are the same
     * rule twice: a write that did not happen must not invalidate a cache. Under
     * FrankenPHP every worker calls this on boot, so a bump on the declining path is one
     * cache flush per worker per boot, and every mutation of both gates escaped,
     * because the existing claim tests stub `bump()` without counting it.
     */
    public function testOnlyTheWinningClaimAndTheRealReleaseInvalidateTheCache(): void
    {
        // 1 for the winning claim, 1 for the release's own upsert, 1 for the release's
        // paired bump. The declined claim and the second, no-op release add none.
        $this->versionedCache->expects($this->exactly(3))
            ->method('bump')
            ->with(CacheNamespace::APP_SETTINGS)
            ->willReturn(Result::successWithInt(1));

        $repo = $this->createRepository();

        self::assertTrue($repo->claimUntil('sync.claim', 120)->getValue(), 'won');
        self::assertFalse($repo->claimUntil('sync.claim', 120)->getValue(), 'declined');
        self::assertTrue($repo->releaseClaim('sync.claim')->getValue(), 'the release writes');
        self::assertFalse($repo->releaseClaim('sync.claim')->getValue(), 'a second release is already-current, so it writes nothing');
    }

    /** A compare-and-set that loses the race must not invalidate the cache either. */
    public function testOnlyTheWinningCompareAndSetInvalidatesTheCache(): void
    {
        $this->versionedCache->expects($this->exactly(1))
            ->method('bump')
            ->with(CacheNamespace::APP_SETTINGS)
            ->willReturn(Result::successWithInt(1));

        $repo = $this->createRepository();

        self::assertTrue($repo->compareAndSetString('app.last_seen_version', '', 'A')->getValue());
        self::assertFalse($repo->compareAndSetString('app.last_seen_version', '', 'A')->getValue());
    }

    /**
     * The retirement list is trimmed, de-duplicated and stripped of blanks first.
     *
     * All four transforms on that one line escaped (`:358` UnwrapArrayFilter/
     * UnwrapArrayUnique/UnwrapArrayValues, `:359` UnwrapTrim), because the only caller in
     * the suite hands it a clean pair. The list is assembled from a registry sweep, where
     * a repeated key and a stray blank are both ordinary, and an empty string reaching
     * the `IN (…)` retires nothing while still counting as a key.
     */
    public function testSoftDeleteKeysNormalizesTheKeyListBeforeItQueries(): void
    {
        $this->versionedCache->method('bump')->willReturn(Result::successWithInt(1));
        $repo = $this->createRepository();
        $this->seed($repo, 'obsolete.preference', 'old');

        $result = $repo->softDeleteKeys(['  obsolete.preference  ', 'obsolete.preference', '', '   ']);

        self::assertTrue($result->isSuccess());
        self::assertSame(1, $result->getValue(), 'The key is trimmed, and named once.');
        self::assertSame([], $repo->getAll()->getValue());

        $empty = $repo->softDeleteKeys(['', '  ']);
        self::assertTrue($empty->isSuccess());
        self::assertSame(0, $empty->getValue());
        self::assertSame('No setting keys to retire.', $empty->getMessage(), 'An all-blank list short-circuits before any statement.');
    }

    /** Registry types cast persisted values without per-row metadata. */
    public function testRegistryTypesCastStoredValues(): void
    {
        $this->versionedCache->method('bump')->willReturn(Result::successWithInt(1));
        $repo = $this->createRepository();
        $this->seed($repo, 'ui.bulk_rename_confirm_threshold', '7');
        $this->seed($repo, 'ui.check_file', 'YES');

        $values = $repo->getAll()->getValue();
        self::assertSame(7, $values['ui.bulk_rename_confirm_threshold']);
        self::assertTrue($values['ui.check_file']);
    }

    /** A malformed JSON value remains visible as its stored text. */
    public function testAJsonSettingDistinguishesAnEmptyDocumentFromAnUndecodableOne(): void
    {
        $this->versionedCache->method('bump')->willReturn(Result::successWithInt(1));
        $repo = $this->createRepository();
        $this->seed($repo, 'extensions.groups', '["a","b"]');
        $this->seed($repo, 'path_nav_recent_paths', '[]');
        $this->seed($repo, 'path_nav_favorites', '{}');
        $this->seed($repo, 'path_nav_tag_pins', '{ not json');

        $values = $repo->getAll()->getValue();
        self::assertSame(['a', 'b'], $values['extensions.groups']);
        self::assertSame([], $values['path_nav_recent_paths']);
        self::assertSame([], $values['path_nav_favorites']);
        self::assertSame('{ not json', $values['path_nav_tag_pins']);
    }

    /** @return iterable<string, array{string}> */
    public static function refusedWrites(): iterable
    {
        foreach (['upsertRaw', 'upsertJson', 'claimUntil', 'releaseClaim', 'compareAndSetString', 'softDeleteKeys'] as $operation) {
            yield $operation => [$operation];
        }
    }

    /** Refused writes preserve the stored value and cache version. */
    #[DataProvider('refusedWrites')]
    public function testRefusedWritesKeepTheValueAndDoNotInvalidateTheCache(string $operation): void
    {
        $this->db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('ui.default_sort_field', 'original')");
        $this->db->exec('PRAGMA query_only = ON');
        $this->versionedCache->expects(self::never())->method('bump');
        $repo = $this->createRepository();
        try {
            $result = match ($operation) {
                'upsertRaw' => $repo->upsertRaw(self::KEY, 'replacement'),
                'upsertJson' => $repo->upsertJson(self::KEY, ['replacement']),
                'claimUntil' => $repo->claimUntil(self::KEY, 60),
                'releaseClaim' => $repo->releaseClaim(self::KEY),
                'compareAndSetString' => $repo->compareAndSetString(self::KEY, 'original', 'replacement'),
                'softDeleteKeys' => $repo->softDeleteKeys([self::KEY]),
                default => self::fail('Unknown settings write operation.'),
            };
            self::assertSame([true, 'original', null], [
                $result->isDatabaseFailure(), $this->storedValueFor(self::KEY),
                $this->db->querySingle('SELECT deleted_at FROM app_settings'),
            ]);
        } finally {
            $this->db->exec('PRAGMA query_only = OFF');
        }
    }

    /** A missing table refuses every settings write before execution. */
    #[DataProvider('refusedWrites')]
    public function testMissingSettingsTableReportsPreparationFailures(string $operation): void
    {
        $this->db->exec('DROP TABLE app_settings');
        $this->versionedCache->expects(self::never())->method('bump');
        $repo = $this->createRepository();
        $result = match ($operation) {
            'upsertRaw' => $repo->upsertRaw(self::KEY, 'replacement'),
            'upsertJson' => $repo->upsertJson(self::KEY, ['replacement']),
            'claimUntil' => $repo->claimUntil(self::KEY, 60),
            'releaseClaim' => $repo->releaseClaim(self::KEY),
            'compareAndSetString' => $repo->compareAndSetString(self::KEY, 'original', 'replacement'),
            'softDeleteKeys' => $repo->softDeleteKeys([self::KEY]),
            default => self::fail('Unknown settings write operation.'),
        };
        self::assertTrue($result->isDatabaseFailure());
    }

    public function testSettingsReadsReturnDatabaseFailuresForAMissingTable(): void
    {
        $this->db->exec('DROP TABLE app_settings');
        $repo = $this->createRepository();
        self::assertSame([true, true, true], [
            $repo->getAll()->isDatabaseFailure(), $repo->getByKey(self::KEY)->isDatabaseFailure(),
            $repo->listRaw()->isDatabaseFailure(),
        ]);
    }

    private function storedValueFor(string $key): ?string
    {
        $value = $this->db->querySingle(
            "SELECT setting_value FROM app_settings WHERE setting_key = '" . SQLite3::escapeString($key) . "'",
        );

        return is_string($value) ? $value : null;
    }

    private function updatedAtFor(string $key): ?string
    {
        $value = $this->db->querySingle(
            "SELECT updated_at FROM app_settings WHERE setting_key = '" . SQLite3::escapeString($key) . "'",
        );

        return is_string($value) ? $value : null;
    }

    private function createRepository(): AppSettingsRepository
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        $resultHandler = self::createStub(ResultHandler::class);

        return new AppSettingsRepository(
            $libraryDb,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            $this->versionedCache,
            $resultHandler,
        );
    }

    public function testReadsKeepKeysSeparateAndExposeRawMetadata(): void
    {
        $this->versionedCache->method('bump')->willReturn(Result::successWithInt(1));
        $repo = $this->createRepository();
        $this->seed($repo, 'general.theme', 'light');
        $this->seed($repo, 'ui.check_file', ' YES ');
        $this->seed($repo, 'path_nav_recent_paths', ' [] ');
        $found = $repo->getByKey('ui.check_file');
        self::assertTrue($found->isSuccess());
        self::assertSame(['key' => 'ui.check_file', 'value' => true, 'value_type' => 'bool'], $found->getValue());
        $missing = $repo->getByKey('missing.setting');
        self::assertTrue($missing->isSuccess());
        self::assertSame([], $missing->getValue());
        $values = $repo->getAll();
        self::assertTrue($values->isSuccess());
        self::assertSame([], $values->getValue()['path_nav_recent_paths']);
        $this->db->exec("UPDATE app_settings SET updated_at = 'fixed-time' WHERE setting_key = 'general.theme'");
        $raw = $repo->listRaw();
        self::assertTrue($raw->isSuccess());
        self::assertSame([
            'key' => 'general.theme', 'value' => 'light', 'value_type' => 'string',
            'category' => 'general', 'description' => '', 'updated_at' => 'fixed-time',
        ], $raw->getValue()[0]);
    }

    public function testDeclinedClaimsDoNotInvalidateSettings(): void
    {
        $this->versionedCache->expects(self::exactly(2))->method('bump')->willReturn(Result::successWithInt(1));
        $repo = $this->createRepository();
        $first = $repo->claimUntil('claim.fixture', 60);
        $second = $repo->claimUntil('claim.fixture', 60);
        $changed = $repo->compareAndSetString('version.fixture', '', 'v1');
        $unchanged = $repo->compareAndSetString('version.fixture', '', 'v2');
        foreach ([$first, $second, $changed, $unchanged] as $result) {
            self::assertTrue($result->isSuccess());
        }
        self::assertSame([true, false, true, false], [
            $first->getValue(), $second->getValue(), $changed->getValue(), $unchanged->getValue(),
        ]);
    }

    /** @param array<string, mixed> $value */
    #[\PHPUnit\Framework\Attributes\DataProviderExternal(\Tests\Support\Json\UnencodableValues::class, 'unstorable')]
    public function testUnencodableJsonWritesNothing(array $value): void
    {
        $this->versionedCache->expects(self::never())->method('bump');
        $result = $this->createRepository()->upsertJson('ui.some_map', $value);
        self::assertTrue($result->isFailure());
        self::assertTrue($result->isInvalidJsonFailure());
        self::assertStringContainsString('app_settings.setting_value', $result->getMessage());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM app_settings'));
    }

    public function testAPathThatIsNotUtf8KeepsItsBytes(): void
    {
        $this->versionedCache->method('bump')->willReturn(\App\Core\Models\Result::success());
        $repository = $this->createRepository();

        self::assertTrue($repository->upsertJson('ui.some_map', ['path' => "/media/\xE9"])->isSuccess());

        self::assertSame("{\"path\":\"/media/\xE9\"}", $this->db->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = 'ui.some_map'"));
    }
}
