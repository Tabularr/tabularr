<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Confirm;

use App\Backup\ConfigRestoreSection;
use App\Connections\Registry\StoredLibrariesAndConnections;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Library\Cleanup\TrashEmptier;
use App\Library\Cleanup\TrashRootJudgment;
use App\Library\Cleanup\TrashSurvey;
use App\Library\Cleanup\TrashSurveyAnswer;
use App\Library\Files\TrashLedgerSource;
use App\Library\TitleTags\TagGroupService;
use App\Tasks\Jobs\TaskJobRepository;
use App\Web\Confirm\DeletedRun;
use App\Web\Confirm\DeletedTagGroup;
use App\Web\Confirm\EmptiedTrash;
use App\Web\Confirm\RestoredBackup;
use Tests\Support\Confirm\AssertsConsequences;
use Tests\Support\Confirm\WriteRecorder;
use Tests\Support\Web\ControllerDatabaseTest;

/** The Delete Runs, Empty Trash, Delete Group, and Restore Backup dialogs list what their actions take. */
final class HistoryConfirmsTest extends ControllerDatabaseTest
{
    use AssertsConsequences;

    public function testDeleteRunsListsWhatItDeletesAndKeepsTheFilesMemory(): void
    {
        $this->insert('jobs', ['id' => 1, 'task_key' => 'bb3ab062', 'status' => 'completed']);
        $this->insert('task_processed_files', ['task_key' => 'bb3ab062', 'media_file_id' => 1, 'status' => 'evaluated', 'job_id' => 1]);
        $jobs = $this->service(TaskJobRepository::class);

        $writes = $this->writesOf(static fn(): Result => $jobs->bulkDelete([1]));

        self::assertConfirmListsTheWrites(DeletedRun::cases(), $writes, ['job_path_locks' => 'a finished run holds none']);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM jobs'));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM task_processed_files'), 'A task still knows the files it handled.');
        self::assertSame(3, $this->db->querySingle('SELECT COUNT(*) FROM media_files'), 'No file record goes.');
    }

    public function testEmptyTrashListsWhatItDeletesAndKeepsTheFilesHistory(): void
    {
        $copy = $this->root . '/trash/old.mkv';
        $this->insert('media_file_trash_entries', ['media_file_id' => 2, 'trashed_path' => $copy, 'source_path' => $this->libraryPath . '/Example/old.mkv', 'filename' => 'old.mkv']);
        $this->insert('task_trash_copies', [
            'job_id' => 1, 'task_key' => 'bb3ab062', 'media_file_id' => 1, 'source_path' => $this->libraryPath . '/Example/episode.mkv', 'role' => 'original', 'trash_path' => $this->root . '/trash/copy.mkv', 'created_at' => '2026-01-01 00:00:00',
        ]);
        $emptier = $this->service(TrashEmptier::class);

        $writes = $this->writesOf(static fn(): Result => $emptier->empty('', TrashLedgerSource::All));

        self::assertConfirmListsTheWrites(EmptiedTrash::cases(), $writes, []);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_trash_entries WHERE deleted_at IS NULL'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM task_trash_copies'));
        self::assertSame(3, $this->db->querySingle('SELECT COUNT(*) FROM media_files'), 'The file records and their history stay.');
    }

    public function testDeleteGroupListsWhatItDeletesAndKeepsTheTags(): void
    {
        $stamps = ['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'];
        $this->insert('tag_groups', ['id' => 5, 'name' => 'Watch', 'name_normalized' => 'watch', 'color' => 'style-teal', 'icon' => 'star', 'join_filters_json' => '[]', ...$stamps]);
        $this->insert('tags', ['id' => 50, 'tag_key' => 'soon', 'label' => 'Soon', 'label_normalized' => 'soon', 'color' => 'style-red', 'group_id' => 5, 'follow_group_color' => 1, 'follow_group_icon' => 1, ...$stamps]);
        $groups = $this->service(TagGroupService::class);

        $writes = $this->writesOf(static fn(): Result => $groups->delete(5));

        self::assertConfirmListsTheWrites(DeletedTagGroup::cases(), $writes, [
            'tags.updated_at' => 'a stamp',
            'tags.color'      => 'the trigger writes the color the tag shows',
            'tags.icon'       => 'the trigger writes the icon the tag shows',
        ]);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM tag_groups WHERE id = 5'));
        self::assertSame(['color' => 'style-teal', 'icon' => 'star'], $this->db->querySingle('SELECT color, icon FROM tags WHERE id = 50', true), 'The tag stays as it showed.');
    }

    public function testRestoreBackupListsEveryPartOfTheConfigItReplaces(): void
    {
        $before = $this->configKeys();
        $notes = [];
        $backup = ['schema_version' => 4] + $this->config();
        self::assertIsArray($backup['global_config']);
        $backup['global_config'] = [
            ...$backup['global_config'],
            'minimum_log_level' => 'debug', 'task_log_level' => 'debug', 'skip_hidden' => false, 'mediainfo_workers' => 3, 'library_cache_size_mb' => 99,
            'scan.parallel_enrichment_processes' => 3, 'tasks.max_parallel_workers' => 3, 'tdarr_cache_ttl' => 120,
            'security_authentication_method' => 'forms', 'server.port' => 9999, 'trash_dir' => '/elsewhere', 'db_dir' => '/elsewhere', 'library_read_only' => true,
        ];
        $backup['path_mappings'] = ['client_filesystem' => 'linux', 'client_mounts' => ['/media' => 'M:/']];
        $backup['libraries'] = [['id' => 'library', 'name' => 'Kept', 'media_type' => 'movie', 'paths' => [['path' => $this->libraryPath]]]];
        $backup['connections'] = ['sonarr-1' => ['name' => 'Sonarr', 'type' => 'sonarr', 'address' => '127.0.0.1', 'port' => 1, 'api_key' => 'k', 'enabled' => false]];

        $applied = $this->service(ConfigRestoreSection::class)->apply((string) Json::encodeValue($backup), [], $notes);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame([], array_values(array_filter($notes, static fn(string $note): bool => str_contains($note, 'could not be applied'))));

        $after = $this->configKeys();
        $changed = array_keys(array_filter($after, static fn(string $value, string $key): bool => ($before[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));

        self::assertConfirmListsTheWrites(
            array_values(array_filter(RestoredBackup::cases(), static fn(RestoredBackup $part): bool => $part !== RestoredBackup::Database)),
            array_values(array_map(strval(...), $changed)),
            [],
        );
    }

    protected function definitionOverrides(): array
    {
        $supervisor = self::createStub(BackgroundSupervisor::class);
        $supervisor->method('ensureRunning')->willReturn(Result::successWithArray([]));
        $survey = self::createStub(TrashSurvey::class);
        $survey->method('delete')->willReturnCallback(self::everyCopyDeleted(...));

        return [BackgroundSupervisor::class => $supervisor, TrashSurvey::class => $survey];
    }

    /**
     * @param array<string, array{root: string, volume: string|null, paths: array<string, string>}> $questions
     * @return array<string, TrashSurveyAnswer>
     */
    private static function everyCopyDeleted(array $questions): array
    {
        $answers = [];
        foreach ($questions as $key => $question) {
            $answers[$key] = new TrashSurveyAnswer(TrashRootJudgment::PRESENT, outcomes: array_fill_keys(array_keys($question['paths']), TrashSurveyAnswer::DELETED));
        }

        return $answers;
    }

    /** @return array<mixed> */
    private function config(): array
    {
        $config = Json::decodeValue((string) file_get_contents($this->root . '/config.json'), $error);
        self::assertIsArray($config);

        return $config;
    }

    /** @return array<string, string> each key of config.json, with the keys of `global_config` apart, and its value */
    private function configKeys(): array
    {
        $keys = [];
        foreach ($this->config() as $key => $value) {
            if ($key === 'global_config') {
                self::assertIsArray($value);
                foreach ($value as $setting => $stored) {
                    $keys['config.global_config.' . $setting] = (string) Json::encodeValue($stored);
                }
                continue;
            }
            $keys['config.' . $key] = (string) Json::encodeValue($value);
        }
        // The libraries and the connections are rows, so they are read from the store.
        $stored = $this->service(StoredLibrariesAndConnections::class);
        $keys['libraries'] = (string) Json::encodeValue($stored->libraryEntries()->getValue());
        $keys['connections'] = (string) Json::encodeValue($stored->connectionEntries()->getValue());

        return $keys;
    }

    /**
     * @param \Closure(): Result<mixed> $action
     * @return list<string>
     */
    private function writesOf(\Closure $action): array
    {
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $result = null;
        $writes = WriteRecorder::during($this->db, static function () use ($action, &$result): void {
            $result = $action();
        });
        self::assertInstanceOf(Result::class, $result);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $writes;
    }
}
