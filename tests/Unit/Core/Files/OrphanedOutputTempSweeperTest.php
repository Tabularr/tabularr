<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\SettingsRegistry;
use App\Core\Files\FittedFileName;
use App\Core\Files\HeldOutputTemps;
use App\Core\Files\OrphanedOutputTempSweeper;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TempFileRegistry;
use App\Core\Files\UnfinishedUploads;
use App\Core\Files\UploadStaging;
use App\Core\Files\WritePolicy;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\ReachesLongSharePaths;

/**
 * The backstop for a temp file the ledger never heard about.
 *
 * The ledger is the normal answer, and a row is written after the path is handed out. So
 * there is a window (a crash between `random_bytes()` and the insert) and a whole-ledger
 * case (`runtime.db` is prunable by contract, so an install that lost it lost every row).
 * Either way the file sits in a `.tmp/` that nothing indexes, taking space and answering
 * to nobody.
 *
 *  The two things it must NOT do are the point: it must not take a file that IS recorded
 * (that one belongs to the sweeper that can check whether its process is alive. A remux
 * over a slow share genuinely can run past a day), and it must not take a recent one.
 */
final class OrphanedOutputTempSweeperTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;
    use ReachesLongSharePaths;

    private string $library;
    private string $tmp;

    protected function setUp(): void
    {
        $this->library = $this->createTemporaryDirectory('orphan') . '/orphan';
        $this->tmp = TempDirectoryNames::outputTempDirectoryFor($this->library);
        mkdir($this->tmp, 0777, true);
        // The file whose output `Movie.a1b2c3d4.mkv` is, beside the `.tmp` folder as a task leaves it.
        file_put_contents($this->library . '/Movie.mkv', 'the source');
    }

    protected function tearDown(): void
    {
        foreach ([...(array) glob($this->tmp . '/*'), $this->tmp . '/.ignore'] as $file) {
            @unlink((string) $file);
        }
    }

    /** A person can keep a `.tmp` folder too, and a date of eight digits is no name of the app's. */
    public function testAPersonsFileInATmpFolderStays(): void
    {
        $age = 400 * SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS;
        $theirs = [$this->aged('Heat.mkv', $age), $this->aged('Holiday.20230115.mkv', $age), $this->aged('notes', $age)];

        self::assertSame(0, $this->sweeper()->sweep([$this->tmp]));
        foreach ($theirs as $path) {
            self::assertFileExists($path);
        }
    }

    /**
     * A person's file whose name holds eight hex characters the way Tabularr names its outputs is
     * no output of Tabularr's when no file beside the `.tmp` folder has the name it would be the
     * output of, so it stays however old it is.
     */
    public function testAPersonsLookAlikeFileWhoseNameIsNoOutputOfAFileBesideTheTmpFolderStays(): void
    {
        $age = 400 * SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS;
        file_put_contents($this->library . '/Show - S01E03.mkv', 'another episode');
        $theirs = [
            $this->aged('Show - S01E02.7be41a0c.mp4', $age),
            $this->aged('Movie 2.a1b2c3d4.mkv', $age),
            $this->aged('Mov.a1b2c3d4.mkv', $age),
            $this->aged('Show - S01E03.mkv.7be41a0c.part', $age),
            $this->aged('.Show - S01E02.7be41a0c.mp4', $age),
            $this->aged('.-_Show.7be41a0c.mp4', $age),
        ];

        self::assertSame(0, $this->sweeper()->sweep([$this->tmp]));
        foreach ($theirs as $path) {
            self::assertFileExists($path);
        }
    }

    /**
     * A leftover is Tabularr's when its name is the output name of a file in the folder that holds
     * the `.tmp` folder: the file's name without its extension, eight hex characters, and the
     * output's extension, which a conversion changes, or the file's whole name and eight hex
     * characters, which a copy to another disk is staged under.
     */
    #[DataProvider('leftoverOutputs')]
    public function testALeftoverOutputOfAFileBesideTheTmpFolderGoes(string $source, string $leftover): void
    {
        file_put_contents($this->library . DIRECTORY_SEPARATOR . $source, 'the source');
        $orphan = $this->aged($leftover, SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS + 60);
        $theirs = $this->aged('Holiday.7be41a0c.mp4', SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS + 60);

        self::assertSame(1, $this->sweeper()->sweep([$this->tmp]));
        self::assertFileDoesNotExist($orphan);
        self::assertFileExists($theirs);
    }

    /** @return iterable<string, array{string, string}> */
    public static function leftoverOutputs(): iterable
    {
        yield 'a conversion to another container' => ['Show - S01E02.mkv', 'Show - S01E02.7be41a0c.mp4'];
        yield 'a source with a dot in its name' => ['Movie.2020.mkv', 'Movie.2020.a1b2c3d4.mkv'];
        yield 'a subtitle file' => ['Movie.2020.en.srt', 'Movie.2020.en.a1b2c3d4.srt'];
        yield 'a source with no extension' => ['Notes', 'Notes.a1b2c3d4'];
        yield 'a copy staged to another disk' => ['Show - S01E02.mkv', 'Show - S01E02.mkv.7be41a0c'];
        yield 'a source whose own name holds eight hex characters' => ['Clip.deadbeef.mkv', 'Clip.deadbeef.a1b2c3d4.mkv'];
        $long = str_repeat('é', 125);
        yield 'a source whose output name was cut to fit' => [$long . '.mkv', FittedFileName::fit('', $long, '.a1b2c3d4.mkv')];
        foreach (['Show - S01E02', '_Extras', '.Hidden', $long] as $stem) {
            yield 'a waiting name after ' . substr($stem, 0, 20) => [$stem . '.mkv', TempDirectoryNames::waitingName($stem, '.7be41a0c.mp4')];
        }
    }

    /** A folder of that name beside the `.tmp` folder is no file a task writes an output of. */
    public function testALookAlikeOfAFolderBesideTheTmpFolderStays(): void
    {
        mkdir($this->library . '/Season 1');
        $theirs = $this->aged('Season 1.7be41a0c.mp4', 400 * SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS);

        self::assertSame(0, $this->sweeper()->sweep([$this->tmp]));
        self::assertFileExists($theirs);
        rmdir($this->library . '/Season 1');
    }

    /**
     * A browser upload stages each file as `upload-<16 hex>-<index>.upload` and marks it
     * complete beside it, and a worker or server crash leaves both behind. They are taken once
     * the whole upload has been quiet for a day, though no file beside the `.tmp` folder names
     * them.
     */
    public function testADayOldUploadLeftByACrashGoesWithItsCompletionMarker(): void
    {
        $age = SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS + 60;
        $staged = $this->aged('.' . UploadStaging::FILE_PREFIX . '0123456789abcdef-0000' . TempDirectoryNames::WAITING_ENDING, $age);
        $finished = $this->aged('upload-0123456789abcdef-0001.upload', $age);
        $marker = $this->aged(basename(UploadStaging::markerPathFor($finished)), $age);

        self::assertSame(3, $this->sweeper()->sweep([$this->tmp]));
        self::assertFileDoesNotExist($staged);
        self::assertFileDoesNotExist($finished);
        self::assertFileDoesNotExist($marker);
    }

    /**
     * An upload that is still running writes to one of its files at least once in its idle
     * timeout, so a file of it that finished or waits its turn a day ago stays while another
     * file of the same upload was written to within the day. Another upload's old files go.
     */
    public function testEveryFileOfAnUploadStaysWhileAnyOfItsFilesIsStillWritten(): void
    {
        $old = SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS + 60;
        $waiting = $this->aged('.' . UploadStaging::FILE_PREFIX . 'aaaaaaaaaaaaaaaa-0000' . TempDirectoryNames::WAITING_ENDING, $old);
        $marker = $this->aged(basename(UploadStaging::markerPathFor($waiting)), $old);
        $writing = $this->aged('.' . UploadStaging::FILE_PREFIX . 'aaaaaaaaaaaaaaaa-0001' . TempDirectoryNames::WAITING_ENDING, 5);
        $abandoned = $this->aged('.' . UploadStaging::FILE_PREFIX . 'bbbbbbbbbbbbbbbb-0000' . TempDirectoryNames::WAITING_ENDING, $old);

        self::assertSame(1, $this->sweeper()->sweep([$this->tmp]));
        self::assertFileExists($waiting);
        self::assertFileExists($marker);
        self::assertFileExists($writing);
        self::assertFileDoesNotExist($abandoned);
    }

    /**
     * The browser sends every byte while the upload's task still waits in the queue, so an
     * upload whose files all arrived can wait unwritten for over a day behind other runs. Its
     * files are the only copy of what the person was told had arrived, so they stay until the
     * task ends, while an upload whose task ended goes.
     */
    public function testAnUploadWhoseTaskHasNotEndedKeepsItsFilesHoweverOld(): void
    {
        $old = 3 * SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS;
        $arrived = $this->aged('.' . UploadStaging::FILE_PREFIX . 'cccccccccccccccc-0000' . TempDirectoryNames::WAITING_ENDING, $old);
        $marker = $this->aged(basename(UploadStaging::markerPathFor($arrived)), $old);
        $ended = $this->aged('.' . UploadStaging::FILE_PREFIX . 'dddddddddddddddd-0000' . TempDirectoryNames::WAITING_ENDING, $old);
        $registry = self::createStub(TempFileRegistry::class);
        $registry->method('isRecorded')->willReturn(Result::successWithBool(false));

        self::assertSame(1, $this->sweeperWith($registry, unfinished: $this->unfinished(['cccccccccccccccc']))->sweep([$this->tmp]));
        self::assertFileExists($arrived);
        self::assertFileExists($marker);
        self::assertFileDoesNotExist($ended);
    }

    /**
     * When the queue cannot be read, no upload's files are taken, because an upload still
     * waiting for its task cannot be told apart from one a crash left. Another day-old output
     * is still taken, since no upload can own it.
     */
    public function testAQueueThatCannotBeReadKeepsEveryUploadButNotOtherOutputs(): void
    {
        $old = 3 * SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS;
        $upload = $this->aged('.' . UploadStaging::FILE_PREFIX . 'eeeeeeeeeeeeeeee-0000' . TempDirectoryNames::WAITING_ENDING, $old);
        $output = $this->aged('Movie.a1b2c3d4.mkv', $old);
        $registry = self::createStub(TempFileRegistry::class);
        $registry->method('isRecorded')->willReturn(Result::successWithBool(false));

        self::assertSame(1, $this->sweeperWith($registry, unfinished: $this->unfinished(null))->sweep([$this->tmp]));
        self::assertFileExists($upload);
        self::assertFileDoesNotExist($output);
    }

    /** A person's file named like an upload but not as one, such as with another extension, stays. */
    public function testAPersonsFileNamedLikeAnUploadStays(): void
    {
        $age = 400 * SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS;
        $theirs = [
            $this->aged('upload-0123456789abcdef-0000.mkv', $age),
            $this->aged('upload-0123456789ABCDEF-0000.upload', $age),
            $this->aged('upload-0123-0000.upload', $age),
            $this->aged('my upload-0123456789abcdef-0000.upload', $age),
        ];

        self::assertSame(0, $this->sweeper()->sweep([$this->tmp]));
        foreach ($theirs as $path) {
            self::assertFileExists($path);
        }
    }

    public function testADayOldUnrecordedFileIsRemovedAndTheEmptyDirectoryGoesWithIt(): void
    {
        $orphan = $this->aged('Movie.a1b2c3d4.mkv', SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS + 60);

        $removed = $this->sweeper()->sweep([$this->tmp]);

        self::assertSame(1, $removed);
        self::assertFileDoesNotExist($orphan);
        self::assertDirectoryDoesNotExist($this->tmp, 'library folders must not accumulate empty .tmp directories');
    }

    /**
     * The scan names a `.tmp/` by the path it stores, and Windows opens a share path past MAX_PATH
     * only in its device spelling, so a sweep that asks about the stored path finds no folder.
     */
    #[Group('long-share-path')]
    public function testADayOldUnrecordedFileOnALongSharePathIsRemovedWithItsDirectory(): void
    {
        $relative = self::longFolderName('a') . '/' . self::longFolderName('b');
        $folder = $this->longShareFolder($this->library, $relative);
        $localTmp = $this->library . '/' . $relative . '/.tmp';
        mkdir($localTmp);
        file_put_contents($this->library . '/' . $relative . '/Movie.mkv', 'the source');
        file_put_contents($localTmp . '/Movie.a1b2c3d4.mkv', 'half a remux');
        touch($localTmp . '/Movie.a1b2c3d4.mkv', time() - SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS - 60);

        $removed = $this->sweeper()->sweep([$folder . '/.tmp']);

        self::assertSame(1, $removed);
        self::assertFileDoesNotExist($localTmp . '/Movie.a1b2c3d4.mkv');
        self::assertDirectoryDoesNotExist($localTmp, 'An emptied .tmp must not be left in a library folder.');
    }

    /** A linked `.tmp` leads out of the library, so nothing behind it is the app's to delete. */
    #[DataProvider('directoryLinkKinds')]
    public function testALinkedTmpFolderIsNotFollowed(string $kind): void
    {
        $elsewhere = $this->createTemporaryDirectory('orphan-elsewhere');
        $outside = $elsewhere . DIRECTORY_SEPARATOR . 'Movie.a1b2c3d4.mkv';
        file_put_contents($outside, 'a file outside every library');
        touch($outside, time() - 2 * SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS);
        $other = $this->createTemporaryDirectory('orphan-linked') . '/show';
        mkdir($other);
        $linked = TempDirectoryNames::outputTempDirectoryFor($other);
        $this->createDirectoryLink($kind, $elsewhere, $linked);

        self::assertSame(0, $this->sweeper()->sweep([$linked]));
        self::assertFileExists($outside);
    }

    /** A `.tmp/` that holds nothing but its `.ignore` file is empty to the sweep, so the file and the folder go. */
    public function testATmpFolderThatHoldsOnlyItsIgnoreFileGoesWithIt(): void
    {
        file_put_contents($this->tmp . '/.ignore', '');

        self::assertSame(0, $this->sweeper()->sweep([$this->tmp]));
        self::assertDirectoryDoesNotExist($this->tmp);
    }

    /**
     * A `.tmp/` an older version made, where a file still waits, gets its `.ignore` file from the
     * scan's sweep, and the file of a person's own in a `.tmp/` keeps the folder and the `.ignore` file.
     */
    public function testATmpFolderThatStaysGetsAnIgnoreFileAndKeepsIt(): void
    {
        $fresh = $this->aged('Movie.a1b2c3d4.mkv', 60);

        $this->sweeper()->sweep([$this->tmp]);

        self::assertFileExists($fresh);
        self::assertSame('', file_get_contents($this->tmp . '/.ignore'));
    }

    public function testARecentFileIsLeftAlone(): void
    {
        $fresh = $this->aged('Movie.a1b2c3d4.mkv', 60);

        self::assertSame(0, $this->sweeper()->sweep([$this->tmp]));
        self::assertFileExists($fresh);
    }

    /**
     *  A recorded file is not this sweeper's to take: only the ledger-driven one can ask
     * whether the process that owns it is still alive, and a long remux over a slow share
     * genuinely can outlive the age threshold.
     */
    public function testARecordedFileIsLeftToTheSweeperThatCanSeeItsProcess(): void
    {
        $recorded = $this->aged('Movie.a1b2c3d4.mkv', SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS + 60);

        self::assertSame(0, $this->sweeper(recorded: true)->sweep([$this->tmp]));
        self::assertFileExists($recorded);
    }

    /** A ledger that cannot answer is not a license to delete. */
    public function testALedgerThatCannotAnswerLeavesTheFileAlone(): void
    {
        $unknown = $this->aged('Movie.a1b2c3d4.mkv', SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS + 60);
        $registry = self::createStub(TempFileRegistry::class);
        $registry->method('isRecorded')->willReturn(Result::databaseFailure('runtime.db is locked'));

        self::assertSame(0, $this->sweeperWith($registry)->sweep([$this->tmp]));
        self::assertFileExists($unknown);
    }

    /** Anything that is not an output temp directory is not this sweeper's business. */
    public function testADirectoryThatIsNotAnOutputTempIsIgnored(): void
    {
        $userTmp = $this->library . '/tmp';
        mkdir($userTmp, 0777, true);
        $theirs = $userTmp . '/Notes.mkv';
        file_put_contents($theirs, 'x');
        touch($theirs, time() - SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS - 60);

        self::assertSame(0, $this->sweeper()->sweep([$userTmp]));
        self::assertFileExists($theirs);

        @unlink($theirs);
        @rmdir($userTmp);
    }

    /**
     * A `.tmp/` sits beside a library root, so it belongs to whoever owns that library. A
     * read-only one is left whole, its own `rmdir()` included, and the directory is asked
     * about individually because one library may be read only while the rest are not.
     */
    public function testATempDirectoryBesideAReadOnlyLibraryIsLeftAlone(): void
    {
        $orphan = $this->aged('Movie.a1b2c3d4.mkv', SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS + 60);

        $removed = $this->sweeperWith(
            $this->unrecordedRegistry(),
            FixedWritePolicy::readOnlyUnder([$this->library]),
        )->sweep([$this->tmp]);

        self::assertSame(0, $removed);
        self::assertFileExists($orphan);
        self::assertDirectoryExists($this->tmp);
    }

    /** The general setting refuses every library's temp directory at once. */
    public function testGlobalReadOnlyLeavesEveryTempDirectoryAlone(): void
    {
        $orphan = $this->aged('Movie.a1b2c3d4.mkv', SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS + 60);

        $removed = $this->sweeperWith(
            $this->unrecordedRegistry(),
            FixedWritePolicy::globallyReadOnly(),
        )->sweep([$this->tmp]);

        self::assertSame(0, $removed);
        self::assertFileExists($orphan);
    }

    /**
     * A staged output waits in `.tmp/` for the user, with no process and no bound on how
     * long. It is older than a day here and unrecorded, which is everything else this
     * sweeper deletes on. The held key is spelled with the other separator, because the
     * walk builds its paths with `DIRECTORY_SEPARATOR` and the record keeps the path the
     * task handed out.
     */
    public function testAStagedOutputOlderThanADayIsLeftAlone(): void
    {
        $staged = $this->aged('Show.S01E01-E02.a1b2c3d4.part1.mkv', 30 * 86400);
        $other = $this->aged('Movie.a1b2c3d4.mkv', SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS + 60);

        $removed = $this->sweeperWith(
            $this->unrecordedRegistry(),
            null,
            $this->held([strtr($staged, ['\\' => '/', '/' => '\\'])]),
        )->sweep([$this->tmp]);

        self::assertSame(1, $removed, 'the unstaged orphan beside it is still swept');
        self::assertFileExists($staged);
        self::assertFileDoesNotExist($other);
        self::assertDirectoryExists($this->tmp, 'a .tmp that still holds a staged output stays');
    }

    /** A staged list that cannot be read is not a license to delete anything. */
    public function testAStagedListThatCannotBeReadLeavesEveryFileAlone(): void
    {
        $orphan = $this->aged('Movie.a1b2c3d4.mkv', SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS + 60);
        $held = self::createStub(HeldOutputTemps::class);
        $held->method('heldPathKeys')->willReturn(Result::databaseFailure('database is locked'));

        self::assertSame(0, $this->sweeperWith($this->unrecordedRegistry(), null, $held)->sweep([$this->tmp]));
        self::assertFileExists($orphan);
    }

    //  Helpers


    private function aged(string $name, int $ageSeconds): string
    {
        $path = $this->tmp . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, 'half a remux');
        touch($path, time() - $ageSeconds);

        return $path;
    }

    private function sweeper(bool $recorded = false): OrphanedOutputTempSweeper
    {
        $registry = self::createStub(TempFileRegistry::class);
        $registry->method('isRecorded')->willReturn(Result::successWithBool($recorded));

        return $this->sweeperWith($registry);
    }

    /** A ledger that has never heard of anything, which is what makes a file collectable. */
    private function unrecordedRegistry(): TempFileRegistry
    {
        $registry = self::createStub(TempFileRegistry::class);
        $registry->method('isRecorded')->willReturn(Result::successWithBool(false));

        return $registry;
    }

    /** @param list<string> $paths */
    private function held(array $paths): HeldOutputTemps
    {
        $keys = [];
        foreach ($paths as $path) {
            $keys[PathNormalizer::onDiskKey($path)] = true;
        }
        $held = self::createStub(HeldOutputTemps::class);
        $held->method('heldPathKeys')->willReturn(Result::successWithArray($keys));

        return $held;
    }

    /**
     * The uploads whose task has not ended, by staging id, or a read that fails.
     *
     * @param list<string>|null $stagingIds Null for a read that fails.
     */
    private function unfinished(?array $stagingIds): UnfinishedUploads
    {
        $unfinished = self::createStub(UnfinishedUploads::class);
        $unfinished->method('stagingIds')->willReturn($stagingIds === null
            ? Result::databaseFailure('The jobs could not be read.')
            : Result::successWithArray(array_fill_keys($stagingIds, true)));

        return $unfinished;
    }

    private function sweeperWith(
        TempFileRegistry   $registry,
        ?WritePolicy       $writePolicy = null,
        ?HeldOutputTemps   $held = null,
        ?UnfinishedUploads $unfinished = null,
    ): OrphanedOutputTempSweeper {
        return new OrphanedOutputTempSweeper(
            $registry,
            $held ?? $this->held([]),
            $unfinished ?? $this->unfinished([]),
            $writePolicy ?? FixedWritePolicy::readAndWrite(),
            FileTransferFactory::sameDevice(),
            new ResultHandler(FileTransferFactory::silentLogger()),
            FileTransferFactory::silentLogger(),
        );
    }
}
