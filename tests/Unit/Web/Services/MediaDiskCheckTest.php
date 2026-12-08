<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\SettingsRegistry;
use App\Core\Files\MountTable;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Web\Services\ChangedFolderScan;
use App\Web\Services\DiskCheckState;
use App\Web\Services\MediaDiskCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Config\FixedSettingsConfig;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingUnreachableRootGuard;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Check Files on Disk's answers for the rows in view: each file's state against what the scan
 * recorded, each folder's presence, what goes to the automatic scan, and what is never asked.
 */
final class MediaDiskCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var array<int, array{file_path: string, file_size: int, file_mtime: int}> */
    private array $records = [];

    /** @var list<string> */
    private array $libraryPaths = [];

    /** @var list<array<mixed>> What each call handed the automatic scan. */
    private array $autoScanned = [];

    /** @var list<list<int>> The ids each call asked the repository for. */
    private array $lookedUp = [];

    private function makeTempFile(string $contents): string
    {
        $path = $this->createTemporaryFile('mdc', 'mdc.tmp');
        file_put_contents($path, $contents);

        return $path;
    }

    private function record(int $id, string $path, int $mtime, int $size): void
    {
        $this->records[$id] = ['file_path' => $path, 'file_size' => $size, 'file_mtime' => $mtime];
    }

    /** A guard over a mount table this host has no file for, so roots stay first-segment. */
    private function guard(?InProcessDiskQuestions $disk = null): UnreachableRootGuard
    {
        return new UnreachableRootGuard(
            new SpyLogger(),
            new SettableMonotonicClock(),
            $disk ?? new InProcessDiskQuestions(),
            new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'),
        );
    }

    private function check(?UnreachableRootGuard $guard = null, bool $checkFile = true): MediaDiskCheck
    {
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findLiveDiskRecordsByIds')->willReturnCallback(function (array $ids): Result {
            $ids = Cast::toPositiveIntList($ids);
            $this->lookedUp[] = $ids;

            return Result::successWithArray(array_intersect_key($this->records, array_flip($ids)));
        });
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturnCallback(fn(): Result => Result::successWithArray($this->libraryPaths));
        $changedFolderScan = self::createStub(ChangedFolderScan::class);
        $changedFolderScan->method('queue')->willReturnCallback(function (array $changed): void {
            $this->autoScanned[] = $changed;
        });

        return new MediaDiskCheck(
            new FixedSettingsConfig(['ui.check_file' => $checkFile]),
            $guard ?? $this->guard(),
            $files,
            $libraries,
            $changedFolderScan,
            new SpyLogger(),
            new SettableMonotonicClock(),
        );
    }

    /**
     * @param Result<array<string, mixed>> $result
     * @return array{files: array<int, string>, folders: array<string, string>, changed: array<string, int|null>}
     */
    private static function answers(Result $result): array
    {
        self::assertTrue($result->isSuccess());
        /** @var array{files: array<int, string>, folders: array<string, string>, changed: array<string, int|null>} $value */
        $value = $result->getValue();

        return $value;
    }

    public function testAFileMatchingItsRecordIsPresent(): void
    {
        $path = $this->makeTempFile('hello world');
        $this->record(1, $path, (int) filemtime($path), (int) filesize($path));

        self::assertSame([1 => DiskCheckState::Present->value], self::answers($this->check()->check([1], []))['files']);
        self::assertSame([], $this->autoScanned);
    }

    public function testAFileWhoseSizeDiffersIsChanged(): void
    {
        $path = $this->makeTempFile('hello world');
        $this->record(1, $path, (int) filemtime($path), (int) filesize($path) + 999);

        self::assertSame([1 => DiskCheckState::Stale->value], self::answers($this->check()->check([1], []))['files']);
    }

    /**
     * A file the disk lacks on a reachable root reads as missing, or the mark stops meaning
     * anything on healthy storage.
     */
    public function testAFileMissingFromAReachableRootIsMissing(): void
    {
        $this->record(1, sys_get_temp_dir() . '/tabularr-no-such-file.mkv', 123, 456);

        self::assertSame([1 => DiskCheckState::Missing->value], self::answers($this->check()->check([1], []))['files']);
    }

    /** A record in milliseconds is compared in seconds, so it does not read as changed. */
    public function testAMillisecondRecordIsComparedInSeconds(): void
    {
        $path = $this->makeTempFile('data');
        $this->record(1, $path, (int) filemtime($path) * 1000, (int) filesize($path));

        self::assertSame([1 => DiskCheckState::Present->value], self::answers($this->check()->check([1], []))['files']);
    }

    /** The millisecond threshold is inclusive, and a change of time alone reads as changed. */
    public function testTheMillisecondThresholdIsInclusiveAndATimeChangeAloneIsChanged(): void
    {
        self::assertSame(DiskCheckState::Present, MediaDiskCheck::fileState(['type' => 'file', 'size' => 9, 'mtime' => 1_000_000_000], 9, 1_000_000_000_000));
        self::assertSame(DiskCheckState::Stale, MediaDiskCheck::fileState(['type' => 'file', 'size' => 9, 'mtime' => 1_000_000_000], 9, 999_999_999));
        self::assertSame(DiskCheckState::Missing, MediaDiskCheck::fileState(['type' => 'dir', 'size' => 0, 'mtime' => 1], 0, 1));
        self::assertSame(DiskCheckState::Missing, MediaDiskCheck::fileState(false, 9, 1));
    }

    /** With the check off nothing is looked up or asked, and nothing is answered. */
    public function testTheCheckOffAsksNothing(): void
    {
        $guard = new RecordingUnreachableRootGuard(new SpyLogger(), new SettableMonotonicClock(), new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'));
        $this->record(1, $this->makeTempFile('x'), 1, 1);
        $this->libraryPaths = [sys_get_temp_dir()];

        self::assertSame(['files' => [], 'folders' => [], 'changed' => []], self::answers($this->check($guard, false)->check([1], [sys_get_temp_dir()])));
        self::assertSame([], $guard->recorded);
        self::assertSame([], $this->lookedUp);
    }

    /**
     * A file whose root the guard has marked gets no answer rather than a present one, so the
     * grid leaves it unmarked and asks again later.
     */
    public function testAFileOnAMarkedRootGetsNoAnswer(): void
    {
        $guard = $this->guard();
        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);
        $this->record(1, '//nas/media/b.mkv', 123, 456);

        self::assertSame([], self::answers($this->check($guard)->check([1], []))['files']);
    }

    /**
     * A check waits for its share at most the table's patience. The files the share answered
     * are checked, the rest get no answer, and the share is not marked.
     */
    public function testFilesABusyShareHadNotAnsweredGetNoAnswer(): void
    {
        $disk = new InProcessDiskQuestions();
        $disk->answers = ['//nas/media/gone.mkv' => false, '//nas/media/late.mkv' => false];
        $disk->answerFirst('//nas/media', 1);
        $guard = $this->guard($disk);
        $this->record(1, '//nas/media/gone.mkv', 123, 456);
        $this->record(2, '//nas/media/late.mkv', 123, 456);

        self::assertSame([1 => DiskCheckState::Missing->value], self::answers($this->check($guard)->check([1, 2], []))['files']);
        self::assertSame([SettingsRegistry::MEDIA_TABLE_CHECK_PATIENCE_SECONDS], $disk->patiences);
        self::assertSame([], $guard->markedRoots());
    }

    /**
     * Every file and folder of a check goes to one ask, so a share starts one child however
     * many rows are in view, and every local probe is reported to the guard.
     */
    public function testOneAskCarriesEveryFileAndFolder(): void
    {
        $guard = new RecordingUnreachableRootGuard(new SpyLogger(), new SettableMonotonicClock(), new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'));
        $path = $this->makeTempFile('measured');
        $folder = dirname($path);
        $this->record(1, $path, 1, 1);
        $this->record(2, sys_get_temp_dir() . '/tabularr-no-such-file.mkv', 1, 1);
        $this->libraryPaths = [$folder];

        self::assertTrue($this->check($guard)->check([1, 2], [$folder])->isSuccess());

        self::assertSame([$path, sys_get_temp_dir() . '/tabularr-no-such-file.mkv', $folder], $guard->recordedPaths());
    }

    /** A folder in a library reads as present or missing, as its directory is or is not there. */
    public function testAFolderInALibraryIsPresentOrMissing(): void
    {
        $library = $this->createTemporaryDirectory('mdc-library');
        mkdir($library . '/Show');
        $this->libraryPaths = [$library];

        self::assertSame(
            [$library . '/Show' => DiskCheckState::Present->value, $library . '/Gone' => DiskCheckState::Missing->value],
            self::answers($this->check()->check([], [$library . '/Show', $library . '/Gone']))['folders'],
        );
    }

    /** A folder on a marked share gets no answer, so the grid leaves it unmarked for now. */
    public function testAFolderOnAMarkedRootGetsNoAnswer(): void
    {
        $guard = $this->guard();
        $guard->recordChildProbe('//nas/media/a.mkv', 2_301.0);
        $this->libraryPaths = ['//nas/media'];

        self::assertSame([], self::answers($this->check($guard)->check([], ['//nas/media/Series']))['folders']);
    }

    /** A folder outside every library is never asked about, so a check reaches no other path. */
    public function testAFolderOutsideEveryLibraryIsNeverAsked(): void
    {
        $guard = new RecordingUnreachableRootGuard(new SpyLogger(), new SettableMonotonicClock(), new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'));
        $this->libraryPaths = [$this->createTemporaryDirectory('mdc-library')];
        $outside = $this->createTemporaryDirectory('mdc-outside');

        self::assertSame([], self::answers($this->check($guard)->check([], [$outside]))['folders']);
        self::assertSame([], $guard->recorded);
    }

    /**
     * A check names the missing files, and the changed ones with the time the disk gave, and
     * queues nothing itself, because the queue writes the main database and the controller queues
     * once the answer is sent. A folder where a file was is no time of that file.
     */
    public function testACheckNamesTheMissingAndChangedFilesAndQueuesNothing(): void
    {
        $present = $this->makeTempFile('present');
        $changed = $this->makeTempFile('changed');
        $missing = sys_get_temp_dir() . '/tabularr-no-such-file.mkv';
        $this->record(1, $present, (int) filemtime($present), (int) filesize($present));
        $this->record(2, $changed, (int) filemtime($changed), 1);
        $folder = $this->createTemporaryDirectory('mdc-folder');
        $this->record(3, $missing, 1, 1);
        $this->record(4, $folder, 1, 1);

        $answers = self::answers($this->check()->check([1, 2, 3, 4], []));

        self::assertSame([$changed => filemtime($changed), $missing => null, $folder => null], $answers['changed']);
        self::assertSame([], $this->autoScanned);
    }

    /** The changed files go to the automatic scan with their times. */
    public function testQueueAutoScanHandsTheChangedFilesToTheAutomaticScan(): void
    {
        $this->check()->queueAutoScan(['/library/Show/1.mkv' => 5, '/library/Show/2.mkv' => null]);

        self::assertSame([['/library/Show/1.mkv' => 5, '/library/Show/2.mkv' => null]], $this->autoScanned);
    }

    /** A check looks up at most MAX_FILES files, however many it is handed. */
    public function testACheckAsksAboutAtMostTheFileLimit(): void
    {
        self::assertTrue($this->check()->check(range(1, MediaDiskCheck::MAX_FILES + 50), [])->isSuccess());

        self::assertCount(MediaDiskCheck::MAX_FILES, $this->lookedUp[0]);
    }

    /** A failed lookup is the check's failure, not an empty answer that reads as checked. */
    public function testAFailedLookupFailsTheCheck(): void
    {
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findLiveDiskRecordsByIds')->willReturn(Result::databaseFailure('locked'));
        $check = new MediaDiskCheck(
            new FixedSettingsConfig(['ui.check_file' => true]),
            $this->guard(),
            $files,
            self::createStub(LibraryRepository::class),
            self::createStub(ChangedFolderScan::class),
            new SpyLogger(),
            new SettableMonotonicClock(),
        );

        self::assertTrue($check->check([1], [])->isFailure());
    }
}
