<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessEnvironment;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\DeleteReason;
use App\Library\Files\LiveFileFinder;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRepository;
use App\MediaProcessing\Pipeline\Models\HeaderLoss;
use App\MediaProcessing\Pipeline\Services\KeptHeaderFile;
use App\MediaProcessing\Pipeline\Services\KeptHeaderFiles;
use App\MediaProcessing\Pipeline\Services\StoppedMkvEditsDuty;
use App\Streaming\MatroskaLayout;
use App\Streaming\MatroskaSegment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MatroskaBytes as Mkv;
use Tests\Support\MatroskaHeaderKeeperFactory;
use Tests\Support\Subtitles\SeedsSubtitleLibrary;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * An MKV whose edit ended with its process is put back from the bytes on the disk, and one whose edit had
 * finished, or that is another file now, is left as it is.
 */
final class StoppedMkvEditsDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use SeedsSubtitleLibrary;

    private const int DATED = 1_700_000_000;

    private string $folder;

    private string $file;

    private string $bytes;

    private SpyLogger $logger;

    private SettableMonotonicClock $clock;

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('stopped-mkv-edits');
        $this->file = $this->folder . '/My Movie.mkv';
        $this->bytes = Mkv::file(
            Mkv::element(Mkv::INFO, 'length'),
            Mkv::element(Mkv::TRACKS, Mkv::track(1, 1) . Mkv::track(2, 2)),
            Mkv::element(Mkv::VOID, str_repeat("\0", 40)),
            Mkv::cluster(0, str_repeat('picture', 200)),
        );
        file_put_contents($this->file, $this->bytes);
        touch($this->file, self::DATED);
        $this->logger = new SpyLogger();
        $this->clock = new SettableMonotonicClock();
        $this->libraryDbDir = $this->folder . '/db';
        mkdir($this->libraryDbDir);
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    /** A kill leaves no time for anything to be put back, as a power cut does not, so only what is on the disk is left. */
    public function testAWorkerKilledBetweenTheTwoWritesOfAnEditLeavesAFileThatIsPutBack(): void
    {
        $environment = ProcessEnvironment::forChild([AppDataRoot::ENV_VAR => $this->folder . '/data']);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $script = dirname(__DIR__, 4) . '/Support/MediaProcessing/tear_an_mkv_then_wait.php';
        $marker = $this->folder . '/torn.txt';
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = proc_open([PHP_BINARY, $script, $this->file, $this->kept(), $marker], [0 => ['file', $null, 'r'], 1 => ['file', $this->folder . '/out.txt', 'w'], 2 => ['file', $this->folder . '/err.txt', 'w']], $pipes, null, $environment->getValue());
        self::assertIsResource($process);
        $until = microtime(true) + 60;
        while (!is_file($marker) && proc_get_status($process)['running'] && microtime(true) < $until) {
            usleep(20_000);
        }
        $torn = is_file($marker);
        $duty = $this->duty();
        // The process that edits holds its file, so nothing is written into the video meanwhile.
        self::assertFalse($duty->tick()->isFailure());
        $untouched = md5_file($this->file) !== md5($this->bytes);
        proc_terminate($process, 9);
        proc_close($process);
        self::assertTrue($torn, (string) @file_get_contents($this->folder . '/err.txt'));
        self::assertTrue($untouched);

        // Its mkvpropedit can outlive it, so nothing is written until the file was left alone for a while.
        $this->clock->advance(SettingsRegistry::STOPPED_MKV_EDIT_LOOK_SECONDS);
        self::assertTrue($duty->tick()->isNoOp());
        self::assertNotSame(md5($this->bytes), md5_file($this->file));
        $this->letItRest();
        $this->clock->advance(SettingsRegistry::STOPPED_MKV_EDIT_MOST_RETRY_SECONDS);
        self::assertTrue($duty->tick()->isSuccess());

        $this->assertFileAsItWas();
        self::assertSame([], $this->files()->all());
        self::assertSame(['An edit of ' . LogText::path($this->file) . ' was stopped before it had finished, so the file was put back as it was before the edit. Run the task again to make the edit.'], $this->warnings());
    }

    /** @return iterable<string, array{\Closure(string): string, bool}> What the stopped edit left of the file, and whether it had finished. */
    public static function stops(): iterable
    {
        $renamed = static fn(string $bytes): string => str_replace('length', 'LENGTH', $bytes);
        yield 'it had not touched the file' => [static fn(string $bytes): string => $bytes, true];
        yield 'it had finished, and only the file under the data root was not deleted yet' => [$renamed, true];
        yield 'the tracks are gone' => [static fn(string $bytes): string => substr_replace($bytes, "\xEC", (int) strpos($bytes, Mkv::TRACKS), 1), false];
        yield 'the part with the title and the length is gone' => [static fn(string $bytes): string => str_replace(Mkv::element(Mkv::INFO, 'length'), Mkv::element(Mkv::VOID, str_repeat("\0", 9)), $bytes), false];
        yield 'nothing of the header reads' => [static fn(string $bytes): string => str_repeat("\0", (int) strpos($bytes, Mkv::CLUSTER)) . substr($bytes, (int) strpos($bytes, Mkv::CLUSTER)), false];
        yield 'one track is missing' => [static fn(string $bytes): string => str_replace(Mkv::track(2, 2), Mkv::element(Mkv::VOID, str_repeat("\0", strlen(Mkv::track(2, 2)) - 5)), $bytes), false];
    }

    /** @param \Closure(string): string $edit */
    #[DataProvider('stops')]
    public function testOnlyAnEditThatDidNotFinishIsUndone(\Closure $edit, bool $finished): void
    {
        $left = $edit($this->bytes);
        $this->stoppedEdit($left);

        self::assertFalse($this->duty()->tick()->isFailure());

        self::assertSame(md5($finished ? $left : $this->bytes), md5_file($this->file));
        self::assertCount($finished ? 0 : 1, $this->warnings());
        self::assertSame([], $this->files()->all());
    }

    /** Sonarr can put a better file under the name after the stop, and the old header would damage it. */
    public function testAFileThatReplacedTheOneThatWasEditedIsLeftAlone(): void
    {
        $other = Mkv::file(Mkv::element(Mkv::TRACKS, Mkv::track(1, 1)), Mkv::cluster(0, str_repeat('another picture', 900)));
        $this->stoppedEdit($other);

        self::assertFalse($this->duty()->tick()->isFailure());

        self::assertSame(md5($other), md5_file($this->file));
        self::assertSame([], $this->files()->all());
        self::assertSame([], $this->warnings());
    }

    /** MKVToolNix takes the tags or the chapters out of a file whose edit was stopped before its first write, and that is the person's work. */
    #[DataProvider('partsAPersonTakesOut')]
    public function testWhatAPersonTookOutOfTheFileSinceStaysOut(string $part): void
    {
        $this->bytes = Mkv::file(Mkv::element(Mkv::INFO, 'length'), Mkv::element(Mkv::TRACKS, Mkv::track(1, 1)), Mkv::element($part, 'a part of the file'), Mkv::cluster(0, str_repeat('picture', 200)));
        file_put_contents($this->file, $this->bytes);
        $theirs = str_replace(Mkv::element($part, 'a part of the file'), Mkv::empty(26), $this->bytes);
        $this->stoppedEdit($theirs);
        touch($this->files()->all()[0], time() - 3600);

        self::assertFalse($this->duty()->tick()->isFailure());

        self::assertSame(md5($theirs), md5_file($this->file));
        self::assertSame([], $this->files()->all());
        self::assertSame([], $this->warnings());
    }

    /** @return iterable<string, array{string}> */
    public static function partsAPersonTakesOut(): iterable
    {
        yield 'the tags' => [Mkv::TAGS];
        yield 'the chapters' => [Mkv::CHAPTERS];
        yield 'the attachments' => [Mkv::ATTACHMENTS];
    }

    /** Without a SeekHead a stopped edit of the tags leaves what their removal leaves, so the time of the last write says whose it was. */
    public function testTagsThatTheEditItselfTookOutArePutBack(): void
    {
        $this->bytes = Mkv::file(Mkv::element(Mkv::INFO, 'length'), Mkv::element(Mkv::TRACKS, Mkv::track(1, 1)), Mkv::element(Mkv::TAGS, 'My own words'), Mkv::cluster(0, str_repeat('picture', 200)));
        file_put_contents($this->file, $this->bytes);
        touch($this->file, self::DATED);
        $this->stoppedEdit(str_replace(Mkv::element(Mkv::TAGS, 'My own words'), Mkv::empty(20), $this->bytes));

        self::assertTrue($this->duty()->tick()->isSuccess());

        $this->assertFileAsItWas();
    }

    public function testATornFileThatAnotherProgramChangedSinceIsLeftAndNamed(): void
    {
        $this->bytes = Mkv::file(Mkv::element(Mkv::INFO, 'length'), Mkv::element(Mkv::TRACKS, Mkv::track(1, 1)), Mkv::element(Mkv::CHAPTERS, 'chapters'), Mkv::cluster(0, str_repeat('picture', 200)));
        file_put_contents($this->file, $this->bytes);
        $theirs = str_replace(Mkv::element(Mkv::CHAPTERS, 'chapters'), Mkv::empty(16), $this->torn());
        $this->stoppedEdit($theirs);

        self::assertFalse($this->duty()->tick()->isFailure());

        self::assertSame(md5($theirs), md5_file($this->file));
        self::assertSame([], $this->files()->all());
        self::assertSame(['An edit of ' . LogText::path($this->file) . ' was stopped before it had finished, and another program changed the file since, so Tabularr put nothing back into it. The file may not play any more. Restore it from a backup, or get it again.'], $this->warnings());
    }

    /** @return iterable<string, array{bool}> */
    public static function placesOfAFileThatLeft(): iterable
    {
        yield 'Sonarr renamed it' => [false];
        yield 'it went to the trash' => [true];
    }

    /** The library has the file under its new name or in the trash, and it is as torn there. */
    #[DataProvider('placesOfAFileThatLeft')]
    public function testAFileThatIsAtAnotherPlaceNowIsPutBackThere(bool $trashed): void
    {
        $place = PathNormalizer::normalize($this->folder . '/My Movie (2020).mkv');
        $db = $this->libraryDatabase($this->folder . '/db')->getDb();
        $this->seedVideo($db, $this->seedShow($db, 'A', $this->folder), $this->folder . '/Another.mkv', []);
        self::assertTrue($db->exec('DELETE FROM media_files'));
        $left = $this->seededAt;
        $id = $this->seedFile($db, PathNormalizer::normalize($this->file), 1, deletedAt: $left);
        self::assertTrue($db->exec("UPDATE media_files SET deleted_reason = '" . ($trashed ? DeleteReason::TRASHED : DeleteReason::MISSING) . "' WHERE id = " . $id));
        $trashed
            ? $this->insert($db, 'media_file_trash_entries', ['media_file_id' => $id, 'trashed_path' => $place])
            : $this->seedFile($db, $place, 1);
        $this->stoppedEdit($this->torn());
        rename($this->file, $place);

        self::assertTrue($this->duty()->tick()->isSuccess());

        $this->file = $place;
        $this->assertFileAsItWas();
        self::assertSame([], $this->files()->all());
        self::assertStringContainsString(LogText::path($place), $this->warnings()[0]);
    }

    /** The upgrade that took the file's place is another file, so nothing is written into it. */
    public function testAnUpgradeUnderAnotherNameIsLeftAlone(): void
    {
        $upgrade = PathNormalizer::normalize($this->folder . '/My Movie 2160p.mkv');
        $other = Mkv::file(Mkv::element(Mkv::TRACKS, Mkv::track(1, 1)), Mkv::cluster(0, str_repeat('another picture', 900)));
        file_put_contents($upgrade, $other);
        $db = $this->libraryDatabase($this->folder . '/db')->getDb();
        $this->seedVideo($db, $this->seedShow($db, 'A', $this->folder), $this->folder . '/Another.mkv', []);
        self::assertTrue($db->exec('DELETE FROM media_files'));
        $id = $this->seedFile($db, PathNormalizer::normalize($this->file), 1, deletedAt: $this->seededAt);
        self::assertTrue($db->exec("UPDATE media_files SET deleted_reason = '" . DeleteReason::MISSING . "' WHERE id = " . $id));
        $this->seedFile($db, $upgrade, 1);
        $this->stoppedEdit($this->torn());
        unlink($this->file);
        touch($upgrade, time() - 3600);

        self::assertFalse($this->duty()->tick()->isFailure());

        self::assertSame(md5($other), md5_file($upgrade));
        self::assertSame([], $this->files()->all());
    }

    /** After a power cut the server starts before its shares do, so a file that is not there is waited for. */
    public function testAFileThatIsNotThereYetIsTriedAgainUntilItIs(): void
    {
        $this->libraryDatabase($this->folder . '/db');
        $this->stoppedEdit($this->torn());
        rename($this->file, $this->file . '.away');
        $duty = $this->duty();

        for ($look = 0; $look < 3; $look++) {
            self::assertFalse($duty->tick()->isFailure());
            self::assertCount(1, $this->files()->all());
            $this->clock->advance(SettingsRegistry::STOPPED_MKV_EDIT_MOST_RETRY_SECONDS);
        }
        rename($this->file . '.away', $this->file);
        self::assertTrue($duty->tick()->isSuccess());

        $this->assertFileAsItWas();
        self::assertSame([], $this->files()->all());
    }

    /** A file that is not there for a month was moved or deleted, and its header is not kept forever. */
    public function testAFileThatStaysAwayIsForgottenAfterAMonth(): void
    {
        $this->libraryDatabase($this->folder . '/db');
        $this->stoppedEdit($this->torn());
        unlink($this->file);
        touch($this->files()->all()[0], time() - SettingsRegistry::STOPPED_MKV_EDIT_FORGET_SECONDS - 60);

        self::assertFalse($this->duty()->tick()->isFailure());

        self::assertSame([], $this->files()->all());
    }

    /** The date of a video that was written a moment ago says that mkvpropedit may still be at it, for as long as an hour. */
    public function testAVideoThatWasJustWrittenIsWaitedForButNotForever(): void
    {
        $torn = $this->torn();
        $this->stoppedEdit($torn);
        touch($this->file, time() - 5);
        self::assertFalse($this->duty()->tick()->isFailure());
        self::assertSame(md5($torn), md5_file($this->file));

        touch($this->file, time() + 86400);
        touch($this->files()->all()[0], time() - SettingsRegistry::STOPPED_MKV_EDIT_MOST_RETRY_SECONDS - 5);
        self::assertTrue($this->duty()->tick()->isSuccess());
        $this->assertFileAsItWas();
    }

    /** A share that gives no answer would hold the runner, and a library set to read only is not written. */
    public function testASilentShareAndALibrarySetToReadOnlyAreWaitedFor(): void
    {
        $torn = $this->torn();
        $this->stoppedEdit($torn);

        self::assertFalse($this->duty(guard: ProbeGuardFactory::skipping($this->file))->tick()->isFailure());
        self::assertFalse($this->duty(policy: FixedWritePolicy::readOnlyUnder([PathNormalizer::normalize($this->folder)]))->tick()->isFailure());

        self::assertSame(md5($torn), md5_file($this->file));
        self::assertCount(1, $this->files()->all());
    }

    /** The bytes are on the disk whole before an edit starts, so a file without its end belongs to one that never began. */
    public function testAFileWhoseWriteWasCutOffIsDeletedAndNothingIsWritten(): void
    {
        $torn = $this->torn();
        $this->stoppedEdit($torn);
        $kept = $this->files()->all()[0];
        file_put_contents($kept, substr((string) file_get_contents($kept), 0, -40));

        self::assertFalse($this->duty()->tick()->isFailure());

        self::assertSame(md5($torn), md5_file($this->file));
        self::assertSame([], $this->files()->all());
        self::assertSame([], $this->warnings());
    }

    /** The next edit of the file can come before the runner looks, and it must not keep the torn header as the good one. */
    public function testTheNextEditOfTheFilePutsItBackFirst(): void
    {
        $this->stoppedEdit($this->torn());
        $seen = '';

        $edited = MatroskaHeaderKeeperFactory::create(keptIn: $this->kept(), logger: $this->logger)->edit($this->file, function () use (&$seen): Result {
            $seen = md5_file($this->file);

            return Result::success();
        });

        self::assertTrue($edited->isSuccess());
        self::assertSame(md5($this->bytes), $seen);
        self::assertSame([], $this->files()->all());
        self::assertCount(1, $this->warnings());
    }

    /** A task can edit the file under its new name before the runner looks. */
    public function testTheNextEditUnderAnotherNamePutsTheFileBackFirst(): void
    {
        $this->stoppedEdit($this->torn());
        $renamed = $this->folder . '/My Movie (2020).mkv';
        rename($this->file, $renamed);
        $seen = '';

        $edited = MatroskaHeaderKeeperFactory::create(keptIn: $this->kept(), logger: $this->logger)->edit($renamed, static function () use (&$seen, $renamed): Result {
            $seen = md5_file($renamed);

            return Result::success();
        });

        self::assertTrue($edited->isSuccess());
        self::assertSame(md5($this->bytes), $seen);
        self::assertSame([], $this->files()->all());
    }

    /** The mkvpropedit of a worker that was killed goes on, and two of them in one file would damage it. */
    public function testTheNextEditWaitsUntilTheKilledWorkersToolCanWriteNoMore(): void
    {
        $this->stoppedEdit($this->torn());
        touch($this->files()->all()[0]);
        $waited = 0;
        $pause = function (int $microseconds) use (&$waited): void {
            $waited += $microseconds;
            $this->clock->advance($microseconds / 1_000_000);
            self::assertSame(md5($this->torn()), md5_file($this->file));
        };

        $edited = MatroskaHeaderKeeperFactory::create(clock: $this->clock, pause: $pause, keptIn: $this->kept(), logger: $this->logger)->edit($this->file, static fn(): Result => Result::success());

        self::assertTrue($edited->isSuccess());
        self::assertGreaterThanOrEqual(SettingsRegistry::STOPPED_MKV_EDIT_QUIET_SECONDS * 1_000_000, $waited);
        self::assertCount(1, $this->warnings());
    }

    /** A second stop, in the middle of putting the bytes back, leaves some of them written and the kept file whole. */
    public function testAFileWhoseBytesWentBackOnlyInPartIsPutBackWhole(): void
    {
        $torn = $this->torn() . Mkv::element(Mkv::TRACKS, Mkv::track(1, 1) . Mkv::track(2, 2));
        $front = (int) strpos($this->bytes, Mkv::TRACKS);
        foreach ([4, $front, $front + 2] as $written) {
            $this->stoppedEdit(substr($this->bytes, 0, $written) . substr($torn, $written));

            self::assertTrue($this->duty()->tick()->isSuccess());

            $this->assertFileAsItWas();
            self::assertSame([], $this->files()->all());
        }
    }

    /** The edit runs as it did before there was such a file, and nothing says that the file would be put back later. */
    public function testAnEditRunsWhereTheDataRootTakesNoFile(): void
    {
        file_put_contents($this->kept(), 'a file where the folder would be');
        $fullDisk = FileTransferFactory::crossDeviceWritingWith(static fn($out, string $chunk): false => false);
        $keeper = MatroskaHeaderKeeperFactory::create($fullDisk, keptIn: $this->kept(), logger: $this->logger);

        self::assertTrue($keeper->edit($this->file, static fn(): Result => Result::success())->isSuccess());
        $failed = $keeper->edit($this->file, $this->tears(...));

        self::assertSame(HeaderLoss::NotPutBack, $failed->getFailureReason());
        self::assertStringNotContainsString('Tabularr puts it back', $failed->getMessage());
    }

    /** An edit that ends by itself, well or not, leaves nothing behind, and one whose file could not be put back does. */
    public function testOnlyAnEditThatCouldNotPutItsFileBackLeavesItsHeader(): void
    {
        $keeper = MatroskaHeaderKeeperFactory::create(keptIn: $this->kept());
        self::assertTrue($keeper->edit($this->file, function (): Result {
            self::assertCount(1, $this->files()->all());

            return Result::success();
        })->isSuccess());
        self::assertSame([], $this->files()->all());
        self::assertTrue($keeper->edit($this->file, $this->tears(...))->isFailure());
        self::assertSame([], $this->files()->all());

        $fullDisk = FileTransferFactory::crossDeviceWritingWith(static fn($out, string $chunk): false => false);
        $failed = MatroskaHeaderKeeperFactory::create($fullDisk, keptIn: $this->kept())->edit($this->file, $this->tears(...));

        self::assertTrue($failed->isFailure());
        self::assertSame(HeaderLoss::NotPutBack, $failed->getFailureReason());
        self::assertStringContainsString("\nTabularr puts it back once the file can be read and written again.\n", $failed->getMessage());
        $this->letItRest();
        self::assertFalse($this->duty()->tick()->isFailure());
        $this->assertFileAsItWas();
        self::assertSame([], $this->files()->all());
    }

    /**
     * btrfs refuses to cut a file inside a block while it is full, so a failed edit left up to a block after the end of a file that
     * was put back. They go once the disk has room, and nothing says so on the Events page, because nothing was wrong.
     */
    public function testWhatAFullDiskLeftAtTheEndIsCutOffOnceItHasRoom(): void
    {
        self::assertSame('The edit failed, and the file was put back as it was before it, except for 636 bytes that the edit added at its end, which Tabularr cuts off once the disk has room.', $this->failsOnAFullDisk($this->bytes, 636));
        self::assertCount(1, $this->files()->all());
        $this->letTheRecordRest();

        $full = $this->duty(transfer: $this->refusesToCut());
        self::assertTrue($full->tick()->isNoOp());
        self::assertSame(strlen($this->bytes) + 636, $this->sizeNow());
        self::assertCount(1, $this->files()->all());

        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertSame(md5($this->bytes), md5_file($this->file));
        self::assertSame(self::DATED, filemtime($this->file));
        self::assertSame([], $this->files()->all());
        self::assertSame([], $this->warnings());
    }

    /** Sonarr can rename the video before the disk has room, and the bytes are at its end there too. */
    public function testWhatAFullDiskLeftIsCutOffUnderTheNewNameToo(): void
    {
        $place = PathNormalizer::normalize($this->folder . '/My Movie (2020).mkv');
        $db = $this->libraryDatabase($this->folder . '/db')->getDb();
        $this->seedVideo($db, $this->seedShow($db, 'A', $this->folder), $this->folder . '/Another.mkv', []);
        self::assertTrue($db->exec('DELETE FROM media_files'));
        $id = $this->seedFile($db, PathNormalizer::normalize($this->file), 1, deletedAt: $this->seededAt);
        self::assertTrue($db->exec("UPDATE media_files SET deleted_reason = '" . DeleteReason::MISSING . "' WHERE id = " . $id));
        $this->seedFile($db, $place, 1);
        $this->failsOnAFullDisk($this->bytes, 636);
        $this->letTheRecordRest();
        rename($this->file, $place);

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame(md5($this->bytes), md5_file($place));
        self::assertSame([], $this->files()->all());
    }

    /** @return iterable<string, array{\Closure(string): string, int}> What became of the file before the disk had room, and how much later it was written. */
    public static function filesThatAreNoLongerTheOne(): iterable
    {
        yield 'it grew' => [static fn(string $bytes): string => $bytes . 'more', 0];
        yield 'its end was written over' => [static fn(string $bytes): string => substr($bytes, 0, -3) . 'new', 0];
        yield 'its picture and sound are another file\'s' => [static fn(string $bytes): string => str_replace('picture', 'another', $bytes), 0];
        yield 'it was written since' => [static fn(string $bytes): string => $bytes, 5];
        yield 'it was cut off already' => [static fn(string $bytes): string => substr($bytes, 0, -636), 0];
    }

    /** @param \Closure(string): string $becomes */
    #[DataProvider('filesThatAreNoLongerTheOne')]
    public function testOnlyTheFileThatWasLeftSoIsCut(\Closure $becomes, int $later): void
    {
        $this->failsOnAFullDisk($this->bytes, 636);
        $this->letTheRecordRest();
        $dated = (int) filemtime($this->file);
        file_put_contents($this->file, $now = $becomes((string) file_get_contents($this->file)));
        touch($this->file, $dated + $later);

        self::assertFalse($this->duty()->tick()->isFailure());

        self::assertSame(md5($now), md5_file($this->file));
        self::assertSame([], $this->files()->all());
    }

    /** A second edit on the disk that is still full takes the place of the first one's record, so what both left is cut off. */
    public function testWhatTwoFailedEditsLeftIsCutOffTogether(): void
    {
        $this->failsOnAFullDisk($this->bytes, 600);
        $this->failsOnAFullDisk((string) file_get_contents($this->file), 36);
        $untouched = MatroskaHeaderKeeperFactory::create($this->refusesToCut(), keptIn: $this->kept())->edit($this->file, static fn(): Result => Result::commandFailure('mkvpropedit did not start'));
        self::assertTrue($untouched->isFailure());
        self::assertSame(strlen($this->bytes) + 636, $this->sizeNow());
        $this->letTheRecordRest();

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame(md5($this->bytes), md5_file($this->file));
        self::assertSame([], $this->files()->all());
    }

    /** An edit that succeeds writes the file anew, so nothing is owed to it any more, and one on a disk with room again cuts the bytes off first. */
    public function testTheNextEditSettlesWhatIsOwed(): void
    {
        $this->failsOnAFullDisk($this->bytes, 636);
        $seen = 0;
        $edits = function () use (&$seen): Result {
            $seen = $this->sizeNow();

            return Result::success();
        };
        self::assertTrue(MatroskaHeaderKeeperFactory::create($this->refusesToCut(), keptIn: $this->kept())->edit($this->file, $edits)->isSuccess());
        self::assertSame(strlen($this->bytes) + 636, $seen);
        self::assertSame([], $this->files()->all());

        file_put_contents($this->file, $this->bytes);
        $this->failsOnAFullDisk($this->bytes, 636);
        self::assertTrue(MatroskaHeaderKeeperFactory::create(keptIn: $this->kept())->edit($this->file, $edits)->isSuccess());
        self::assertSame(strlen($this->bytes), $seen);
    }

    /**
     * An edit that adds `$added` bytes to the file, which holds `$before`, and fails on a disk that refuses to cut them off.
     * What it says is returned.
     */
    private function failsOnAFullDisk(string $before, int $added): string
    {
        $failed = MatroskaHeaderKeeperFactory::create($this->refusesToCut(), keptIn: $this->kept())->edit($this->file, function () use ($before, $added): Result {
            // The start of an element, as mkvpropedit writes one at the end of a file.
            file_put_contents($this->file, $before . Mkv::element(Mkv::VOID, str_repeat('x', $added - 5)));

            return Result::commandFailure('mkvpropedit exited with code 2');
        });
        self::assertTrue($failed->isFailure());

        return $failed->getMessage();
    }

    /** Puts pieces back as a full btrfs disk lets it, which leaves the file as long as it is. */
    private function refusesToCut(): \App\Core\Files\FileTransfer
    {
        $transfer = self::createStub(\App\Core\Files\FileTransfer::class);
        $transfer->method('syncToDisk')->willReturn(true);
        $transfer->method('putBackPieces')->willReturnCallback(function (string $path, \Closure $pieces, int $size, int $modifiedAt): Result {
            touch($path, $modifiedAt);

            return Result::successWithInt($this->sizeNow() - $size);
        });

        return $transfer;
    }

    /** Dates the record alone to before the time nothing may have written it for, because the video has its old date again. */
    private function letTheRecordRest(): void
    {
        array_map(static fn(string $path): bool => touch($path, time() - SettingsRegistry::STOPPED_MKV_EDIT_QUIET_SECONDS - 5), $this->files()->all());
        clearstatcache();
    }

    private function sizeNow(): int
    {
        clearstatcache();

        return (int) filesize($this->file);
    }

    /** Leaves the video as `$left` and its header under the data root, as an edit that was stopped there does. */
    private function stoppedEdit(string $left): void
    {
        $file = $this->files()->of($this->file);
        self::assertInstanceOf(KeptHeaderFile::class, $file);
        $layout = MatroskaLayout::read($this->file);
        self::assertNotNull($layout);
        $content = [];
        foreach ($layout->contentPlaces() as $place) {
            $content[$place['offset']] = substr($this->bytes, $place['offset'], $place['length']);
        }
        self::assertTrue($file->begin($this->file, $layout, self::DATED, $content, [MatroskaSegment::ID_TRACKS, MatroskaSegment::ID_INFO, MatroskaSegment::ID_TAGS]));
        foreach ($layout->spans as $span) {
            $file->add(substr($this->bytes, $span['start'], $span['end'] - $span['start']));
        }
        self::assertTrue($file->finish());
        $file->leave();
        file_put_contents($this->file, $left);
        $this->letItRest();
    }

    /** Dates the video and its kept header to before the time nothing may have written them for. */
    private function letItRest(): void
    {
        foreach ([$this->file, ...$this->files()->all()] as $path) {
            touch($path, time() - SettingsRegistry::STOPPED_MKV_EDIT_QUIET_SECONDS - 5);
        }
    }

    /** @return Result<null> */
    private function tears(): Result
    {
        file_put_contents($this->file, $this->torn());

        return Result::commandFailure('mkvpropedit exited with code 2');
    }

    private function torn(): string
    {
        return substr_replace($this->bytes, "\xEC", (int) strpos($this->bytes, Mkv::TRACKS), 1);
    }

    private function duty(?UnreachableRootGuard $guard = null, ?WritePolicy $policy = null, ?\App\Core\Files\FileTransfer $transfer = null): StoppedMkvEditsDuty
    {
        $database = $this->openLibraryDatabase();
        $runners = new SqliteRunnerFactory();

        return new StoppedMkvEditsDuty(
            $this->files(),
            MatroskaHeaderKeeperFactory::create($transfer, keptIn: $this->kept(), logger: $this->logger),
            $guard ?? ProbeGuardFactory::probesEverything(),
            $policy ?? FixedWritePolicy::readAndWrite(),
            $this->clock,
            $this->logger,
            new LiveFileFinder(new MediaFileRepository($database, $this->logger, $runners), new MediaFileEventRepository($database, $runners, $this->logger), $this->logger),
            new ResultHandler($this->logger),
        );
    }

    private function files(): KeptHeaderFiles
    {
        return new KeptHeaderFiles($this->kept());
    }

    private function kept(): string
    {
        return $this->folder . '/mkv-edits';
    }

    /** @return list<string> */
    private function warnings(): array
    {
        return array_values(array_map(static fn(array $entry): string => implode('', (array) $entry['message']), array_filter($this->logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Warning)));
    }

    private function assertFileAsItWas(): void
    {
        clearstatcache();
        self::assertSame([strlen($this->bytes), self::DATED, md5($this->bytes)], [filesize($this->file), filemtime($this->file), md5_file($this->file)]);
    }
}
