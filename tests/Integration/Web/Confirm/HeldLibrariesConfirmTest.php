<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Confirm;

use App\Core\Models\Result;
use App\Library\Cleanup\HeldAnswer;
use App\Library\Cleanup\HeldLibraries;
use App\Library\Services\LibraryConfigSyncService;
use App\Web\Confirm\KeptHeldLibraries;
use App\Web\Confirm\RemovedHeldLibraries;
use Tests\Integration\Library\Held\HeldLibrariesTestCase;
use Tests\Support\Confirm\AssertsConsequences;
use Tests\Support\Confirm\WriteRecorder;

/** The dialogs that settle a held removal of libraries list what each answer takes. */
final class HeldLibrariesConfirmTest extends HeldLibrariesTestCase
{
    use AssertsConsequences;

    public function testRemoveListsWhatGoesAway(): void
    {
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec("UPDATE library_paths SET first_scanned_at = '2026-01-01 00:00:00'");
        $this->insert('tags', ['id' => 1, 'tag_key' => 'mine', 'label' => 'Mine', 'label_normalized' => 'mine', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->insert('media_title_tags', ['media_title_id' => 1, 'tag_id' => 1, 'source_kind' => 'manual', 'source_key' => 'user', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->insert('media_file_events', ['media_file_id' => 1, 'kind' => 'modified']);
        $this->holdTheRemoval();

        $writes = $this->writesOf(HeldAnswer::Remove);

        self::assertConfirmListsTheWrites(RemovedHeldLibraries::cases(), $writes, [
            'app_settings' => 'the settings store rewrites its own rows',
            'connections' => 'the connections of config.json, which the start that held the removal wrote',
            'library_path_media_servers' => 'a path config.json names takes the media servers it names there',
            'libraries.updated_at' => 'a timestamp',
            'library_file_generations.generation' => 'a cache version',
            'app_table_changes.changes' => 'a cache version',
            'cache_episode_order_groups' => 'a cache, which marks each series the write can move as owed a new grouping',
            'library_paths.updated_at' => 'a timestamp',
            'media_titles.added_at' => 'a title dated by its files is dated again by the files it keeps, and the files come back with their date',
            'media_file_server_added_dates_owed.after_file_id' => 'a media server the start turned off or on owes its files their date again, which a background run gives them',
        ]);
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_titles'), 'Titles stay.');
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_title_tags'), 'Tags stay.');
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_events'), 'File history stays.');
        self::assertFileExists($this->libraryPath . '/Example/episode.mkv');
    }

    public function testKeepTakesTheLibrariesOfConfigJsonAndNothingElse(): void
    {
        $this->holdTheRemoval();
        $before = json_decode((string) file_get_contents($this->root . '/config.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($before);

        $this->writesOf(HeldAnswer::Keep);

        $after = json_decode((string) file_get_contents($this->root . '/config.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($after);
        $changed = [];
        foreach (array_keys($before + $after) as $key) {
            if (($before[$key] ?? null) !== ($after[$key] ?? null)) {
                $changed[] = 'config.' . $key;
            }
        }
        self::assertConfirmListsTheWrites(KeptHeldLibraries::cases(), $changed, array_filter(
            ['config.connections' => 'the store writes each connection whole'],
            static fn(string $key): bool => in_array($key, $changed, true),
            ARRAY_FILTER_USE_KEY,
        ));
        self::assertSame(2, $this->liveFiles());
    }

    /** @return list<string> */
    private function writesOf(HeldAnswer $answer): array
    {
        $held = $this->service(HeldLibraries::class)->current()->getValue();
        self::assertNotNull($held);
        $sync = $this->service(LibraryConfigSyncService::class);
        $result = null;
        $writes = WriteRecorder::during($this->db, static function () use ($sync, $held, $answer, &$result): void {
            $result = $sync->settleHeldRemoval($held->fingerprint, $answer);
        });
        self::assertInstanceOf(Result::class, $result);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $writes;
    }
}
