<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Files;

use App\Config\Config;
use App\Core\Files\DiskOps;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\MediaFile;
use App\Library\Restore\TrashSourceResolver;
use App\Web\Http\Response;
use App\Web\Services\Files\PlayableFileLocator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\ReachesLongSharePaths;

/**
 * The shared guard chain behind every endpoint that opens a media file itself.
 *
 * Two contracts are pinned here. The first is the containment rule for a live row:
 * inside a configured library path or nothing, including the confusable-sibling case
 * (`/lib` vs `/lib-extra`) where only the trailing separator keeps the intruder out.
 *
 * A soft-deleted row is not a refusal. A trashed copy that is on disk must be admitted,
 * and the path handed back must be the trashed one, not the row's original location.
 * Without that, a trashed MKV carrying E-AC-3 or DTS audio played its video in silence.
 */
final class PlayableFileLocatorTest extends TestCase
{
    use UnreadableMediaFiles;
    use CreatesTemporaryDirectories;
    use ReachesLongSharePaths;
    use \Tests\Support\Temp\CreatesDirectoryLinks;

    private MediaFileRepository&Stub $mediaFileRepository;
    private LibraryRepository&Stub $libraryRepository;
    private Config&Stub $config;

    private string $libDir = '';
    private string $insideFile = '';
    private string $siblingDir = '';
    private string $siblingFile = '';
    private string $trashDir = '';
    private string $trashedFile = '';
    private string $workDir = '';
    private string $workFile = '';

    protected function setUp(): void
    {
        $this->mediaFileRepository = self::createStub(MediaFileRepository::class);
        $this->libraryRepository = self::createStub(LibraryRepository::class);
        $this->config = self::createStub(Config::class);

        $uid = uniqid();
        $base = sys_get_temp_dir();
        $this->libDir = $base . '/pfl_lib_' . $uid;
        // Shares the library dir's full name as a string prefix.
        $this->siblingDir = $this->libDir . '-extra';
        $this->trashDir = $base . '/pfl_trash_' . $uid;
        $this->workDir = $base . '/pfl_work_' . $uid;
        mkdir($this->libDir);
        mkdir($this->workDir);
        mkdir($this->siblingDir);
        mkdir($this->trashDir);
        $this->insideFile = $this->libDir . '/media.mkv';
        $this->siblingFile = $this->siblingDir . '/media.mkv';
        $this->trashedFile = $this->trashDir . '/media.mkv';
        $this->workFile = $this->workDir . '/media.srt';
        file_put_contents($this->workFile, 'x');
        file_put_contents($this->insideFile, 'x');
        file_put_contents($this->siblingFile, 'x');
        file_put_contents($this->trashedFile, 'x');

        $this->libraryRepository->method('listPathStrings')->willReturnCallback(
            fn(?array $libraryIds = null, bool $includeWorkFolders = false): Result => Result::successWithArray(
                $includeWorkFolders ? [$this->libDir, $this->workDir] : [$this->libDir],
            ),
        );
        $this->config->method('getTrashDir')->willReturn($this->trashDir);
    }

    protected function tearDown(): void
    {
        $this->removeDirectoryLinks();
        foreach ([$this->insideFile, $this->siblingFile, $this->trashedFile, $this->workFile] as $f) {
            @unlink($f);
        }
        foreach ([$this->libDir, $this->siblingDir, $this->trashDir, $this->workDir] as $d) {
            @rmdir($d);
        }
    }

    /**
     * A stored path with a NUL byte names no file, so playing it, or a sidecar at it, is refused
     * as not on disk before the disk is asked, and the refusal is logged at Warning with the
     * byte shown as `\0` rather than written raw into the log.
     */
    public function testAPathWithANulByteIsRefusedBeforeTheDiskIsAsked(): void
    {
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $logger = new SpyLogger();
        $locator = $this->locator(\Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/media', $disk), null, $logger);

        foreach ([$locator->locateFile($this->mediaFile("//nas/media/a\0b.mkv"), 'test'), $locator->locatePath("//nas/media/a\0b.srt", 'test')] as $refused) {
            self::assertInstanceOf(Response::class, $refused);
            self::assertSame(404, $refused->getStatusCode());
        }
        $warnings = $logger->messagesAt(LogLevel::Warning);
        self::assertCount(2, $warnings);
        self::assertStringContainsString('//nas/media/a\0b.mkv, holds a NUL byte', $warnings[0]);
        self::assertStringContainsString('//nas/media/a\0b.srt, holds a NUL byte', $warnings[1]);
        foreach ($logger->entries as $entry) {
            self::assertIsString($entry['message']);
            self::assertStringNotContainsString("\0", $entry['message']);
        }
        self::assertSame([], $disk->asked);
    }

    private function locator(?\App\Core\Files\UnreachableRootGuard $rootGuard = null, ?\App\Library\Scanner\ShareMountPoints $shares = null, ?LoggerInterface $logger = null): PlayableFileLocator
    {
        $logger ??= self::createStub(LoggerInterface::class);

        return new PlayableFileLocator(
            $this->mediaFileRepository,
            new \App\Library\Access\LinkedFileRule($this->libraryRepository, new \App\Core\Utils\ResultHandler($logger)),
            new TrashSourceResolver($logger, \Tests\Support\TrashLocationsFactory::forConfig($this->config)),
            $logger,
            $rootGuard ?? \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            $shares ?? \Tests\Support\Files\InMemoryMountPointRecord::noSharesAnywhere(),
            new \App\Core\Utils\ResultHandler($logger),
        );
    }

    private function mediaFile(string $path, ?string $deletedAt = null, ?string $trashedPath = null, ?string $deletedReason = null): MediaFile
    {
        return new MediaFile(
            id: 1,
            mediaItemId: 1,
            libraryId: 1,
            filePath: $path,
            filename: basename($path),
            fileExtension: 'mkv',
            fileSize: 1,
            edgeHash: null,
            fileMtime: 0,
            deletedAt: $deletedAt,
            deletedReason: $deletedReason,
            createdAt: 'now',
            trashedPath: $trashedPath,
        );
    }

    /**
     * A file on a share that gives no answer is refused at once with a 503, live or trashed,
     * and the share is asked from a child, never in this process.
     */
    public function testAFileOnASilentShareIsRefusedAsNotAnswering(): void
    {
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $locator = $this->locator(\Tests\Support\Files\ProbeGuardFactory::silentShare('//nas/media', $disk));
        $this->mediaFileRepository->method('findFileById')->willReturnOnConsecutiveCalls(
            FileLookup::found($this->mediaFile('//nas/media/Film/film.mkv')),
            FileLookup::found($this->mediaFile('//nas/media/Film/film.mkv', '2026-11-01 00:00:00', '//nas/media/.trash/Film/film.mkv')),
        );

        foreach ([$locator->locate(1, '[Test]'), $locator->locate(1, '[Test]')] as $refusal) {
            self::assertInstanceOf(Response::class, $refusal);
            self::assertSame(503, $refusal->getStatusCode());
            self::assertStringContainsString('not answering', $refusal->getBody());
        }
        self::assertSame(['//nas/media'], $disk->asked, 'The share is asked once, from a child, and then left alone.');
    }

    /**
     * A file under the empty folder of a share an earlier scan saw mounted is refused as not
     * answering, because the share is away and nothing says the file is gone. A file missing
     * beside that folder is still not found. Measured on macOS 27 on 2026-11-11, a share
     * unmounted inside a library answered "no longer on disk" for each of its files.
     */
    public function testAFileUnderAShareThatIsAwayIsRefusedAsNotAnswering(): void
    {
        $point = $this->libDir . '/share';
        mkdir($point);
        try {
            // The share's one indexed file is not in its bare folder, so the folder does not hold its files.
            $indexed = self::createStub(\App\Library\Files\MediaFileScopeRepository::class);
            $indexed->method('spreadLiveFilePathsUnderPath')->willReturn(\App\Core\Models\Result::successWithArray([$point . '/Film (2006)/film.mkv']));
            $shares = new \App\Library\Scanner\ShareMountPoints(
                new \Tests\Support\Files\InMemoryMountPointRecord([\App\Core\Utils\PathNormalizer::normalize($point)]),
                $indexed,
                self::createStub(LoggerInterface::class),
                new \App\Core\Files\ConfiguredMounts('/nonexistent/fstab', '/nonexistent/mounts'),
                new \App\Core\Files\MountTable('/nonexistent/mounts', static fn(): string => "/dev/disk3s1s1 on / (apfs, local)\n"),
            );
            $this->mediaFileRepository->method('findFileById')->willReturnOnConsecutiveCalls(
                FileLookup::found($this->mediaFile($point . '/Film (2006)/film.mkv')),
                FileLookup::found($this->mediaFile($this->libDir . '/Gone (2001)/gone.mkv')),
            );
            $locator = $this->locator(shares: $shares);

            $away = $locator->locate(1, '[Test]');
            $gone = $locator->locate(1, '[Test]');

            self::assertInstanceOf(Response::class, $away);
            self::assertSame(503, $away->getStatusCode());
            self::assertStringContainsString('not mounted', $away->getBody());
            self::assertInstanceOf(Response::class, $gone);
            self::assertSame(404, $gone->getStatusCode());
        } finally {
            rmdir($point);
        }
    }

    /**
     * A file whose share answers a stat and holds an open is refused as not answering, and the
     * next play is refused without asking the share. The child opens the file before this process
     * does. Measured on macOS 27 on 2026-11-11, such a request waited 150 s in its own open()
     * while the child had answered every stat.
     */
    public function testAFileWhoseShareAnswersAStatAndHoldsAnOpenIsRefused(): void
    {
        $file = '//nas/media/Film/film.mkv';
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $disk->holdReads('//nas/media', [
            DiskOps::IS_FILE  => true,
            DiskOps::READABLE => true,
            DiskOps::REALPATH => $file,
            DiskOps::IS_LINK  => false,
        ]);
        $guard = new \App\Core\Files\UnreachableRootGuard(
            new \Tests\Support\Logging\SpyLogger(),
            new \Tests\Support\Clock\SettableMonotonicClock(),
            $disk,
            new \App\Core\Files\MountTable('/nonexistent/mounts'),
        );
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($file)));

        $refusal = $this->locator($guard)->locate(1, '[Test]');
        $next = $this->locator($guard)->locate(1, '[Test]');

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(503, $refusal->getStatusCode());
        self::assertInstanceOf(Response::class, $next);
        self::assertSame(503, $next->getStatusCode(), 'The share is marked, so the next play is refused too.');
        self::assertSame(['//nas/media'], $disk->asked, 'The next play does not ask the share again.');
    }

    /** A file the database did not answer about is refused as unavailable, not as not found. */
    public function testAFileReadThatFailsIsRefusedAsUnavailable(): void
    {
        $unreadable = $this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable'));
        $this->mediaFileRepository->method('findFileById')->willReturnCallback(static fn(int $id): mixed => $unreadable->findFileById($id));

        $located = $this->locator()->locate(5, 'test');

        self::assertSame(503, $located instanceof \App\Web\Http\Response ? $located->getStatusCode() : 200);
    }

    public function testALiveFileInsideALibraryPathIsFound(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideFile)));

        self::assertSame(realpath($this->insideFile), $this->locator()->locate(1, '[Test]'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('directoryLinkKinds')]
    public function testAFileBehindALinkOutsideEveryLibraryIsPlayable(string $kind): void
    {
        $this->createDirectoryLink($kind, $this->siblingDir, $this->libDir . '/linked');
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->libDir . '/linked/media.mkv')));

        self::assertSame(realpath($this->siblingFile), $this->locator()->locate(1, '[Test]'));
    }

    public function testAStoredPathWhoseTraversalEscapesTheLibraryIsDenied(): void
    {
        $path = $this->libDir . '/../' . basename($this->siblingDir) . '/media.mkv';
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($path)));

        $refusal = $this->locator()->locate(1, '[Test]');

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(403, $refusal->getStatusCode());
    }

    public function testAFileSymlinkToAFileOutsideEveryLibraryIsDenied(): void
    {
        $link = $this->libDir . '/config.mkv';
        if (!@symlink($this->siblingFile, $link)) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($link)));

        try {
            $refusal = $this->locator()->locate(1, '[Test]');
        } finally {
            @unlink($link);
        }

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(403, $refusal->getStatusCode());
    }

    /**
     * A trashed copy that is a link could name any file on the host, as a live one could, so it
     * must resolve inside a root too. The trash folder holds plain files.
     */
    public function testATrashedCopyThatIsALinkToAFileOutsideEveryLibraryIsDenied(): void
    {
        $link = $this->trashDir . '/linked.mkv';
        if (!@symlink($this->siblingFile, $link)) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }
        $this->mediaFileRepository->method('findFileById')->willReturn(
            FileLookup::found($this->mediaFile($this->libDir . '/gone.mkv', '2026-01-01 00:00:00', $link)),
        );

        try {
            $refusal = $this->locator()->locate(1, '[Test]');
        } finally {
            @unlink($link);
        }

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(403, $refusal->getStatusCode());
    }

    public function testAFileSymlinkToAFileInsideALibraryIsFound(): void
    {
        $link = $this->libDir . '/alias.mkv';
        if (!@symlink($this->insideFile, $link)) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($link)));

        try {
            $answer = $this->locator()->locate(1, '[Test]');
        } finally {
            @unlink($link);
        }

        self::assertSame(realpath($this->insideFile), $answer);
    }

    /**
     * A file found beside a library file, such as an external subtitle, follows the live rule:
     * inside a root, and a link only when it resolves inside one.
     */
    public function testAPathBesideALibraryFileFollowsTheLiveRule(): void
    {
        $outsideLink = $this->libDir . '/movie.de.srt';
        $insideLink = $this->libDir . '/movie.fr.srt';
        if (!@symlink($this->siblingFile, $outsideLink) || !@symlink($this->insideFile, $insideLink)) {
            @unlink($outsideLink);
            self::markTestSkipped('Cannot create a file symlink here.');
        }

        try {
            $plain = $this->locator()->locatePath($this->workFile, '[Test]');
            $outside = $this->locator()->locatePath($outsideLink, '[Test]');
            $inside = $this->locator()->locatePath($insideLink, '[Test]');
            $notInRoot = $this->locator()->locatePath($this->siblingFile, '[Test]');
        } finally {
            @unlink($outsideLink);
            @unlink($insideLink);
        }

        self::assertSame(realpath($this->workFile), $plain);
        self::assertInstanceOf(Response::class, $outside);
        self::assertSame(403, $outside->getStatusCode());
        self::assertSame(realpath($this->insideFile), $inside);
        self::assertInstanceOf(Response::class, $notInRoot);
        self::assertSame(403, $notInRoot->getStatusCode());
    }

    /** A caller that asks the locator's questions first, with its own after them, gets the same answer. */
    public function testAnswersAskedWithTheCallersOwnQuestionsLocateAsLocatePathDoes(): void
    {
        $outsideLink = $this->libDir . '/movie.de.srt';
        if (!@symlink($this->siblingFile, $outsideLink)) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }
        $guard = \Tests\Support\Files\ProbeGuardFactory::probesEverything();
        $locate = function (string $path) use ($guard): Response|string {
            $questions = PlayableFileLocator::questionsFor($path);
            $questions[] = [\App\Core\Files\DiskOps::STAT, $path];

            return $this->locator($guard)->locateAnswered($path, $guard->ask($questions), '[Test]');
        };

        try {
            $plain = $locate($this->insideFile);
            $outside = $locate($outsideLink);
            $missing = $locate($this->libDir . '/gone.srt');
        } finally {
            @unlink($outsideLink);
        }

        self::assertSame(realpath($this->insideFile), $plain);
        self::assertInstanceOf(Response::class, $outside);
        self::assertSame(403, $outside->getStatusCode());
        self::assertInstanceOf(Response::class, $missing);
        self::assertSame(404, $missing->getStatusCode());
    }

    public function testADirectoryStoredAsAFileIsRefused(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->libDir)));

        $refusal = $this->locator()->locate(1, '[Test]');

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(404, $refusal->getStatusCode());
    }

    /**
     * A file whose share path passes MAX_PATH is found and handed back as Windows names it,
     * backslashed and in the share spelling, which the tool argument turns into `\\?\UNC\…`.
     * Windows names the server in its own case.
     */
    #[Group('long-share-path')]
    public function testALiveFileOnALongSharePathIsFound(): void
    {
        $local = $this->createTemporaryDirectory('pfl-long');
        $this->requireLongShareSpelling($local);
        $long = self::longFolderName('l') . '/' . self::longFolderName('m');
        $folder = $this->longShareFolder($local, $long);
        file_put_contents($local . '/' . $long . '/media.mkv', 'x');
        $library = $this->shareSpellingOf($local);
        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray([$library]));
        $this->libraryRepository = $libraryRepository;
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($folder . '/media.mkv')));

        $found = $this->locator()->locate(1, '[Test]');

        self::assertIsString($found);
        self::assertTrue(PathNormalizer::equalsOnDisk($folder . '/media.mkv', $found), $found);
        self::assertStringStartsWith('\\\\', $found);
        self::assertStringNotContainsString('/', $found);
        self::assertStringNotContainsString('\\\\.\\UNC', $found);
    }

    public function testALiveFileInsideAWorkFolderIsFound(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->workFile)));

        self::assertSame(realpath($this->workFile), $this->locator()->locate(1, '[Test]'));
    }

    public function testAConfusableSiblingSharingTheLibraryPrefixIsDenied(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->siblingFile)));

        $refusal = $this->locator()->locate(1, '[Test]');

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(403, $refusal->getStatusCode());
    }

    public function testAMissingRowIsRefusedWith404(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));

        $refusal = $this->locator()->locate(1, '[Test]');

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(404, $refusal->getStatusCode());
    }

    public function testAnUnreadableLibraryPathListIsRefusedWith500(): void
    {
        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listPathStrings')->willReturn(Result::databaseFailure('paths down'));
        $this->libraryRepository = $libraryRepository;
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found($this->mediaFile($this->insideFile)));

        $refusal = $this->locator()->locate(1, '[Test]');

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(500, $refusal->getStatusCode());
    }

    public function testATrashedCopyOnDiskIsFoundAtItsRecordedPath(): void
    {
        // The row's own file_path is gone (the run moved it); trashed_path is where the
        // bytes actually are, and that is what an ffmpeg session must be pointed at.
        $this->mediaFileRepository->method('findFileById')->willReturn(
            FileLookup::found($this->mediaFile($this->libDir . '/gone.mkv', '2026-01-01 00:00:00', $this->trashedFile)),
        );

        self::assertSame(realpath($this->trashedFile), $this->locator()->locate(1, '[Test]'));
    }

    public function testATrashedCopyIsNotSubjectToTheLibraryContainmentRule(): void
    {
        // The trash directory is outside every library path. Applying the live-file
        // rule here would refuse every trashed copy there is.
        self::assertFalse(str_starts_with($this->trashDir, $this->libDir));
        $this->mediaFileRepository->method('findFileById')->willReturn(
            FileLookup::found($this->mediaFile($this->insideFile, '2026-01-01 00:00:00', $this->trashedFile)),
        );

        self::assertIsString($this->locator()->locate(1, '[Test]'));
    }

    public function testASoftDeletedRowThatKeptNothingIsRefused(): void
    {
        // No recorded path, and no same-named file under the trash dir either.
        @unlink($this->trashedFile);
        $this->mediaFileRepository->method('findFileById')->willReturn(
            FileLookup::found($this->mediaFile($this->insideFile, '2026-01-01 00:00:00')),
        );

        $refusal = $this->locator()->locate(1, '[Test]');

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(404, $refusal->getStatusCode());
    }

    public function testALegacyRowWithNoRecordedPathFallsBackToTheTrashDirectorySearch(): void
    {
        // Rows trashed before media_file_trash_entries existed carry nothing, so the resolver
        // searches the trash dir by basename, which is why $trashedFile is named to
        // match the row's filename.
        $this->mediaFileRepository->method('findFileById')->willReturn(
            FileLookup::found($this->mediaFile($this->insideFile, '2026-01-01 00:00:00')),
        );

        self::assertSame(realpath($this->trashedFile), $this->locator()->locate(1, '[Test]'));
    }

    public function testATrashedCopyIsRefusedWhenTheEndpointDoesNotAllowOne(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(
            FileLookup::found($this->mediaFile($this->insideFile, '2026-01-01 00:00:00', $this->trashedFile)),
        );

        $refusal = $this->locator()->locate(1, '[Test]', false);

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(404, $refusal->getStatusCode());
    }

    /**
     * A library file whose row was retired while a player had it open never went to the trash, so
     * the refusal says what happened to the file, and a copy a task trashed keeps its sentence.
     *
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function retiredLibraryFiles(): iterable
    {
        yield 'changed on disk' => [\App\Library\Files\DeleteReason::CHANGED, 'The file changed on disk after the player opened it. Open it again to play it as it is now.'];
        yield 'renamed' => [\App\Library\Files\DeleteReason::RENAMED, 'The file was renamed after the player opened it. Open it again under its new name.'];
        yield 'moved' => [\App\Library\Files\DeleteReason::MOVED, 'The file moved to another folder after the player opened it. Open it again in its new folder.'];
        yield 'gone from disk' => [\App\Library\Files\DeleteReason::MISSING, 'The file is no longer on disk.'];
        yield 'trashed by a task' => [\App\Library\Files\DeleteReason::TRASHED, 'The trashed copy is no longer available'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('retiredLibraryFiles')]
    public function testARetiredLibraryFileIsRefusedWithWhatHappenedToIt(string $reason, string $message): void
    {
        @unlink($this->trashedFile);
        $this->mediaFileRepository->method('findFileById')->willReturn(
            FileLookup::found($this->mediaFile($this->insideFile, '2026-01-01 00:00:00', null, $reason)),
        );

        $refusal = $this->locator()->locate(1, '[Test]');

        self::assertInstanceOf(Response::class, $refusal);
        self::assertSame(404, $refusal->getStatusCode());
        $error = \App\Core\Utils\Json::decodeArrayOrEmpty($refusal->getBody())['error'] ?? null;
        self::assertIsArray($error);
        self::assertSame($message, $error['message'] ?? null);
    }
}
