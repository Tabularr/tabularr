<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Restore;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\TrashCopy;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashCopyTrack;
use App\Library\Models\MediaFile;
use App\Library\Restore\BackupCopyRestorer;
use App\Library\Restore\FileRestoreService;
use App\MediaProcessing\Subtitles\Extraction\ExtractedSubtitlePathPlanner;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TitleTagPolicyFixture;
use Tests\Support\TrashLocationsFactory;

/**
 * A backup copy goes back to its path, or a track becomes a sidecar named by its record. A file
 * at the destination moves to the trash and is recorded, so nothing is overwritten.
 */
final class BackupCopyRestorerTest extends TestCase
{
    use UnreadableMediaFiles;
    use CreatesTemporaryDirectories;

    /** The safety policies of a test that has one, set before the subject is built. */
    private ?\App\Library\TitleTags\TitleTagPolicyService $titleTagPolicies = null;

    private SqliteConnection $db;
    private string $base;
    private string $trashDir;
    private string $libraryDir;
    private string $video;

    protected function setUp(): void
    {
        $this->base = PathNormalizer::normalize($this->createTemporaryDirectory('backup-restore'));
        $this->trashDir = $this->base . '/trash';
        $this->libraryDir = $this->base . '/lib/Film';
        mkdir($this->trashDir . '/Task', 0777, true);
        mkdir($this->libraryDir, 0777, true);
        $this->video = $this->libraryDir . '/Film.mkv';
        file_put_contents($this->video, 'video');

        $this->db = new SqliteConnection(':memory:');
        $this->db->enableExceptions(true);
        $this->db->exec(<<<'SQL'
            CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT NOT NULL);
            CREATE TABLE libraries (id INTEGER PRIMARY KEY, deleted_at TEXT);
            CREATE TABLE library_paths (id INTEGER PRIMARY KEY, library_id INTEGER NOT NULL, path TEXT NOT NULL, deleted_at TEXT);
            CREATE TABLE media_file_trash_entries (media_file_id INTEGER PRIMARY KEY, trashed_path TEXT NOT NULL, deleted_at TEXT);
            CREATE TABLE jobs (id INTEGER PRIMARY KEY);
            SQL);
        $this->db->exec(CurrentSchema::taskTrashCopiesDdl());
        $this->db->exec(CurrentSchema::stagedOutputRejectionsDdl());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testACopyWithAPathGoesBackAndItsRowGoes(): void
    {
        $sidecar = $this->libraryDir . '/Film.en.srt';
        $copy = $this->copy(TrashCopyRole::ORIGINAL_SUBTITLE, 'Task/Film.en.ORIGINAL.srt.trashed', 'old', $sidecar);

        $result = $this->restorer()->restore($copy, 7, 'task', TrashFolder::of('BackupCopyRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['restored_path' => $sidecar, 'displaced_path' => null], $result->getValue());
        self::assertSame('old', file_get_contents($sidecar));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM task_trash_copies'));
        self::assertDirectoryDoesNotExist($this->trashDir . '/Task', 'The folder the copy left is pruned.');
    }

    public function testAFileAtTheDestinationGoesToTheTrashAndIsRecordedAsReplaced(): void
    {
        $sidecar = $this->libraryDir . '/Film.en.srt';
        file_put_contents($sidecar, 'current');
        $copy = $this->copy(TrashCopyRole::ORIGINAL_SUBTITLE, 'Task/Film.en.ORIGINAL.srt.trashed', 'old', $sidecar);

        $result = $this->restorer()->restore($copy, 7, 'restore-key', TrashFolder::of('BackupCopyRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('old', file_get_contents($sidecar));
        $aside = $this->trashDir . '/BackupCopyRestoreSystemTask/Film.en.srt.trashed';
        self::assertSame('current', file_get_contents($aside));
        self::assertSame(
            [TrashCopyRole::REPLACED, $aside, $sidecar, 7, 'restore-key', 7],
            $this->onlyCopy(),
        );
    }

    /** A policy keeps the file at the destination, and a copy with nothing in its way still goes back. */
    public function testAProtectedFileAtTheDestinationRefusesTheCopy(): void
    {
        $sidecar = $this->libraryDir . '/Film.en.srt';
        $copy = $this->copy(TrashCopyRole::ORIGINAL_SUBTITLE, 'Task/Film.en.ORIGINAL.srt.trashed', 'old', $sidecar);
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect($sidecar);
        $this->titleTagPolicies = $fixture->service;

        self::assertSame($sidecar, $this->restorer()->check($copy)->destination);
        file_put_contents($sidecar, 'current');
        self::assertSame('This copy cannot be restored: the safety policy "Keep it" protects the file it would replace.', $this->restorer()->check($copy)->refusal);
        self::assertTrue($this->restorer()->restore($copy, 7, 'restore-key', TrashFolder::of('BackupCopyRestoreSystemTask'))->isFailure());
        self::assertSame('current', file_get_contents($sidecar));
    }

    public function testATrackIsNamedAsExtractSubtitlesNamesOneAndKeepsItsFormat(): void
    {
        $track = (new TrashCopyTrack('eng', 'ass', false, true))->toJson();
        $copy = $this->copy(TrashCopyRole::EXTRACTED_SUBTITLE, 'Task/Film.eng.ORIGINAL.ass.trashed', 'track', null, $track, 2);

        $check = $this->restorer()->check($copy);

        self::assertSame($this->libraryDir . '/Film.en.sdh.ass', $check->destination, $check->refusal);
    }

    public function testATrackWithNoRecordIsNamedFromTheCopyWithoutItsMarker(): void
    {
        $copy = $this->copy(TrashCopyRole::CLEANED_SUBTITLE, 'Task/Film.en.CLEANED_2.srt.trashed', 'track');

        self::assertSame($this->libraryDir . '/Film.en.srt', $this->restorer()->check($copy)->destination);
    }

    /** A run that replaced its video ended the row the copy names, so the track follows the file. */
    public function testATrackGoesBesideTheVersionThatReplacedItsVideo(): void
    {
        $renamed = $this->libraryDir . '/Film [CMv1].mkv';
        file_put_contents($renamed, 'new');
        $copy = $this->copy(TrashCopyRole::EXTRACTED_SUBTITLE, 'Task/Film.ORIGINAL.srt.trashed', 'track', null, (new TrashCopyTrack('eng', 'srt', false, false))->toJson(), 2);

        $check = $this->restorer(file: $this->mediaFile($this->video, '2026-11-01 10:00:00'), successor: $this->mediaFile($renamed, null))->check($copy);

        self::assertSame($this->libraryDir . '/Film [CMv1].en.srt', $check->destination, $check->refusal);
    }

    public function testATrackWithAnEndedVideoAndNoReplacementIsRefused(): void
    {
        $copy = $this->copy(TrashCopyRole::EXTRACTED_SUBTITLE, 'Task/a.srt.trashed', 'track');

        self::assertStringContainsString('nowhere to go', $this->restorer(file: $this->mediaFile($this->video, '2026-11-01 10:00:00'))->check($copy)->refusal);
    }

    public function testATrackNeedsItsVideo(): void
    {
        unlink($this->video);
        $copy = $this->copy(TrashCopyRole::EXTRACTED_SUBTITLE, 'Task/a.srt.trashed', 'track');

        self::assertSame(
            'The video this track came from is no longer at ' . $this->video . ', so the track has nowhere to go.',
            $this->restorer()->check($copy)->refusal,
        );
    }

    public function testAFixedAudioTrackPointsToTheOriginalCopy(): void
    {
        $copy = $this->copy(TrashCopyRole::FIXED_AUDIO, 'Task/Film.FIXED.ac3.trashed', 'audio');
        $restorer = $this->restorer();

        self::assertSame(
            'The original copy of this file is no longer in the trash, so the audio fix cannot be undone from here.',
            $restorer->check($copy)->refusal,
        );

        $this->db->exec("INSERT INTO media_file_trash_entries VALUES (5, '{$this->trashDir}/Task/Film.mkv.trashed', NULL)");

        self::assertSame(
            'To undo the audio fix, restore Film.mkv, the original copy of this file.',
            $restorer->check($copy)->refusal,
        );
        self::assertNull($restorer->check($copy)->destination);
    }

    public function testAPurgedFileOffersNoRestore(): void
    {
        $copy = $this->copy(TrashCopyRole::ORIGINAL_SUBTITLE, 'Task/a.srt.trashed', 'x', $this->libraryDir . '/a.srt');
        $audio = $this->copy(TrashCopyRole::FIXED_AUDIO, 'Task/a.FIXED.ac3.trashed', 'x');

        self::assertStringContainsString('library data was purged', $this->restorer(purged: true)->check($copy)->refusal);
        self::assertStringContainsString('library data was purged', $this->restorer(purged: true)->check($audio)->refusal, 'The original copy it would name cannot be restored either.');
    }

    /** A copy whose file the database did not answer about stays in the trash and says why. */
    public function testACopyWhoseFileReadFailsIsRefusedAsTheDatabaseNotAnswering(): void
    {
        $copy = $this->copy(TrashCopyRole::ORIGINAL_SUBTITLE, 'Task/a.srt.trashed', 'x', $this->libraryDir . '/a.srt');
        $restorer = $this->restorer(unreadable: true);

        self::assertSame(
            [true, true, false],
            [str_starts_with($restorer->check($copy)->refusal, 'The database did not answer'), str_starts_with($restorer->checkRecord($copy)->refusal, 'The database did not answer'), is_file($this->libraryDir . '/a.srt')],
        );
    }

    /** A copy found in the trash, or one whose run knew no library file, says so rather than blaming a purge. */
    public function testACopyOfNoKnownFileSaysSo(): void
    {
        $copy = $this->copy(TrashCopyRole::FOUND, 'Task/b.mkv.trashed', 'x', $this->libraryDir . '/b.mkv');
        $this->db->exec('UPDATE task_trash_copies SET media_file_id = 0 WHERE id = ' . $copy->id);
        $found = new \App\Library\Files\TrashCopy($copy->id, 0, $copy->sourcePath, $copy->libraryRoot, $copy->jobId, $copy->taskKey, $copy->role, $copy->trashPath, $copy->originalPath, $copy->track, $copy->trackJson, $copy->fileSize, $copy->createdAt);

        self::assertSame(BackupCopyRestorer::NO_FILE, $this->restorer()->check($found)->refusal);
        self::assertSame(BackupCopyRestorer::NO_FILE, $this->restorer()->checkRecord($found)->refusal);
    }

    public function testACopyWithNoPathThatIsNotATrackHasNowhereToGo(): void
    {
        $copy = $this->copy(TrashCopyRole::REPLACED, 'Task/a.mkv.trashed', 'x');

        self::assertStringContainsString('nowhere to go back to', $this->restorer()->check($copy)->refusal);
    }

    public function testLibraryAccessRefusesAndNothingMoves(): void
    {
        $sidecar = $this->libraryDir . '/Film.en.srt';
        $copy = $this->copy(TrashCopyRole::ORIGINAL_SUBTITLE, 'Task/a.srt.trashed', 'x', $sidecar);

        $result = $this->restorer(policy: FixedWritePolicy::readOnlyUnder([$this->base . '/lib']))->restore($copy, 7, 'task', TrashFolder::of('BackupCopyRestoreSystemTask'));

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('This copy cannot be restored:', $result->getMessage());
        self::assertFileDoesNotExist($sidecar);
        self::assertFileExists($this->trashDir . '/Task/a.srt.trashed');
    }

    public function testACopyGoneFromTheTrashIsRefused(): void
    {
        $copy = $this->copy(TrashCopyRole::ORIGINAL_SUBTITLE, 'Task/a.srt.trashed', 'x', $this->libraryDir . '/a.srt');
        unlink($this->trashDir . '/Task/a.srt.trashed');

        self::assertSame('The copy is no longer in the trash.', $this->restorer()->check($copy)->refusal);
    }

    public function testAnUnreachableLibraryIsRefused(): void
    {
        $copy = $this->copy(TrashCopyRole::ORIGINAL_SUBTITLE, 'Task/a.srt.trashed', 'x', $this->libraryDir . '/a.srt', root: $this->base . '/offline');

        self::assertStringContainsString('is not reachable', $this->restorer()->check($copy)->refusal);
    }

    public function testAFailedMoveBringsTheDisplacedFileBack(): void
    {
        $sidecar = $this->libraryDir . '/Film.en.srt';
        file_put_contents($sidecar, 'current');
        $copy = $this->copy(TrashCopyRole::ORIGINAL_SUBTITLE, 'Task/a.srt.trashed', 'old', $sidecar);

        $result = $this->restorer(transfer: FileTransferFactory::crossDeviceRefusingCopyFrom([$this->trashDir . '/Task/a.srt.trashed']))->restore($copy, 7, 'task', TrashFolder::of('BackupCopyRestoreSystemTask'));

        self::assertTrue($result->isFailure());
        self::assertSame('current', file_get_contents($sidecar));
        self::assertFileExists($this->trashDir . '/Task/a.srt.trashed');
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM task_trash_copies'));
    }

    /**
     * When the copy cannot move in and the displaced file cannot move back, the displaced file
     * stays in the trash with a record of its own, so the page lists it and Restore reaches it.
     */
    public function testADisplacedFileThatCannotGoBackKeepsItsRecord(): void
    {
        $sidecar = $this->libraryDir . '/Film.en.srt';
        file_put_contents($sidecar, 'current');
        $copy = $this->copy(TrashCopyRole::ORIGINAL_SUBTITLE, 'Task/a.srt.trashed', 'old', $sidecar);
        $aside = $this->trashDir . '/BackupCopyRestoreSystemTask/Film.en.srt.trashed';

        $result = $this->restorer(transfer: FileTransferFactory::crossDeviceRefusingCopyFrom([$this->trashDir . '/Task/a.srt.trashed', $aside]))->restore($copy, 7, 'task', TrashFolder::of('BackupCopyRestoreSystemTask'));

        self::assertTrue($result->isFailure());
        self::assertSame('current', file_get_contents($aside));
        self::assertSame(
            [[TrashCopyRole::ORIGINAL_SUBTITLE, $this->trashDir . '/Task/a.srt.trashed'], [TrashCopyRole::REPLACED, $aside]],
            array_map(static fn(array $row): array => [$row[0], $row[1]], $this->allCopies()),
        );
    }

    /**
     * A copy or a file at its destination with the read-only attribute is refused before either
     * moves on Windows, so the file at the destination is never copied to the trash on another
     * drive and back again.
     */
    #[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Windows')]
    #[\PHPUnit\Framework\Attributes\DataProvider('readOnlyEnds')]
    public function testAReadOnlyFileOnEitherEndIsRefusedBeforeAnyByteIsCopied(string $readOnly): void
    {
        $sidecar = $this->libraryDir . '/Film.en.srt';
        file_put_contents($sidecar, 'current');
        $copy = $this->copy(TrashCopyRole::ORIGINAL_SUBTITLE, 'Task/a.srt.trashed', 'old', $sidecar);
        $attributed = $readOnly === 'backup copy' ? $this->trashDir . '/Task/a.srt.trashed' : $sidecar;
        chmod($attributed, 0444);
        $chunks = 0;
        $transfer = FileTransferFactory::crossDeviceWritingWith(static function ($handle, string $chunk) use (&$chunks): int|false {
            $chunks++;

            return fwrite($handle, $chunk);
        });

        try {
            $result = $this->restorer(transfer: $transfer)->restore($copy, 7, 'task', TrashFolder::of('BackupCopyRestoreSystemTask'));
        } finally {
            chmod($attributed, 0666);
        }

        self::assertTrue($result->isFailure());
        self::assertStringContainsString($attributed . ' has the read-only attribute', $result->getMessage());
        self::assertStringNotContainsString("\n", $result->getMessage(), 'the log line stays in the cause');
        self::assertSame(0, $chunks, 'no byte was copied');
        self::assertSame(['current', 'old'], [file_get_contents($sidecar), file_get_contents($this->trashDir . '/Task/a.srt.trashed')]);
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM task_trash_copies'));
    }

    /** @return iterable<string, array{string}> */
    public static function readOnlyEnds(): iterable
    {
        yield 'backup copy' => ['backup copy'];
        yield 'file at the destination' => ['file at the destination'];
    }

    public function testADryRunMovesNothing(): void
    {
        $sidecar = $this->libraryDir . '/Film.en.srt';
        $copy = $this->copy(TrashCopyRole::ORIGINAL_SUBTITLE, 'Task/a.srt.trashed', 'old', $sidecar);

        $result = $this->restorer(options: new RunOptions(['dry-run' => true]))->restore($copy, 7, 'task', TrashFolder::of('BackupCopyRestoreSystemTask'));

        self::assertTrue($result->isDryRunNoOp());
        self::assertFalse($result->isFailure());
        self::assertFileDoesNotExist($sidecar);
    }

    /**
     * The record's check is what the Trash page draws from, so it answers from the record alone.
     * A copy gone from the trash and a library that is not reachable are the task's to find,
     * and the record's refusals are the same sentences the full check gives.
     */
    public function testTheRecordCheckReadsTheRecordAndNoDisk(): void
    {
        $sidecar = $this->libraryDir . '/a.srt';
        $gone = $this->copy(TrashCopyRole::ORIGINAL_SUBTITLE, 'Task/a.srt.trashed', 'x', $sidecar, root: $this->base . '/offline');
        unlink($this->trashDir . '/Task/a.srt.trashed');
        $track = $this->copy(TrashCopyRole::EXTRACTED_SUBTITLE, 'Task/b.srt.trashed', 'track');
        $replaced = $this->copy(TrashCopyRole::REPLACED, 'Task/c.mkv.trashed', 'x');
        $audio = $this->copy(TrashCopyRole::FIXED_AUDIO, 'Task/Film.FIXED.ac3.trashed', 'audio');
        $restorer = $this->restorer();

        self::assertSame([$sidecar, ''], [$restorer->checkRecord($gone)->destination, $restorer->checkRecord($gone)->refusal]);
        self::assertSame([$this->video, ''], [$restorer->checkRecord($track)->destination, $restorer->checkRecord($track)->refusal], 'A track reads its video until the task names the sidecar.');
        self::assertSame($restorer->check($replaced)->refusal, $restorer->checkRecord($replaced)->refusal);
        self::assertSame($restorer->check($audio)->refusal, $restorer->checkRecord($audio)->refusal);
        self::assertStringContainsString('library data was purged', $this->restorer(purged: true)->checkRecord($gone)->refusal);
    }

    private function copy(
        string $role,
        string $relative,
        string $content,
        ?string $originalPath = null,
        ?string $trackJson = null,
        ?int $track = null,
        ?string $root = null,
    ): TrashCopy {
        $path = $this->trashDir . '/' . $relative;
        file_put_contents($path, $content);
        $stmt = $this->db->prepare(
            'INSERT INTO task_trash_copies (media_file_id, source_path, library_root, job_id, task_key, role, trash_path, original_path, track, track_json, created_at)
             VALUES (5, :source, :root, 1, :task, :role, :path, :original, :track, :json, :at)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':source', $this->video, SQLITE3_TEXT);
        $stmt->bindValue(':root', $root, $root === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':task', 'task', SQLITE3_TEXT);
        $stmt->bindValue(':role', $role, SQLITE3_TEXT);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':original', $originalPath, $originalPath === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':track', $track, $track === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':json', $trackJson, $trackJson === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':at', '2026-11-01 10:00:00', SQLITE3_TEXT);
        $stmt->execute();

        return new TrashCopy($this->db->lastInsertRowID(), 5, $this->video, $root, 1, 'task', $role, $path, $originalPath, $track, $trackJson, null, '2026-11-01 10:00:00');
    }

    /** @return list<mixed> */
    private function onlyCopy(): array
    {
        $result = $this->db->query('SELECT role, trash_path, original_path, job_id, task_key, file_size FROM task_trash_copies');
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);
        self::assertIsArray($row);

        return array_values($row);
    }

    /** @return list<list<mixed>> */
    private function allCopies(): array
    {
        $result = $this->db->query('SELECT role, trash_path FROM task_trash_copies ORDER BY id');
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_values($row);
        }

        return $rows;
    }

    private function mediaFile(string $path, ?string $deletedAt): MediaFile
    {
        return new MediaFile(
            id: 5,
            mediaItemId: 1,
            libraryId: 1,
            filePath: $path,
            filename: basename($path),
            fileExtension: 'mkv',
            fileSize: 5,
            edgeHash: null,
            fileMtime: 0,
            deletedAt: $deletedAt,
            deletedReason: null,
            createdAt: '',
        );
    }

    private function restorer(
        bool $purged = false,
        ?MediaFile $file = null,
        ?MediaFile $successor = null,
        ?WritePolicy $policy = null,
        ?\App\Core\Files\FileTransfer $transfer = null,
        ?RunOptions $options = null,
        bool $unreadable = false,
    ): BackupCopyRestorer {
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($this->trashDir);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $locations = TrashLocationsFactory::forConfig($config);
        $files = self::createStub(MediaFileRepository::class);
        $unreadableFiles = $unreadable ? $this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable')) : null;
        $files->method('findFileById')->willReturnCallback(fn(int $id): mixed => $unreadableFiles !== null
            ? $unreadableFiles->findFileById($id)
            : FileLookup::found($purged ? null : ($file ?? $this->mediaFile($this->video, null))));
        $versions = self::createStub(FileRestoreService::class);
        $versions->method('liveSuccessorOf')->willReturnCallback(static fn(): mixed => FileLookup::found($successor));
        $trashPaths = self::createStub(TrashPathProvider::class);
        $trashPaths->method('decidingFolder')->willReturn($this->trashDir);
        $trashPaths->method('getTrashFile')->willReturnCallback(function (string $path, TrashFolder $folder): Result {
            $aside = $this->trashDir . '/' . $folder->name . '/' . basename($path) . '.trashed';
            if (!is_dir(dirname($aside))) {
                mkdir(dirname($aside), 0777, true);
            }

            return Result::successWithString($aside);
        });

        return new BackupCopyRestorer(
            new TrashCopyRepository($main, new SqliteRunnerFactory(), $locations, $logger),
            $files,
            $versions,
            $locations,
            $trashPaths,
            new ExtractedSubtitlePathPlanner(new LanguageUtils(), policy: FixedLongNameConfig::policy(), resultHandler: $handler),
            $transfer ?? FileTransferFactory::sameDevice(),
            $policy ?? FixedWritePolicy::readAndWrite(),
            $this->titleTagPolicies ?? TitleTagPolicyFixture::unprotected(),
            new DirectoryTools($logger),
            $options ?? new RunOptions([]),
            $handler,
            $logger,
        );
    }
}
