<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Held;

use App\Backup\ConfigRestoreSection;
use App\Config\AppSettingsRepository;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;
use App\Library\Cleanup\HeldAnswer;
use App\Library\Cleanup\HeldLibraries;
use App\Library\Cleanup\HeldRemoval;
use App\Library\Health\BulkDeletionGuardHealthCheck;
use App\Library\Services\LibraryConfigSyncService;
use App\Library\Services\LibraryWriteOrigin;
use App\Web\Controllers\LibraryController;
use App\Web\Controllers\SettingsStatusController;
use App\Web\Http\Request;
use App\Web\Presenters\HeldLibrariesPanel;
use App\Web\Services\HeldLibrariesAnswers;
use PHPUnit\Framework\Attributes\DataProvider;

/** The two answers to a held removal act once, on the state that was shown, and on nothing else. */
final class HeldRemovalSettlementTest extends HeldLibrariesTestCase
{
    public function testRemoveTakesTheHeldLibrariesOutAndUsesConfigJsons(): void
    {
        $this->holdTheRemoval();
        $held = $this->current();
        self::assertSame([['Small library'], ['Mine', 'Mine Work (work folder)'], 2], [$held->held, $held->replaced, $held->files]);

        $settled = $this->sync()->settleHeldRemoval($held->fingerprint, HeldAnswer::Remove);

        self::assertTrue($settled->isSuccess(), $settled->getMessage());
        self::assertSame('Removed Small library with 2 files.', $settled->getMessage());
        self::assertSame(0, $this->liveFiles());
        self::assertSame(['Mine'], $this->activeLibraries('library'));
        self::assertSame(['Mine Work'], $this->activeLibraries('work_folder'));
        self::assertSame(['mine', 'mine-work'], $this->configIds());
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_titles'), 'Titles stay.');
        self::assertNull($this->held()->record()->getValue());
        self::assertTrue($this->sync()->syncFromConfigIfNeeded()->isNoOp(), 'The next start has nothing to do.');
        self::assertNull($this->held()->record()->getValue());
        self::assertSame(50, $this->config->settingInt('library.bulk_delete_guard_percent'));
    }

    public function testKeepWritesTheHeldLibrariesOverConfigJsons(): void
    {
        $this->holdTheRemoval();

        $settled = $this->sync()->settleHeldRemoval($this->current()->fingerprint, HeldAnswer::Keep);

        self::assertTrue($settled->isSuccess(), $settled->getMessage());
        self::assertSame(
            'Kept Small library. Monitoring is off and Access is Read Only for 1 folder config.json did not name, '
            . PathNormalizer::forDisplay($this->libraryPath) . '. Set them in ' . SettingsPath::Libraries->value . '.',
            $settled->getMessage(),
        );
        self::assertSame(['small' => ['read_only' => true, 'inotify_enabled' => false]], $this->pathSettings());
        self::assertSame(2, $this->liveFiles());
        self::assertSame(['Small library'], $this->activeLibraries('library'));
        self::assertSame([], $this->activeLibraries('work_folder'));
        self::assertSame(['small'], $this->configIds());
        self::assertNull($this->held()->record()->getValue());
        self::assertTrue($this->sync()->syncFromConfigIfNeeded()->isNoOp());
        self::assertSame(2, $this->liveFiles());
    }

    /**
     * A path both stores name keeps what only config.json holds, such as Monitoring, and the files it holds are no loss.
     * Its library keeps the Default View of the library config.json names it under.
     */
    public function testAPathConfigJsonNamesUnderAnotherIdKeepsItsFilesAndItsOwnSettings(): void
    {
        $this->db->exec("UPDATE libraries SET config_key = 'small'");
        $this->insert('libraries', ['id' => 2, 'name' => 'Other', 'config_key' => 'other']);
        $this->insert('library_paths', ['library_id' => 2, 'path' => $this->folder('Other')]);
        $this->writeConfig([['id' => 'renamed', 'name' => 'Small library', 'default_view' => 'folder', 'paths' => [['path' => $this->libraryPath, 'media_type' => 'series', 'read_only' => false, 'inotify_enabled' => true, 'media_servers' => []]]]]);
        self::assertTrue($this->sync()->syncFromConfigIfNeeded()->isNoOp());

        $held = $this->current();
        self::assertSame(0, $held->files, 'config.json names the folder, so its files stay whichever answer is chosen.');
        self::assertSame(['Other', 'Small library (' . $this->libraryPath . ')'], $held->held);
        self::assertSame(['Small library (' . $this->libraryPath . ')'], $held->replaced);

        self::assertTrue($this->sync()->settleHeldRemoval($held->fingerprint, HeldAnswer::Keep)->isSuccess());
        self::assertSame([
            'other' => ['read_only' => true, 'inotify_enabled' => false],
            'small' => ['read_only' => false, 'inotify_enabled' => true],
        ], $this->pathSettings());
        self::assertSame(['other' => 'last_used', 'small' => 'folder'], $this->defaultViews());
        self::assertSame(2, $this->liveFiles());
    }

    /** A folder above a held path keeps its files, so they are no part of what leaves. */
    public function testFilesUnderAFolderConfigJsonNamesAboveThemStay(): void
    {
        $this->db->exec("UPDATE libraries SET config_key = 'small'");
        $this->db->exec("UPDATE library_paths SET path = '{$this->libraryPath}/Example'");
        $this->insert('libraries', ['id' => 2, 'name' => 'Other', 'config_key' => 'other']);
        $this->insert('library_paths', ['library_id' => 2, 'path' => $this->folder('Other')]);
        $this->seedFile(91, 1, $this->folder('Other') . '/file.mkv');
        $this->writeConfig([['id' => 'above', 'name' => 'Above', 'paths' => [['path' => $this->libraryPath, 'media_type' => 'series', 'media_servers' => []]]]]);
        self::assertTrue($this->sync()->syncFromConfigIfNeeded()->isNoOp());

        $held = $this->current();
        self::assertSame(1, $held->files);
        self::assertTrue($this->sync()->settleHeldRemoval($held->fingerprint, HeldAnswer::Remove)->isSuccess());
        self::assertSame(2, $this->liveFiles());
    }

    public function testAnAnswerToAHoldThatChangedIsRefused(): void
    {
        foreach ([HeldAnswer::Remove, HeldAnswer::Keep] as $answer) {
            $this->holdTheRemoval();
            $shown = $this->current()->fingerprint;

            $this->writeConfig([['id' => 'else', 'name' => 'Else', 'paths' => [['path' => $this->folder('Else'), 'media_type' => 'movie', 'media_servers' => []]]]]);
            $this->assertRefused($shown, $answer, 'have changed since they were shown');

            $this->writeConfig($this->mine());
            self::assertSame($shown, $this->current()->fingerprint, 'The same state has the same name.');
            $this->seedFile(90, 1, $this->libraryPath . '/Example/another-' . $answer->value . '.mkv');
            $this->assertRefused($shown, $answer, 'have changed since they were shown', 3);
            $this->db->exec('DELETE FROM media_files WHERE id = 90');
        }
    }

    public function testASecondAnswerChangesNothing(): void
    {
        $this->holdTheRemoval();
        $shown = $this->current()->fingerprint;
        self::assertTrue($this->sync()->settleHeldRemoval($shown, HeldAnswer::Keep)->isSuccess());

        $second = $this->sync()->settleHeldRemoval($shown, HeldAnswer::Remove);

        self::assertTrue($second->isFailure());
        self::assertStringContainsString('No removal is held any more', $second->getMessage());
        self::assertSame(2, $this->liveFiles());
        self::assertSame(['small'], $this->configIds());
    }

    /** A start reading config.json and an answer never run at once. */
    public function testAnAnswerWaitsForAStartThatReadsConfigJson(): void
    {
        $this->holdTheRemoval();
        $shown = $this->current()->fingerprint;
        $settings = $this->service(AppSettingsRepository::class);
        self::assertTrue($settings->claimUntil('config_sync.claimed_until', 60)->getValue());

        $this->assertRefused($shown, HeldAnswer::Remove, 'reading config.json now');
        self::assertTrue($settings->releaseClaim('config_sync.claimed_until')->isSuccess());
        self::assertTrue($this->sync()->settleHeldRemoval($shown, HeldAnswer::Remove)->isSuccess());
    }

    /** config.json corrected by hand ends the hold, so nothing is refused for a record of it. */
    public function testAHoldConfigJsonNoLongerMakesRefusesNothing(): void
    {
        $this->holdTheRemoval();
        $this->writeConfig([['id' => 'small', 'name' => 'Small library', 'paths' => [['path' => $this->libraryPath, 'media_type' => 'series', 'media_servers' => []]]]]);

        self::assertNull($this->service(HeldLibraries::class)->current()->getValue());
        self::assertNull($this->sync()->heldRefusal());
        $panel = $this->service(HeldLibrariesAnswers::class)->panel();
        self::assertNotNull($panel);
        self::assertNull($panel->removal);
        self::assertStringContainsString('the hold ends when Tabularr restarts', $panel->problem);

        // A restart reads the file anew.
        self::assertTrue($this->service(VersionedCache::class)->bump(CacheNamespace::CONFIG_LIBRARIES)->isSuccess());
        self::assertTrue($this->sync()->syncFromConfigIfNeeded()->isSuccess());
        self::assertNull($this->held()->record()->getValue());
        self::assertNull($this->service(HeldLibrariesAnswers::class)->panel());
    }

    public function testAnUnreadableConfigJsonOffersNoAnswer(): void
    {
        $this->holdTheRemoval();
        $shown = $this->current()->fingerprint;
        file_put_contents($this->root . '/config.json', '{"libraries": [');

        $panel = $this->service(HeldLibrariesAnswers::class)->panel();

        self::assertNotNull($panel);
        self::assertNull($panel->removal);
        self::assertStringContainsString('could not be read', $panel->problem);
        self::assertTrue($this->sync()->settleHeldRemoval($shown, HeldAnswer::Remove)->isFailure());
        self::assertSame(2, $this->liveFiles());
    }

    /** A config.json replaced while the app runs is held at the write that would make the removal. */
    public function testAWriteFromConfigJsonHoldsARemovalNoStartHasMet(): void
    {
        $this->db->exec("UPDATE libraries SET config_key = 'small'");
        $this->writeConfig($this->mine());
        self::assertNull($this->held()->record()->getValue());

        $added = $this->sync()->addWorkFolders([['id' => 'w', 'name' => 'W', 'kind' => 'work_folder', 'paths' => [['path' => $this->folder('W'), 'media_type' => 'unknown']]]]);

        self::assertTrue($added->isFailure());
        self::assertSame(HeldLibraries::REFUSAL, $added->getMessage());
        self::assertSame(2, $this->liveFiles());
        self::assertNotNull($this->held()->record()->getValue(), 'Settings, Status shows it.');
    }

    /** An edit the guard lets a start apply is applied by a write too, as before. */
    public function testAnEditBelowTheGuardIsNotHeld(): void
    {
        $this->db->exec("UPDATE libraries SET config_key = 'small'");
        $this->insert('libraries', ['id' => 2, 'name' => 'Empty', 'config_key' => 'empty']);
        $this->insert('library_paths', ['library_id' => 2, 'path' => $this->folder('Empty')]);
        $this->writeConfig([['id' => 'small', 'name' => 'Small library', 'paths' => [['path' => $this->libraryPath, 'media_type' => 'series', 'media_servers' => []]]]]);

        self::assertNull($this->sync()->heldRefusal(LibraryWriteOrigin::ConfigFile));
        self::assertNull($this->held()->record()->getValue());
    }

    /** A restore that brings libraries answers the hold, whatever the restored tables recorded. */
    public function testARestoresLibrariesAreNotRefused(): void
    {
        $this->holdTheRemoval();

        $saved = $this->sync()->saveLibraries($this->mine(), requirePathsExist: false, keepUnsubmittedWorkFolders: false, origin: LibraryWriteOrigin::Settled);

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertNull($this->held()->record()->getValue());
    }

    /**
     * A backup whose settings hold connections and no libraries leaves this machine's libraries in
     * config.json and the backup's in the tables, which a start decides between.
     */
    public function testARestoreOfConnectionsAndNoLibrariesIsDecidedAsAtAnyStart(): void
    {
        $this->db->exec("UPDATE libraries SET config_key = 'small'");
        $this->writeConfig($this->mine());
        $notes = [];

        $restored = $this->service(ConfigRestoreSection::class)->apply((string) json_encode([
            'schema_version' => 3,
            'connections' => ['sonarr' => ['name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true, 'address' => 'http://127.0.0.1:1', 'api_key' => 'key']],
            'libraries' => [],
        ], JSON_THROW_ON_ERROR), $notes);

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(1, $restored->getValue()['connections']);
        self::assertSame(['mine', 'mine-work'], $this->configIds());
        self::assertSame(2, $this->liveFiles());
        self::assertSame(['Small library'], $this->activeLibraries('library'));
        self::assertNotNull($this->held()->record()->getValue(), 'The removal is on hold rather than marked as synced.');
        self::assertSame(['Small library'], $this->current()->held);

        // Below the guard, as when the backup's libraries hold no file, the tables follow at once.
        $this->db->exec('DELETE FROM media_files');
        self::assertTrue($this->service(ConfigRestoreSection::class)->apply('{"schema_version":3,"connections":{"radarr":{"name":"Radarr","type":"radarr","enabled":true,"address":"http://127.0.0.1:1","api_key":"key"}}}', $notes)->isSuccess());
        self::assertSame(['Mine'], $this->activeLibraries('library'));
        self::assertNull($this->held()->record()->getValue());
        self::assertTrue($this->sync()->syncFromConfigIfNeeded()->isNoOp(), 'config.json is synced now.');
    }

    /** A refused removal on the Libraries page purges nothing first. */
    public function testTheLibrariesPagePurgesNothingWhileARemovalIsHeld(): void
    {
        $this->holdTheRemoval();
        $controller = $this->service(LibraryController::class);

        $library = $controller->deleteLibrary(new Request('POST', '/', body: ['id' => 'small', '_prev_id' => 'small', 'purge' => '1']));
        $path = $controller->deletePath(new Request('POST', '/', body: ['library_config_key' => 'small', 'orig_path' => $this->libraryPath, 'purge' => '1']));
        $renamed = $controller->upsertLibrary(new Request('POST', '/', body: ['id' => 'small', '_prev_id' => 'small', 'name' => 'New name']));

        foreach ([$library, $path, $renamed] as $response) {
            $this->assertJsonResponse($response, 409, ['ok' => false, 'error' => HeldLibraries::REFUSAL]);
        }
        self::assertSame(2, $this->liveFiles());
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_titles'));
        self::assertSame(['Small library'], $this->activeLibraries('library'));
    }

    /**
     * A second refusal whose record cannot be written whole leaves the first one whole, so Status
     * never shows the count of one refusal beside the total of another, which is a share nobody
     * measured. The libraries stay as they are.
     */
    #[DataProvider('recordRows')]
    public function testARefusalThatCannotWriteItsWholeRecordKeepsTheRecordBeforeIt(string $refusedRow): void
    {
        $this->holdTheRemoval();
        $this->db->exec("UPDATE app_settings SET setting_value = CASE setting_key WHEN 'config_sync.blocked_affected' THEN '70' WHEN 'config_sync.blocked_live_total' THEN '100' ELSE 'before' END WHERE setting_key LIKE 'config_sync.blocked_%'");
        $before = $this->recordRowsStored();
        $this->db->exec("CREATE TEMP TRIGGER refuse_row BEFORE UPDATE ON main.app_settings WHEN NEW.setting_key = '" . $refusedRow . "' BEGIN SELECT RAISE(ABORT, 'stopped here'); END");

        $synced = $this->sync()->syncFromConfigIfNeeded();

        self::assertTrue($synced->isNoOp(), $synced->getMessage());
        self::assertSame($before, $this->recordRowsStored());
        self::assertStringContainsString('70 of 100 indexed files (70.0%)', $this->service(BulkDeletionGuardHealthCheck::class)->issues()[0]->message);
        self::assertSame(2, $this->liveFiles());
        self::assertSame(['Small library'], $this->activeLibraries('library'));

        $this->db->exec('DROP TRIGGER refuse_row');
        self::assertTrue($this->sync()->syncFromConfigIfNeeded()->isNoOp());
        self::assertStringContainsString('2 of 2 indexed files (100.0%)', $this->service(BulkDeletionGuardHealthCheck::class)->issues()[0]->message);
    }

    /** @return iterable<string, array{string}> */
    public static function recordRows(): iterable
    {
        yield 'the count' => ['config_sync.blocked_affected'];
        yield 'the total' => ['config_sync.blocked_live_total'];
        yield 'the time' => ['config_sync.blocked_at'];
    }

    /** @return list<mixed> the count, the total, and the time as the table holds them */
    private function recordRowsStored(): array
    {
        return array_map(
            fn(string $key): mixed => $this->db->querySingle("SELECT setting_value FROM app_settings WHERE deleted_at IS NULL AND setting_key = '" . $key . "'"),
            ['config_sync.blocked_affected', 'config_sync.blocked_live_total', 'config_sync.blocked_at'],
        );
    }

    /**
     * A record that holds the count of the files without the live total still holds the libraries,
     * so Status offers the same two answers it offers for a whole record, and either one ends the
     * hold and clears the record.
     */
    #[DataProvider('answersToARecordWithoutItsLiveTotal')]
    public function testStatusOffersBothAnswersForARecordWithoutItsLiveTotalAndEachEndsTheHold(HeldAnswer $answer, string $said, int $live, string $library): void
    {
        $this->holdTheRemoval();
        self::assertTrue($this->service(AppSettingsRepository::class)->softDeleteKeys(['config_sync.blocked_live_total'])->isSuccess());
        $status = $this->service(SettingsStatusController::class);

        $page = $status->healthPartial(new Request('GET', '/partials/settings/status-health'))->getBody();
        $issues = $this->service(BulkDeletionGuardHealthCheck::class)->issues();

        self::assertCount(1, $issues);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity, 'The hold is known, so the row is a warning with its answers, not a check that could not read.');
        self::assertStringContainsString('would take 2 indexed files out of the Media Table', $issues[0]->message);
        self::assertStringContainsString('Press Keep Held Libraries or Remove Held Libraries', $issues[0]->message);
        self::assertStringContainsString('Keep Held Libraries</button>', $page);
        self::assertStringContainsString('Remove Held Libraries</button>', $page);
        self::assertTrue($this->service(HeldLibraries::class)->isHeld()->getValue(), 'A library write still waits.');

        $settled = $status->settleHeldLibraries(new Request('POST', HeldLibrariesAnswers::STATUS_URL, body: ['answer' => $answer->value, 'hold' => $this->current()->fingerprint]))->getBody();

        self::assertStringContainsString($said, $settled);
        self::assertStringNotContainsString('Held Libraries</button>', $settled);
        self::assertSame($live, $this->liveFiles());
        self::assertSame([$library], $this->activeLibraries('library'));
        self::assertNull($this->held()->record()->getValue(), 'The record is cleared.');
        self::assertSame([], $this->service(BulkDeletionGuardHealthCheck::class)->issues());
        self::assertFalse($this->service(HeldLibraries::class)->isHeld()->getValue());
    }

    /** @return iterable<string, array{HeldAnswer, string, int, string}> */
    public static function answersToARecordWithoutItsLiveTotal(): iterable
    {
        yield 'Keep' => [HeldAnswer::Keep, 'Kept Small library.', 2, 'Small library'];
        yield 'Remove' => [HeldAnswer::Remove, 'Removed Small library with 2 files.', 0, 'Mine'];
    }

    /**
     * A record whose removal config.json no longer makes holds nothing, and the held panel says
     * that the hold ends when Tabularr restarts. A start whose config.json matches the copy it last
     * synced skips the sync, so that start retires the record itself, whether the record is whole or
     * holds the count of the files with no live total.
     */
    #[DataProvider('recordsConfigJsonNoLongerMakes')]
    public function testAStartRetiresARecordWhoseRemovalConfigJsonNoLongerMakes(bool $withTotal): void
    {
        $this->db->exec("UPDATE libraries SET config_key = 'small'");
        $this->writeConfig([['id' => 'small', 'name' => 'Small library', 'paths' => [['path' => $this->libraryPath, 'media_type' => 'series', 'media_servers' => []]]]]);
        self::assertTrue($this->sync()->syncFromConfigIfNeeded()->isSuccess(), 'config.json and the tables agree, and the start records the copy it synced.');
        $settings = $this->service(AppSettingsRepository::class);
        self::assertTrue($settings->upsertRaw('config_sync.blocked_affected', '2')->isSuccess());
        if ($withTotal) {
            self::assertTrue($settings->upsertRaw('config_sync.blocked_live_total', '2')->isSuccess());
        }
        $panel = $this->service(HeldLibrariesAnswers::class)->panel();
        self::assertNotNull($panel);
        self::assertStringContainsString('the hold ends when Tabularr restarts', $panel->problem);

        self::assertTrue($this->sync()->syncFromConfigIfNeeded()->isNoOp(), 'config.json matches the copy the last sync stored, so the start skips the sync.');

        self::assertNull($this->held()->record()->getValue(), 'The start retired the record.');
        self::assertSame([], $this->service(BulkDeletionGuardHealthCheck::class)->issues());
        self::assertSame(2, $this->liveFiles());
        self::assertSame(['Small library'], $this->activeLibraries('library'));
    }

    /** @return iterable<string, array{bool}> */
    public static function recordsConfigJsonNoLongerMakes(): iterable
    {
        yield 'a whole record' => [true];
        yield 'a record with no live total' => [false];
    }

    /** Both dialogs name the libraries and the files they are about. */
    public function testTheDialogsNameTheLibrariesAndTheFiles(): void
    {
        $this->holdTheRemoval();
        $held = $this->current();

        self::assertStringContainsString('Small library', HeldLibrariesPanel::removeQuestion($held));
        self::assertStringContainsString('2 files', HeldLibrariesPanel::removeQuestion($held));
        self::assertStringContainsString('2 files', HeldLibrariesPanel::removeAcknowledgment($held));
        self::assertStringContainsString('Titles, file history, and tags stay', HeldLibrariesPanel::removeDetail($held));
        self::assertStringContainsString('Mine', HeldLibrariesPanel::removeDetail($held));
        self::assertStringContainsString('Small library', HeldLibrariesPanel::keepQuestion($held));
        self::assertStringContainsString('in place of Mine and Mine Work (work folder)', HeldLibrariesPanel::keepQuestion($held));
        self::assertStringContainsString('The folder config.json does not name starts with Monitoring off, Access at Read Only,', HeldLibrariesPanel::keepDetail($held));
    }

    /**
     * The Access and Monitoring of each library's path in config.json.
     *
     * @return array<string, array{read_only: mixed, inotify_enabled: mixed}>
     */
    private function pathSettings(): array
    {
        $document = json_decode((string) file_get_contents($this->root . '/config.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['libraries']);
        $settings = [];
        foreach ($document['libraries'] as $library) {
            self::assertIsArray($library);
            self::assertIsArray($library['paths']);
            foreach ($library['paths'] as $path) {
                self::assertIsArray($path);
                $settings[Cast::toString($library['id'])] = ['read_only' => $path['read_only'], 'inotify_enabled' => $path['inotify_enabled']];
            }
        }
        ksort($settings);

        return $settings;
    }

    /**
     * The Default View of each library in config.json.
     *
     * @return array<string, mixed>
     */
    private function defaultViews(): array
    {
        $document = json_decode((string) file_get_contents($this->root . '/config.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertIsArray($document['libraries']);
        $views = [];
        foreach ($document['libraries'] as $library) {
            self::assertIsArray($library);
            $views[Cast::toString($library['id'])] = $library['default_view'] ?? null;
        }
        ksort($views);

        return $views;
    }

    private function assertRefused(string $shown, HeldAnswer $answer, string $reason, int $live = 2): void
    {
        $config = (string) file_get_contents($this->root . '/config.json');

        $refused = $this->sync()->settleHeldRemoval($shown, $answer);

        self::assertTrue($refused->isFailure());
        self::assertStringContainsString($reason, $refused->getMessage());
        self::assertSame($live, $this->liveFiles());
        self::assertSame(['Small library'], $this->activeLibraries('library'));
        self::assertSame($config, (string) file_get_contents($this->root . '/config.json'));
        self::assertNotNull($this->held()->record()->getValue());
    }

    private function current(): HeldRemoval
    {
        $held = $this->service(HeldLibraries::class)->current();
        self::assertTrue($held->isSuccess(), $held->getMessage());
        $removal = $held->getValue();
        self::assertNotNull($removal);

        return $removal;
    }

    private function sync(): LibraryConfigSyncService
    {
        return $this->service(LibraryConfigSyncService::class);
    }

    /** @return list<string> */
    private function activeLibraries(string $kind): array
    {
        $names = [];
        $rows = $this->db->query("SELECT name FROM libraries WHERE deleted_at IS NULL AND kind = '{$kind}' ORDER BY name");
        self::assertNotFalse($rows);
        while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            $names[] = Cast::toString($row['name']);
        }

        return $names;
    }
}
