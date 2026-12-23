<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Staging;

use App\Config\Cli\RunOptions;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\DeleteReason;
use App\Library\Restore\FileRestoreService;
use App\Library\Restore\RestoreCompletionQueue;
use App\Library\Services\LiveFileRegistrar;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckKind;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Plans\AcceptStagedOutputEntry;
use App\Tasks\Plans\AcceptStagedOutputPlan;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Manage\AcceptStagedOutput;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * Accepts a held split of a video with subtitle files beside it and restores the original,
 * through the real container, against real files and a migrated database. The split cut the
 * SubRip and the ASS file into the parts' subtitles and sent the VobSub pair to the trash whole,
 * as Split Multi-Episode Files does, and the restore undoes all of it: the original's subtitle
 * files come back from the trash with the video, the parts' subtitle files go to the trash with
 * the parts, and each New Subtitles row of the original's subtitles is in the state it had
 * before the split. The original's NFO file and thumbnail went to the trash with it as they were,
 * and they come back with it too.
 */
final class SplitSubtitlesRestoreTest extends ControllerDatabaseTest
{
    private const string ORIGINAL = 'Show - S01E01-E02.mkv';

    /** Each subtitle file of the original, with what it holds. */
    private const array SUBTITLES = [
        'Show - S01E01-E02.en.ass' => 'ass of both episodes',
        'Show - S01E01-E02.en.idx' => 'index of both episodes',
        'Show - S01E01-E02.en.srt' => 'srt of both episodes',
        'Show - S01E01-E02.en.sub' => 'pictures of both episodes',
    ];

    /** Each file named after the original that is no subtitle, with what it holds. */
    private const array OTHERS = [
        'Show - S01E01-E02-thumb.jpg' => 'thumbnail of both episodes',
        'Show - S01E01-E02.nfo'       => 'nfo of both episodes',
    ];

    private const array PARTS = ['Show - S01E01.mkv' => 'episode 1', 'Show - S01E02.mkv' => 'episode 2'];

    /** Each part's subtitle, with what it holds and the original's subtitle it was cut from. */
    private const array PART_SUBTITLES = [
        'Show - S01E01.en.ass' => ['ass of episode 1', 'Show - S01E01-E02.en.ass'],
        'Show - S01E01.en.srt' => ['srt of episode 1', 'Show - S01E01-E02.en.srt'],
        'Show - S01E02.en.ass' => ['ass of episode 2', 'Show - S01E01-E02.en.ass'],
        'Show - S01E02.en.srt' => ['srt of episode 2', 'Show - S01E01-E02.en.srt'],
    ];

    private string $folder;

    private int $originalId = 0;

    /** @var array<string, int> The `media_files` id of each subtitle of the original, by name. */
    private array $subtitleIds = [];

    #[\Override]
    protected function definitionOverrides(): array
    {
        $completion = self::createStub(RestoreCompletionQueue::class);
        $completion->method('queue')->willReturn(Result::successWithInt(1));

        return [
            LibraryRegistry::class        => FixedLibraryRegistry::withPaths([new LibraryPath($this->root . '/TV', 'tv', 1, null, false)]),
            MediaInfoService::class       => self::createStub(MediaInfoService::class),
            RestoreCompletionQueue::class => $completion,
        ];
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = $this->root . '/TV/Show/Season 01';
        mkdir($this->folder . '/.tmp', 0777, true);
        $this->insert('libraries', ['id' => 2, 'name' => 'TV']);
        $this->insert('library_paths', ['library_id' => 2, 'path' => $this->root . '/TV']);
        $this->originalId = $this->place(self::ORIGINAL, 'both episodes');
        foreach (self::SUBTITLES as $name => $bytes) {
            $this->subtitleIds[$name] = $this->place($name, $bytes);
        }
        foreach (self::OTHERS as $name => $bytes) {
            $this->place($name, $bytes);
        }
        // The SubRip was checked, the ASS file ignored, and the VobSub index waits as new.
        $this->listed('Show - S01E01-E02.en.srt');
        $this->checked('Show - S01E01-E02.en.srt', '2026-11-01 10:00:00');
        $this->listed('Show - S01E01-E02.en.ass', ignoredAt: '2026-11-02 10:00:00');
        $this->listed('Show - S01E01-E02.en.idx');
        $this->accept();
    }

    public function testAcceptLeavesThePartsAndTheirSubtitles(): void
    {
        $expected = self::PARTS;
        foreach (self::PART_SUBTITLES as $name => [$bytes]) {
            $expected[$name] = $bytes;
        }
        ksort($expected);

        self::assertSame($expected, $this->files());
    }

    public function testRestoreBringsTheOriginalsSubtitlesBackWithTheVideo(): void
    {
        $restored = $this->service(FileRestoreService::class)->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(self::folderOf(self::SUBTITLES), $this->files());
        foreach ($this->subtitleIds as $name => $id) {
            self::assertNull($this->db->querySingle('SELECT deleted_at FROM media_files WHERE id = ' . $id), $name . ' is live again under its own row');
        }
    }

    public function testRestoreSetsThePartsSubtitlesAsideAsItSetsThePartsAside(): void
    {
        $restored = $this->service(FileRestoreService::class)->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        foreach (self::PART_SUBTITLES as $name => [$bytes]) {
            $row = $this->db->querySingle(
                "SELECT f.deleted_reason, t.trashed_path FROM media_files f JOIN media_file_trash_entries t ON t.media_file_id = f.id
                  WHERE f.filename = '" . \SQLite3::escapeString($name) . "' ORDER BY f.id DESC LIMIT 1",
                true,
            );
            self::assertIsArray($row, $name . ' records where it went');
            self::assertSame(DeleteReason::ROLLED_BACK, $row['deleted_reason'] ?? null, $name);
            self::assertSame($bytes, (string) @file_get_contents(RowCast::string($row['trashed_path'] ?? null)), $name . ' is whole in the trash');
        }
    }

    /** The restore says which files came back with the video, the subtitle files first. */
    public function testRestoreSaysWhichFilesCameBackWithTheVideo(): void
    {
        $restored = $this->service(FileRestoreService::class)->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(
            'The subtitle files Show - S01E01-E02.en.ass, Show - S01E01-E02.en.idx, Show - S01E01-E02.en.srt, and Show - S01E01-E02.en.sub came back from the trash with it.'
            . ' The files named after it, Show - S01E01-E02-thumb.jpg and Show - S01E01-E02.nfo, came back from the trash too.',
            $restored->getValue()['subtitles'] ?? null,
        );
    }

    /**
     * An NFO file and a thumbnail a media manager wrote for a part since the split describe that
     * part alone, so the restore sets them aside with it and leaves none beside no video.
     */
    public function testRestoreSetsAsideThePartsOtherFilesWithThem(): void
    {
        $this->place('Show - S01E01.nfo', 'nfo of episode 1');
        $this->place('Show - S01E02-thumb.jpg', 'thumbnail of episode 2');

        $restored = $this->service(FileRestoreService::class)->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(self::folderOf(self::SUBTITLES), $this->files());
        foreach (['Show - S01E01.nfo', 'Show - S01E02-thumb.jpg'] as $name) {
            self::assertSame(
                DeleteReason::ROLLED_BACK,
                $this->db->querySingle("SELECT deleted_reason FROM media_files WHERE filename = '" . \SQLite3::escapeString($name) . "' ORDER BY id DESC LIMIT 1"),
                $name,
            );
        }
    }

    /**
     * A part put back from the trash after the restore comes back with the subtitle files and
     * the other files the restore set aside with it, so it is not left without its subtitles.
     */
    public function testAPartPutBackFromTheTrashBringsBackItsSubtitles(): void
    {
        $this->place('Show - S01E01.nfo', 'nfo of episode 1');
        $restore = $this->service(FileRestoreService::class);
        $restored = $restore->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));
        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        $partId = RowCast::int($this->db->querySingle("SELECT id FROM media_files WHERE filename = 'Show - S01E01.mkv' ORDER BY id DESC LIMIT 1"));

        $partBack = $restore->restore($partId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($partBack->isSuccess(), $partBack->getMessage());
        $expected = [
            ...self::folderOf(self::SUBTITLES),
            'Show - S01E01.mkv' => 'episode 1',
            'Show - S01E01.en.ass' => 'ass of episode 1',
            'Show - S01E01.en.srt' => 'srt of episode 1',
            'Show - S01E01.nfo' => 'nfo of episode 1',
        ];
        ksort($expected);
        self::assertSame($expected, $this->files());
        self::assertSame(
            'The subtitle files Show - S01E01.en.ass and Show - S01E01.en.srt came back from the trash with it.'
            . ' The file named after it, Show - S01E01.nfo, came back from the trash too.',
            $partBack->getValue()['subtitles'] ?? null,
        );
        foreach (['Show - S01E01.en.ass', 'Show - S01E01.en.srt', 'Show - S01E01.nfo'] as $name) {
            self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND filename = '" . \SQLite3::escapeString($name) . "'"), $name . ' is live again');
        }
    }

    /**
     * A subtitle file written beside a part after the last scan has no row yet, and the restore
     * gives it one and sets it aside with the part, so no subtitle stays beside no video.
     */
    public function testASubtitleOfAPartWithNoRowIsSetAsideWithThePart(): void
    {
        file_put_contents($this->folder . '/Show - S01E02.de.srt', 'german of episode 2');

        $restored = $this->service(FileRestoreService::class)->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(self::folderOf(self::SUBTITLES), $this->files());
        $row = $this->db->querySingle(
            "SELECT f.deleted_reason, t.trashed_path FROM media_files f JOIN media_file_trash_entries t ON t.media_file_id = f.id
              WHERE f.filename = 'Show - S01E02.de.srt' ORDER BY f.id DESC LIMIT 1",
            true,
        );
        self::assertIsArray($row, 'The subtitle records where it went');
        self::assertSame(DeleteReason::ROLLED_BACK, $row['deleted_reason'] ?? null);
        self::assertSame('german of episode 2', (string) @file_get_contents(RowCast::string($row['trashed_path'] ?? null)));
    }

    /**
     * A restore that cannot read the row of a subtitle added beside a part since the split moves
     * nothing, because putting the original back without setting that subtitle aside would
     * leave it beside no video.
     */
    public function testARestoreWhoseReadOfASubtitleAddedSinceFailsMovesNothing(): void
    {
        $addedId = $this->place('Show - S01E01.fr.srt', 'french of episode 1');
        $item = (int) $this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $addedId);
        // A row of that subtitle's item that cannot be read fails the read of a live file at its
        // path, and the restore reads no other file of that item that way.
        self::assertTrue($this->db->exec('ALTER TABLE media_entry_items RENAME TO answering_entry_items'));
        self::assertTrue($this->db->exec(
            'CREATE VIEW media_entry_items AS SELECT ' . $item . ' AS media_item_id, 0 AS media_entry_id, abs(-9223372036854775808) AS position',
        ));
        $before = $this->files();

        $restored = $this->service(FileRestoreService::class)->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertSame(
            [true, \App\Core\Models\ReaderMessage::DATABASE_ERROR, $before],
            [$restored->isFailure(), $restored->getMessage(), $this->files()],
        );
    }

    public function testEachNewSubtitlesRowIsAsItWasBeforeTheSplit(): void
    {
        $restored = $this->service(FileRestoreService::class)->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(
            [
                'Show - S01E01-E02.en.ass' => ['live' => 1, 'checked' => null, 'ignored' => '2026-11-02 10:00:00', 'reason' => 'new'],
                'Show - S01E01-E02.en.idx' => ['live' => 1, 'checked' => null, 'ignored' => null, 'reason' => 'new'],
                'Show - S01E01-E02.en.srt' => ['live' => 1, 'checked' => '2026-11-01 10:00:00', 'ignored' => null, 'reason' => 'new'],
            ],
            $this->originalRows(),
        );
    }

    /**
     * A restore that stopped after it moved the video back, before it changed the record, never
     * reached the subtitles, so the restore that finishes it brings them back.
     */
    public function testFinishingAStoppedRestoreBringsTheSubtitlesBack(): void
    {
        $trashed = RowCast::string($this->db->querySingle('SELECT trashed_path FROM media_file_trash_entries WHERE media_file_id = ' . $this->originalId));
        foreach (array_keys(self::PARTS) as $name) {
            self::assertTrue(unlink($this->folder . '/' . $name));
        }
        foreach (array_keys(self::PART_SUBTITLES) as $name) {
            self::assertTrue(unlink($this->folder . '/' . $name));
        }
        self::assertTrue(rename($trashed, $this->folder . '/' . self::ORIGINAL));

        $restored = $this->service(FileRestoreService::class)->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(self::folderOf(self::SUBTITLES), $this->files());
    }

    /** A subtitle of the original a person already put back stays as it is, and the video still comes back. */
    public function testASubtitleAlreadyBackIsLeftAsItIs(): void
    {
        $restore = $this->service(FileRestoreService::class);
        $first = $restore->restore($this->subtitleIds['Show - S01E01-E02.en.srt'], TrashFolder::of('FileRestoreSystemTask'));
        self::assertTrue($first->isSuccess(), $first->getMessage());

        $restored = $restore->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertSame(self::folderOf(self::SUBTITLES), $this->files());
    }

    /** A subtitle whose copy left the trash cannot come back, and the video and the others still do. */
    public function testASubtitleGoneFromTheTrashLeavesTheRestOfTheRestore(): void
    {
        $trashed = RowCast::string($this->db->querySingle('SELECT trashed_path FROM media_file_trash_entries WHERE media_file_id = ' . $this->subtitleIds['Show - S01E01-E02.en.ass']));
        self::assertTrue(unlink($trashed));

        $restored = $this->service(FileRestoreService::class)->restore($this->originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        $expected = self::SUBTITLES;
        unset($expected['Show - S01E01-E02.en.ass']);
        self::assertSame(self::folderOf($expected), $this->files());
    }

    /**
     * The folder as the restore leaves it: the original, these subtitles of it, and its other
     * files, by name.
     *
     * @param array<string, string> $subtitles
     * @return array<string, string>
     */
    private static function folderOf(array $subtitles): array
    {
        $files = [self::ORIGINAL => 'both episodes', ...$subtitles, ...self::OTHERS];
        ksort($files);

        return $files;
    }

    /** Writes a file a day old into the season's folder and registers it, returning its row's id. */
    private function place(string $name, string $bytes): int
    {
        $path = $this->folder . '/' . $name;
        file_put_contents($path, $bytes);
        // A file modified a moment ago may still be being written, and defers the run.
        touch($path, time() - 86400);
        $row = $this->service(LiveFileRegistrar::class)->register($path, $this->root . '/TV/Show');
        $id = RowCast::int($row['media_file_id'] ?? null);
        self::assertGreaterThan(0, $id, $name);

        return $id;
    }

    /** Marks a listed subtitle as checked on the original, as a person does on the page, at this time. */
    private function checked(string $name, string $at): void
    {
        $row = RowCast::int($this->db->querySingle('SELECT id FROM media_new_subtitles WHERE media_file_id = ' . $this->subtitleIds[$name]));
        self::assertSame(1, $this->service(SubtitleChecks::class)->markChecked([$row], SubtitleCheckKind::Marked)->getValue());
        self::assertTrue($this->db->exec("UPDATE media_subtitle_checks SET checked_at = '{$at}'"));
        self::assertTrue($this->db->exec("UPDATE media_new_subtitles SET checked_at = '{$at}' WHERE id = {$row}"));
    }

    /** Lists a subtitle of the original on the New Subtitles page, waiting or ignored. */
    private function listed(string $name, ?string $ignoredAt = null): void
    {
        $id = $this->subtitleIds[$name];
        $this->insert('media_new_subtitles', [
            'media_item_id' => RowCast::int($this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $id)),
            'media_file_id' => $id,
            'subtitle_hash' => 'hash-' . $name,
            'source_kind'   => 'scan',
            'reason_kind'   => 'new',
            'listed_at'     => '2026-10-31 10:00:00',
            'ignored_at'    => $ignoredAt,
        ]);
    }

    /** Holds the split as the task does, then runs the Accept Staged Output task over it. */
    private function accept(): void
    {
        $original = $this->folder . '/' . self::ORIGINAL;
        $trash = $this->service(TrashPathProvider::class);
        $files = [];
        $index = 0;
        foreach (self::PARTS as $name => $bytes) {
            $temp = $this->folder . '/.tmp/part' . ++$index . '.mkv';
            file_put_contents($temp, $bytes);
            $files[] = new StagedFile($temp, $this->folder . '/' . $name, StagedFileRole::Part, OutputKind::AddIndependent, 0.0, 60.0);
        }
        foreach (self::PART_SUBTITLES as $name => [$bytes, $from]) {
            $temp = $this->folder . '/.tmp/' . $name;
            file_put_contents($temp, $bytes);
            $files[] = new StagedFile($temp, $this->folder . '/' . $name, StagedFileRole::PartSidecar, OutputKind::AddIndependent, fromPath: $this->folder . '/' . $from);
        }
        $archive = $trash->getTrashFile($original, TrashFolder::of('MoveToTrash'));
        self::assertTrue($archive->isSuccess(), $archive->getMessage());
        $files[] = new StagedFile($original, $archive->getValue(), StagedFileRole::Archive, OutputKind::Trash);
        foreach ([...array_keys(self::SUBTITLES), ...array_keys(self::OTHERS)] as $name) {
            $subtitleArchive = $trash->getTrashFile($this->folder . '/' . $name, TrashFolder::of('MoveToTrash'));
            self::assertTrue($subtitleArchive->isSuccess(), $subtitleArchive->getMessage());
            $files[] = new StagedFile($this->folder . '/' . $name, $subtitleArchive->getValue(), StagedFileRole::Archive, OutputKind::TrashConsumed);
        }

        $taskKey = TaskKeys::of(SplitMultiEpisodeFile::class);
        $this->insert('jobs', ['id' => 1, 'task_key' => $taskKey, 'status' => 'completed']);
        $this->insert('jobs', ['id' => 2, 'task_key' => TaskKeys::of(AcceptStagedOutput::class), 'status' => 'running']);
        $staged = $this->service(StagedOutputRepository::class)
            ->stage(1, $taskKey, $this->originalId, $original, (int) filesize($original), (int) filemtime($original), $files, FileReport::summary('Split into 2 parts'), 1);
        self::assertTrue($staged->isSuccess(), $staged->getMessage());

        $plan = AcceptStagedOutputPlan::fromArray([
            'version'        => 1,
            'staging_job_id' => 1,
            'entries'        => [['media_file_id' => $this->originalId, 'path' => $original, 'staged_id' => $staged->getValue()]],
        ]);
        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        $this->service(TaskPlanRegistry::class)->initialize($plan->getValue(), [$original => new AcceptStagedOutputEntry($this->originalId, $original, $staged->getValue())]);
        $this->service(RunOptions::class)->setScriptDefaults(['files' => [$original], 'include_extensions' => []]);
        $this->service(BatchProcessorFactory::class)->create($this->service(AcceptStagedOutput::class))->run(2);
    }

    /** @return array<string, string> Each file of the folder by name, with what it holds. */
    private function files(): array
    {
        $files = [];
        foreach (scandir($this->folder) ?: [] as $name) {
            if (is_file($this->folder . '/' . $name)) {
                $files[$name] = (string) file_get_contents($this->folder . '/' . $name);
            }
        }
        ksort($files);

        return $files;
    }

    /**
     * The New Subtitles rows of the original's subtitles, by name, each with whether its file is
     * live and the state it is in.
     *
     * @return array<string, array{live: int, checked: mixed, ignored: mixed, reason: mixed}>
     */
    private function originalRows(): array
    {
        $rows = [];
        $result = $this->db->query(
            'SELECT f.filename, f.file_path, f.deleted_at IS NULL AS live, n.checked_at, n.ignored_at, n.reason_kind
               FROM media_new_subtitles n JOIN media_files f ON f.id = n.media_file_id ORDER BY f.filename',
        );
        self::assertNotFalse($result);
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $name = RowCast::string($row['filename'] ?? null);
            if (!array_key_exists($name, self::SUBTITLES) || dirname(PathNormalizer::normalize(RowCast::string($row['file_path'] ?? null))) !== $this->folder) {
                continue;
            }
            $rows[$name] = ['live' => RowCast::int($row['live'] ?? null), 'checked' => $row['checked_at'], 'ignored' => $row['ignored_at'], 'reason' => $row['reason_kind']];
        }

        return $rows;
    }
}
