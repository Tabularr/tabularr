<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Core\Files\FileTransfer;
use App\Core\Files\FittedFileName;
use App\Core\Files\NetworkShareLookup;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DirectoryMaker;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Core\Utils\UniquePathBuilder;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Cleanup\TrashFolder;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FixedDirectoryWriteAccess;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\ReachesLongSharePaths;
use Tests\Support\TrashPathProviderFactory;

/** Pins trash refusals, name collisions, and moves across device boundaries. */
final class TrashFileMoverCoverageTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use ReachesLongSharePaths;

    private string $root;
    private \Tests\Support\RecordedTrashMoves $moves;

    protected function setUp(): void
    {
        $this->moves = new \Tests\Support\RecordedTrashMoves();
        $this->root = $this->createTemporaryDirectory('trash-mover');
        mkdir($this->root . '/library/Title', 0777, true);
        mkdir($this->root . '/trash');
    }

    public function testCollisionPreservesTheOlderTrashFileAndMovesToAUniqueNameAcrossDevices(): void
    {
        $source = $this->root . '/library/Title/movie.mkv';
        file_put_contents($source, 'new');
        mkdir($this->root . '/trash/Trash/Title', 0777, true);
        $existing = $this->root . '/trash/Trash/Title/movie.mkv.trashed';
        file_put_contents($existing, 'old');
        $subject = $this->subject(FileTransferFactory::crossDevice());
        $target = $subject->resolveTarget($source, TrashFolder::of('Trash'));
        self::assertTrue($target->isSuccess());
        $destination = $target->getValue();
        self::assertSame($this->root . '/trash/Trash/Title/movie_1.mkv.trashed', $destination);
        $moved = $subject->moveToTrash($source, $destination, TransferOptions::labeled('custom trash'));
        self::assertTrue($moved->isSuccess());
        self::assertSame(['old', 'new', false], [file_get_contents($existing), file_get_contents($destination), is_file($source)]);
    }

    /**
     * A trash copy across devices keeps the source's mtime, whatever options the caller passed.
     *
     * A restore puts the trashed copy back with its mtime, and the scan calls a file unchanged
     * only when its size and mtime match its row. A copy dated to the trash move came back as a
     * changed file and ended the version the restore had just made live.
     */
    public function testACrossDeviceTrashMoveKeepsTheSourceModificationTime(): void
    {
        $source = $this->root . '/library/Title/movie.mkv';
        file_put_contents($source, 'original');
        touch($source, 1_700_000_000);
        $subject = $this->subject(FileTransferFactory::crossDevice());
        $destination = $this->root . '/trash/Trash/Title/movie.mkv.trashed';

        $moved = $subject->moveToTrash($source, $destination, TransferOptions::labeled('trash'));

        self::assertTrue($moved->isSuccess());
        clearstatcache();
        self::assertSame(1_700_000_000, filemtime($destination));
    }

    public function testFailedCrossDeviceCopyPreservesTheSourceAndPropagatesTheFailure(): void
    {
        $source = $this->root . '/library/Title/movie.mkv';
        file_put_contents($source, 'original');
        $destination = $this->root . '/trash/new/Title/movie.mkv.trashed';
        $subject = $this->subject(FileTransferFactory::crossDevice(true));
        $result = $subject->moveToTrash($source, $destination);
        self::assertTrue($result->isFileSystemFailure());
        self::assertStringStartsWith('Failed to move the file to trash: ', $result->getMessage());
        self::assertSame(['original', false], [file_get_contents($source), is_file($destination)]);
    }

    /** A dry run and a refusal both stop before the move, so resolving a target creates nothing. */
    public function testResolvingATargetCreatesNoFolder(): void
    {
        file_put_contents($this->root . '/library/Title/movie.mkv', 'bytes');

        $target = $this->subject(FileTransferFactory::sameDevice())->resolveTarget($this->root . '/library/Title/movie.mkv', TrashFolder::of('Trash'));

        self::assertTrue($target->isSuccess());
        self::assertSame($this->root . '/trash/Trash/Title/movie.mkv.trashed', $target->getValue());
        self::assertDirectoryDoesNotExist($this->root . '/trash/Trash');
    }

    /** A move is recorded as owed before it starts, and the record of a move that failed is taken back (S3). */
    public function testAFailedMoveTakesItsRecordBackAndALandedOneKeepsIt(): void
    {
        $source = $this->root . '/library/Title/movie.mkv';
        file_put_contents($source, 'original');
        $refused = $this->subject(FileTransferFactory::readOnlyUnder($this->root . '/library'));
        $target = $refused->resolveTarget($source, TrashFolder::of('Trash'))->getValue();

        self::assertTrue($refused->moveToTrash($source, $target)->isFailure());
        self::assertSame([], $this->moves->owed);

        $hint = new \App\Library\Files\TrashRecordHint(mediaFileId: 9, heldTitlePath: $this->root . '/library/Title');
        self::assertTrue($this->subject(FileTransferFactory::sameDevice())->moveToTrash($source, $target, null, $hint)->isSuccess());
        self::assertSame([$target], array_keys($this->moves->owed));
        // @phpstan-ignore offsetAccess.nonOffsetAccessible, offsetAccess.notFound (the mover records the move through the fake ledger, which PHPStan does not follow)
        self::assertSame($hint, $this->moves->owed[$target]['hint']);
    }

    /** A file put back left the trash before any ledger recorded it, so its record goes. */
    public function testPutBackTakesTheRecordBack(): void
    {
        $source = $this->root . '/library/Title/movie.mkv';
        file_put_contents($source, 'original');
        $subject = $this->subject(FileTransferFactory::sameDevice());
        $target = $subject->resolveTarget($source, TrashFolder::of('Trash'))->getValue();
        self::assertTrue($subject->moveToTrash($source, $target)->isSuccess());

        self::assertTrue($subject->putBack($target, $source)->isSuccess());
        self::assertSame([], $this->moves->owed);
    }

    /** A move the filesystem refuses removes the trash folders it made, and only those. */
    public function testARefusedMoveRemovesTheFoldersItCreatedAndOnlyThose(): void
    {
        $source = $this->root . '/library/Title/movie.mkv';
        file_put_contents($source, 'original');
        mkdir($this->root . '/trash/Trash');
        $subject = $this->subject(FileTransferFactory::readOnlyUnder($this->root . '/library'));

        $moved = $subject->moveToTrash($source, $subject->resolveTarget($source, TrashFolder::of('Trash'))->getValue());

        self::assertTrue($moved->isFileSystemFailure());
        self::assertDirectoryDoesNotExist($this->root . '/trash/Trash/Title');
        self::assertDirectoryExists($this->root . '/trash/Trash', 'A folder that was there before stays.');
        self::assertSame('original', file_get_contents($source));
    }

    /** A move reports the folders it made, which a put-back hands to removeFolders(). */
    public function testAMoveReportsTheFoldersItCreatedAndRemoveFoldersKeepsOneAFileReached(): void
    {
        $source = $this->root . '/library/Title/movie.mkv';
        file_put_contents($source, 'bytes');
        $subject = $this->subject(FileTransferFactory::sameDevice());
        $target = $subject->resolveTarget($source, TrashFolder::of('Trash'))->getValue();

        $moved = $subject->moveToTrash($source, $target);

        self::assertSame([$this->root . '/trash/Trash', $this->root . '/trash/Trash/Title'], $moved->getValue());
        file_put_contents($this->root . '/trash/Trash/other.trashed', 'another file');
        self::assertTrue($subject->putBack($target, $source)->isSuccess());
        $subject->removeFolders($moved->getValue());
        self::assertDirectoryDoesNotExist($this->root . '/trash/Trash/Title');
        self::assertDirectoryExists($this->root . '/trash/Trash', 'A folder another file reached stays.');
    }

    public function testReadOnlyTrashTargetPreservesTheSourceAndExistingTarget(): void
    {
        $source = $this->root . '/library/Title/movie.mkv';
        $destination = $this->root . '/trash/movie.mkv.trashed';
        file_put_contents($source, 'original');
        file_put_contents($destination, 'existing');
        $result = $this->subject(FileTransferFactory::readOnlyUnder($this->root . '/trash'))
            ->moveToTrash($source, $destination);
        self::assertTrue($result->isFileSystemFailure());
        self::assertSame(['original', 'existing'], [file_get_contents($source), file_get_contents($destination)]);
    }

    #[DataProvider('refusalAnswers')]
    public function testMediaTypeRefusalsNameTheActionableConfiguration(string $type, LibraryKind $kind, string $fragment): void
    {
        $subject = $this->subject(FileTransferFactory::sameDevice(), $type, $kind);
        self::assertStringContainsString($fragment, $subject->refusalFor($this->root . '/library/Title/movie.mkv'));
    }

    /** @return iterable<string, array{string, LibraryKind, string}> */
    public static function refusalAnswers(): iterable
    {
        yield 'work folder' => ['unknown', LibraryKind::WorkFolder, 'this file is in a work folder:'];
        yield 'unknown library' => ['unknown', LibraryKind::Library, 'is set to "Unknown"'];
        yield 'empty media type' => ['', LibraryKind::Library, 'is set to "Unknown"'];
    }

    public function testUnconfiguredPathExplainsThatNoLibraryCoversIt(): void
    {
        $subject = $this->subject(FileTransferFactory::sameDevice());
        self::assertStringStartsWith('No configured library path covers this file', $subject->refusalFor($this->root . '/outside/movie.mkv'));
    }

    #[DataProvider('libraryTypes')]
    public function testEveryLibraryTypeTheTrashLaysOutHasNoRefusal(string $type): void
    {
        self::assertSame('', $this->subject(FileTransferFactory::sameDevice(), $type)->refusalFor($this->root . '/library/Title/track.mp3'));
    }

    /** @return iterable<string, array{string}> */
    public static function libraryTypes(): iterable
    {
        yield 'movie' => ['movie'];
        yield 'series' => ['series'];
        yield 'music' => ['music'];
    }

    /** A Music file in a work folder keeps the work folder's sentence, which offers no page. */
    public function testAMusicFileInAWorkFolderKeepsItsOwnRefusal(): void
    {
        $refusal = $this->subject(FileTransferFactory::sameDevice(), 'unknown', LibraryKind::WorkFolder)
            ->refusalFor($this->root . '/library/Artist/Album/01 - Track.mp3');

        self::assertSame(
            NameMark::fromStars('Trash only handles files in *Movie*, *Series*, and *Music* libraries, and this file is in a work folder: ')
            . $this->root . '/library/Artist/Album/01 - Track.mp3',
            $refusal,
        );
    }

    /** A Music file outside every library keeps the sentence that names Settings, Libraries. */
    public function testAMusicFileOutsideEveryLibraryKeepsItsOwnRefusal(): void
    {
        $refusal = $this->subject(FileTransferFactory::sameDevice(), 'music')->refusalFor($this->root . '/outside/Artist/Album/01 - Track.mp3');

        self::assertSame(
            'No configured library path covers this file, so it has no media type and trash cannot place it. '
            . 'Add the folder under ' . NameMark::of(SettingsPath::Libraries->value) . ': ' . $this->root . '/outside/Artist/Album/01 - Track.mp3',
            $refusal,
        );
    }

    /** The guard asked before a move refuses a folder above the title, and creates nothing. */
    public function testTheGuardBeforeAMoveRefusesAFolderAboveTheTitleAndCreatesNothing(): void
    {
        $source = $this->root . '/library/Title/track.mp3';
        $subject = $this->subject(FileTransferFactory::sameDevice(), 'music', directories: [$this->root . '/library']);

        self::assertSame(
            'The folder ' . PathNormalizer::forDisplay($this->root . '/library') . ' holds more than the title Title, so its files stay where they are. Choose the titles, or the folder of one title.',
            $subject->refusalBeforeMove($source),
        );
        self::assertDirectoryDoesNotExist($this->root . '/trash/Trash', 'Asking created no trash folder.');
        self::assertSame('', $this->subject(FileTransferFactory::sameDevice(), 'music')->refusalBeforeMove($source));
    }

    /** The folder of one title is what a person points the trash at, so its files may go (S14). */
    public function testTheGuardAllowsTheFolderOfOneTitle(): void
    {
        $source = $this->root . '/library/Title/track.mp3';

        self::assertSame('', $this->subject(FileTransferFactory::sameDevice(), 'music', directories: [$this->root . '/library/Title'])->refusalBeforeMove($source));
    }

    public function testPutBackReturnsATrashedFileToItsFolder(): void
    {
        $source = $this->root . '/library/Artist/Album/01 - Track.mp3';
        $trashed = $this->root . '/trash/Trash/Artist/Album/01 - Track.mp3.trashed';
        mkdir(dirname($trashed), 0777, true);
        file_put_contents($trashed, 'audio');

        $result = $this->subject(FileTransferFactory::sameDevice(), 'music')->putBack($trashed, $source);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['audio', false], [file_get_contents($source), is_file($trashed)]);
    }

    public function testPutBackRefusesAnOriginalNamePastTheNameLimit(): void
    {
        $source = $this->root . '/library/Title/' . str_repeat('a', 252) . '.mkv';
        $trashed = $this->root . '/trash/Trash/Title/short.mkv.trashed';
        mkdir(dirname($trashed), 0777, true);
        file_put_contents($trashed, 'older');

        $result = $this->subject(FileTransferFactory::sameDevice())->putBack($trashed, $source);

        self::assertTrue($result->isFileSystemFailure());
        self::assertStringEndsWith('is ' . FittedFileName::measure(256, new NetworkShareLookup()->nameLengthUnit(dirname($source))) . ', past the 255 a file name can hold. The file stays at ' . PathNormalizer::forDisplay($trashed) . '.', $result->getMessage());
        self::assertSame('older', file_get_contents($trashed));
    }

    public function testPutBackNeverReplacesWhatTookTheOriginalPath(): void
    {
        $source = $this->root . '/library/Title/movie.mkv';
        $trashed = $this->root . '/trash/Trash/Title/movie.mkv.trashed';
        file_put_contents($source, 'newer');
        mkdir(dirname($trashed), 0777, true);
        file_put_contents($trashed, 'older');

        $result = $this->subject(FileTransferFactory::sameDevice())->putBack($trashed, $source);

        self::assertTrue($result->isFileSystemFailure());
        self::assertSame(['newer', 'older'], [file_get_contents($source), file_get_contents($trashed)]);
    }

    /**
     * A file whose share path passes MAX_PATH gets a trash path past it too, and goes there
     * and back, because every PHP file call on the way opens the device spelling the scan uses.
     */
    #[Group('long-share-path')]
    public function testAFileOnALongSharePathIsTrashedAndPutBack(): void
    {
        $title = self::longFolderName('t') . '/' . self::longFolderName('s');
        $this->requireLongShareSpelling($this->root . '/library');
        $folder = $this->longShareFolder($this->root . '/library', $title);
        $local = $this->root . '/library/' . $title . '/Episode.mkv';
        file_put_contents($local, 'video');
        $this->root = $this->shareSpellingOf($this->root);
        $source = $folder . '/Episode.mkv';
        $subject = $this->subject(FileTransferFactory::measuringDevices(), 'series');

        $target = $subject->resolveTarget($source, TrashFolder::of('Trash'));
        self::assertTrue($target->isSuccess(), $target->getMessage());
        $trashed = $subject->moveToTrash($source, $target->getValue());

        self::assertTrue($trashed->isSuccess(), $trashed->getMessage());
        self::assertFalse(is_file($local));
        $back = $subject->putBack($target->getValue(), $source);
        self::assertTrue($back->isSuccess(), $back->getMessage());
        self::assertSame('video', (string) file_get_contents($local));
    }

    public function testUnwritableTrashRootRefusesBothTheDialogAndTheMovePlan(): void
    {
        $subject = $this->subject(FileTransferFactory::sameDevice(), detail: 'Read-only file system');
        $source = $this->root . '/library/Title/movie.mkv';
        self::assertStringContainsString('Read-only file system', $subject->refusalFor($source));
        $target = $subject->resolveTarget($source, TrashFolder::of('Trash'));
        self::assertTrue($target->isInvalidArgumentFailure());
        self::assertStringContainsString('Read-only file system', $target->getMessage());
    }

    /** Refuses directory creation outside this test's fixture tree. */
    private function containedDirectoryMaker(): DirectoryMaker
    {
        return new DirectoryMaker(function (string $directory): bool {
            self::assertTrue(PathNormalizer::isDescendantOrSelf($directory, $this->root));

            return @mkdir(WindowsLongPath::forPhp($directory), 0777, true);
        });
    }

    /**
     * Builds the real path and type resolvers over temporary library roots.
     *
     * @param list<string> $directories The run's selected directories.
     */
    private function subject(FileTransfer $transfer, string $type = 'movie', LibraryKind $kind = LibraryKind::Library, ?string $detail = null, array $directories = []): TrashFileMover
    {
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn($this->root . '/trash');
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $libraries = FixedLibraryRegistry::of([new Library('test', 'Test', '', [new LibraryPath($this->root . '/library', $type, 1, null, false)], $kind)]);
        $titles = new TitlePathResolver($libraries, new MountMapResolver($config, $logger));
        $context = new RuntimeProcessContext();
        $context->setMainProcessName('Trash');
        $access = $detail === null ? FixedDirectoryWriteAccess::allWritable()
            : FixedDirectoryWriteAccess::refusing([$this->root . '/trash' => $detail]);
        $provider = TrashPathProviderFactory::create($config, $context, $titles, new UniquePathBuilder(), $this->containedDirectoryMaker(), $access, moves: $this->moves);
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn($directories);
        return new TrashFileMover($runOptions, $logger, new ResultHandler($logger), $provider, $titles, new MediaTypeClassifier($libraries), $libraries, $transfer);
    }
}
