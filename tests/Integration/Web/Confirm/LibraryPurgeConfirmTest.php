<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Confirm;

use App\Core\Background\BackgroundSupervisor;
use App\Core\Models\Result;
use App\Library\Cleanup\LibraryDataPurger;
use App\Library\Services\LibrariesAndConnectionsSave;
use App\Web\Confirm\RemovedLibraryData;
use App\Web\Confirm\ScannedData;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Confirm\AssertsConsequences;
use Tests\Support\Confirm\WriteRecorder;
use Tests\Support\Web\ControllerDatabaseTest;

/** The purge and delete dialogs of Settings, Libraries and Settings, Database list what their actions take. */
final class LibraryPurgeConfirmTest extends ControllerDatabaseTest
{
    use AssertsConsequences;

    /** A purge writes these and the reader loses nothing by it. */
    private const array PURGE_UNLISTED = [
        'library_file_generations.generation' => 'a cache version',
        'app_table_changes.changes' => 'a cache version',
        'cache_episode_order_groups' => 'a cache, which marks each series the write can move as owed a new grouping',
        'media_file_trash_entries' => 'a trash entry stays and takes its file facts from the purged row',
        'runtime.job_listed_files.job_file_id' => 'a run keeps its list row only while the row it points at stays',
        'media_titles.added_at' => 'a trigger recomputes it while the title is deleted',
        'nfo_entries.media_entry_id' => 'a foreign key clears it with the episode, and the rows of a purged title are deleted',
        'nfo_people.person_id' => 'a foreign key clears the link to a person the purge deletes, and no scan writes one',
        'media_items.video_item_id' => 'a foreign key clears the video a side file\'s line names when the purge deletes the video\'s line, and the side file keeps its own line',
        'media_items.part_number' => 'a trigger keeps a side file\'s line on the part of the video it names, and the purge changes no part',
        'media_items.extra_key' => 'a trigger keeps a side file\'s line on the extra of the video it names, and the purge changes no extra',
        'media_items.media_title_extra_id' => 'a trigger keeps a side file\'s line on the extra of the video it names, and the purge changes no extra',
        'media_items.updated_at' => 'a trigger dates the side file\'s line it keeps on its video\'s part and extra',
        'media_subtitle_checks.media_item_id' => 'a trigger keeps a check on the line of the subtitle it names when the purge deletes the line of the subtitle\'s video, so a kept subtitle stays checked',
        'media_new_subtitles.media_item_id' => 'a trigger keeps a row of the New Subtitles page on the line of its subtitle when the purge deletes the line of the subtitle\'s video',
    ];

    /** The writes of a side file's line that only a purge that deletes lines can make. */
    private const array SIDE_FILE_LINES = [
        'media_items.video_item_id' => true, 'media_items.part_number' => true, 'media_items.extra_key' => true, 'media_items.media_title_extra_id' => true,
        'media_items.updated_at' => true, 'media_subtitle_checks.media_item_id' => true, 'media_new_subtitles.media_item_id' => true,
    ];

    /** A purge that removes titles writes these to the Title History of what it keeps, and the reader loses nothing by it. */
    private const array TITLES_GONE_UNLISTED = [
        'media_titles.merged_into_id' => 'a title merged into a purged title stays, as a title of its own',
        'media_title_events.other_title_id' => 'a Title History row that named a purged title names none',
        'media_title_events.actor' => 'the Title History rows the purge writes say Tabularr made them',
        'media_title_events.job_id' => 'the Title History rows the purge writes say Tabularr made them',
        'media_title_events.part_of' => 'the Title History rows the purge writes say Tabularr made them',
    ];

    /** A title the purge keeps that its files dated, which a trigger dates again from the files it keeps. */
    private const string DATED_AGAIN = 'a title dated by its files is dated again by the files it keeps, and the files come back with their date';

    /** @return iterable<string, array{string}> */
    public static function purges(): iterable
    {
        yield 'a library' => ['library'];
        yield 'a path' => ['path'];
    }

    #[DataProvider('purges')]
    public function testPurgeScannedDataListsWhatItDeletes(string $scope): void
    {
        $this->seedAWholeTitle();
        $purger = $this->service(LibraryDataPurger::class);

        $writes = $this->writesOf(fn(): Result => $scope === 'path' ? $purger->purgeByPath($this->libraryPath) : $purger->purgeByLibrary(1));

        self::assertConfirmListsTheWrites(ScannedData::cases(), $writes, [...self::PURGE_UNLISTED, ...self::TITLES_GONE_UNLISTED]);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_titles'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_title_tags'), 'A tag a person added goes with its title.');
        self::assertFileExists($this->libraryPath . '/Example/episode.mkv');
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM libraries WHERE deleted_at IS NULL'));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_trash_entries'), 'A trash entry stays.');
    }

    public function testPurgeOrphanedFilesListsWhatItDeletesAndKeepsTheTitles(): void
    {
        $this->seedAWholeTitle();
        $this->db->exec("UPDATE library_paths SET path = '{$this->root}/Elsewhere'");

        $writes = $this->writesOf(fn(): Result => $this->service(LibraryDataPurger::class)->purgeOrphanedFiles());

        self::assertConfirmListsTheWrites(ScannedData::ofFiles(), $writes, [
            ...array_diff_key(self::PURGE_UNLISTED, ['nfo_entries.media_entry_id' => true, 'nfo_people.person_id' => true, ...self::SIDE_FILE_LINES]),
            'media_titles.added_at' => self::DATED_AGAIN,
        ]);
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_titles'));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_title_tags'));
    }

    public function testPurgeOrphanedFilesWithAMisfiledTitleListsTheTitleToo(): void
    {
        $this->seedAWholeTitle();
        $this->db->exec("UPDATE media_titles SET title_path = ''");

        $writes = $this->writesOf(fn(): Result => $this->service(LibraryDataPurger::class)->purgeOrphanedFiles());

        self::assertConfirmListsTheWrites(ScannedData::ofTitles(), $writes, [...self::PURGE_UNLISTED, ...self::TITLES_GONE_UNLISTED]);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_titles'));
    }

    public function testRemoveEmptyTitlesListsWhatItDeletes(): void
    {
        $this->seedAWholeTitle();
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-01-01 00:00:00', deleted_reason = 'moved'");

        // The title holds a manual tag, so it goes only when checked.
        $writes = $this->writesOf(fn(): Result => $this->service(LibraryDataPurger::class)->purgeTitlesEmptiedByMoves([1]));

        self::assertConfirmListsTheWrites(ScannedData::ofTitles(), $writes, [...self::PURGE_UNLISTED, ...self::TITLES_GONE_UNLISTED]);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_titles'));
    }

    public function testRemoveEmptyTitlesKeepsATitleHoldingAPersonsTagUnlessChecked(): void
    {
        $this->seedAWholeTitle();
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-01-01 00:00:00', deleted_reason = 'moved'");

        $result = $this->service(LibraryDataPurger::class)->purgeTitlesEmptiedByMoves();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_titles'));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_title_tags'));
    }

    public function testDeletingALibraryListsWhatGoesAway(): void
    {
        $this->seedAWholeTitle();

        $writes = $this->writesOf(fn(): Result => $this->service(LibrariesAndConnectionsSave::class)->saveLibraries([]));

        self::assertConfirmListsTheWrites(RemovedLibraryData::cases(), $writes, [
            'cache_versions' => 'a cache version',
            'libraries.updated_at' => 'a timestamp',
            'library_file_generations.generation' => 'a cache version',
            'app_table_changes.changes' => 'a cache version',
            'cache_episode_order_groups' => 'a cache, which marks each series the write can move as owed a new grouping',
            'library_paths.updated_at' => 'a timestamp',
            'media_titles.added_at' => self::DATED_AGAIN,
        ]);
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_titles'), 'Titles stay.');
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_title_tags'), 'Tags stay.');
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM media_file_events'), 'File history stays.');
        self::assertFileExists($this->libraryPath . '/Example/episode.mkv');
    }

    protected function definitionOverrides(): array
    {
        $supervisor = self::createStub(BackgroundSupervisor::class);
        $supervisor->method('ensureRunning')->willReturn(Result::successWithArray([]));

        return [BackgroundSupervisor::class => $supervisor];
    }

    /**
     * @param \Closure(): Result<mixed> $action
     * @return list<string>
     */
    private function writesOf(\Closure $action): array
    {
        $result = null;
        $writes = WriteRecorder::during($this->db, static function () use ($action, &$result): void {
            $result = $action();
        });
        self::assertInstanceOf(Result::class, $result);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $writes;
    }

    /** One title with a season, an episode, a tag, a history event, and a trashed file. */
    private function seedAWholeTitle(): void
    {
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        self::assertTrue($this->db->exec("UPDATE library_paths SET first_scanned_at = '2026-01-01 00:00:00'"));
        $this->insert('media_volumes', ['id' => 1, 'media_title_id' => 1, 'number' => 1, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->insert('media_entries', ['id' => 1, 'media_title_id' => 1, 'media_volume_id' => 1, 'number' => 1, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->insert('media_entry_items', ['media_entry_id' => 1, 'media_item_id' => $this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = 1'), 'media_title_id' => 1, 'created_at' => '2026-01-01 00:00:00']);
        $this->insert('tags', ['id' => 1, 'tag_key' => 'mine', 'label' => 'Mine', 'label_normalized' => 'mine', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->insert('media_title_tags', ['media_title_id' => 1, 'tag_id' => 1, 'source_kind' => 'person', 'source_key' => '', 'changed_at' => '2026-01-01 00:00:00']);
        $this->insert('media_file_events', ['media_file_id' => 1, 'kind' => 'modified']);
        $this->insert('media_file_trash_entries', ['media_file_id' => 2, 'trashed_path' => $this->root . '/trash/old.mkv']);
    }
}
