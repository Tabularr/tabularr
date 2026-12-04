<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Files;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\MediaFile;
use App\Web\Http\Response;
use App\Web\Services\Files\DownloadFileLocator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Download File reaches the folders Upload Files reaches and no others: a library folder,
 * found by its spelling first and then by where it lands on disk. A folder outside every
 * library, a work folder, a linked folder that leads out and a file that is a link to
 * outside are each refused.
 */
#[AllowMockObjectsWithoutExpectations]
final class DownloadFileLocatorTest extends TestCase
{
    use UnreadableMediaFiles;
    use CreatesTemporaryDirectories;
    use CreatesDirectoryLinks;

    private string $library;
    private string $outside;
    private string $workFolder;

    protected function setUp(): void
    {
        $base = PathNormalizer::normalize($this->createTemporaryDirectory('download-locator'));
        $this->library = $base . '/library';
        $this->outside = $base . '/outside';
        $this->workFolder = $base . '/work';
        foreach ([$this->library . '/Show', $this->outside, $this->workFolder] as $folder) {
            mkdir($folder, 0777, true);
        }
        file_put_contents($this->library . '/Show/E01.mkv', 'episode');
        file_put_contents($this->outside . '/secret.txt', 'secret');
        file_put_contents($this->workFolder . '/E02.mkv', 'work');
    }

    public function testAFileInALibraryFolderIsFoundByItsRealPath(): void
    {
        $located = $this->locator($this->row($this->library . '/Show/E01.mkv'))->locate(5);

        self::assertIsArray($located);
        self::assertTrue(PathNormalizer::equalsOnDisk($this->library . '/Show/E01.mkv', $located['path']));
        self::assertSame('E01.mkv', $located['name']);
    }

    /** A row naming a file outside every library is refused before the disk is asked about it. */
    public function testAPathOutsideEveryLibraryIsRefusedByItsSpelling(): void
    {
        $disk = new InProcessDiskQuestions();
        $guard = ProbeGuardFactory::silentShare('//attacker/share', $disk);

        $refusal = $this->locator($this->row('//attacker/share/secret.txt'), $guard)->locate(5);

        $this->assertRefused($refusal, 403, DownloadFileLocator::OUTSIDE_LIBRARIES);
        self::assertSame([], $disk->asked);
    }

    public function testAFileOutsideEveryLibraryOnThisDiskIsRefused(): void
    {
        $this->assertRefused($this->locator($this->row($this->outside . '/secret.txt'))->locate(5), 403, DownloadFileLocator::OUTSIDE_LIBRARIES);
    }

    public function testAStoredPathWhoseTraversalLeavesTheLibraryIsRefused(): void
    {
        $this->assertRefused(
            $this->locator($this->row($this->library . '/Show/../../outside/secret.txt'))->locate(5),
            403,
            DownloadFileLocator::OUTSIDE_LIBRARIES,
        );
    }

    /** Upload refuses a work folder, so Download does too, where the player plays from one. */
    public function testAWorkFolderIsNotALibraryFolderHere(): void
    {
        $this->assertRefused($this->locator($this->row($this->workFolder . '/E02.mkv'))->locate(5), 403, DownloadFileLocator::OUTSIDE_LIBRARIES);
    }

    /** A folder inside a library that links out lands outside, as an upload into it would. */
    #[DataProvider('directoryLinkKinds')]
    public function testAFileThroughALinkedFolderThatLeadsOutIsRefused(string $kind): void
    {
        $this->createDirectoryLink($kind, $this->outside, $this->library . '/linked');

        $this->assertRefused($this->locator($this->row($this->library . '/linked/secret.txt'))->locate(5), 403, DownloadFileLocator::OUTSIDE_LIBRARIES);
    }

    /** A linked folder that lands inside another library folder is a library folder. */
    #[DataProvider('directoryLinkKinds')]
    public function testAFileThroughALinkedFolderThatStaysInsideIsFound(string $kind): void
    {
        $this->createDirectoryLink($kind, $this->library . '/Show', $this->library . '/Alias');

        $located = $this->locator($this->row($this->library . '/Alias/E01.mkv'))->locate(5);

        self::assertIsArray($located);
        self::assertTrue(PathNormalizer::equalsOnDisk($this->library . '/Show/E01.mkv', $located['path']));
    }

    /** A file that is itself a link to outside every library sits in a library folder, and is still refused. */
    public function testAFileThatIsALinkToOutsideIsRefused(): void
    {
        $link = $this->library . '/Show/secret.txt';
        if (!@symlink($this->outside . '/secret.txt', $link)) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }
        try {
            $this->assertRefused($this->locator($this->row($link))->locate(5), 403, DownloadFileLocator::OUTSIDE_LIBRARIES);
        } finally {
            @unlink($link);
        }
    }

    public function testATrashedRowIsNotFound(): void
    {
        $this->assertRefused($this->locator($this->row($this->library . '/Show/E01.mkv', '2026-11-01 00:00:00'))->locate(5), 404, 'File not found');
    }

    public function testAMissingRowIsNotFound(): void
    {
        $this->assertRefused($this->locator(null)->locate(5), 404, 'File not found');
    }

    public function testAFileGoneFromDiskIsNotAccessible(): void
    {
        $this->assertRefused($this->locator($this->row($this->library . '/Show/E09.mkv'))->locate(5), 404, 'File not accessible on disk');
    }

    /** A file the database did not answer about is refused as unavailable, not as not found. */
    public function testAFileReadThatFailsIsRefusedAsUnavailable(): void
    {
        $located = $this->locator(null, files: $this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable')))->locate(5);

        self::assertSame(503, $located instanceof \App\Web\Http\Response ? $located->getStatusCode() : 200);
    }

    /**
     * A stored path with a NUL byte names no file, so the download is refused as not found
     * before the disk is asked, and the refusal is logged at Warning with the byte shown as
     * `\0` rather than written raw into the log.
     */
    public function testAStoredPathWithANulByteIsRefusedBeforeTheDiskIsAsked(): void
    {
        $disk = new InProcessDiskQuestions();
        $logger = new SpyLogger();

        $refusal = $this->locator($this->row($this->library . "/Show/a\0b.mkv"), ProbeGuardFactory::silentShare('//nas/media', $disk), null, $logger)->locate(5);

        $this->assertRefused($refusal, 404, 'File not found');
        $warnings = $logger->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('/Show/a\0b.mkv, holds a NUL byte', $warnings[0]);
        foreach ($logger->entries as $entry) {
            self::assertIsString($entry['message']);
            self::assertStringNotContainsString("\0", $entry['message']);
        }
        self::assertSame([], $disk->asked);
    }

    private function locator(?MediaFile $row, ?UnreachableRootGuard $rootGuard = null, ?MediaFileRepository $files = null, ?LoggerInterface $logger = null): DownloadFileLocator
    {
        $logger ??= self::createStub(LoggerInterface::class);
        if ($files === null) {
            $files = self::createStub(MediaFileRepository::class);
            $files->method('findFileById')->willReturn(FileLookup::found($row));
        }
        $libraries = self::createStub(LibraryRepository::class);
        // A work folder is listed only when asked for, as the repository lists it.
        $libraries->method('listPathStrings')->willReturnCallback(fn(?array $libraryIds = null, bool $includeWorkFolders = false): Result => Result::successWithArray(
            $includeWorkFolders ? [$this->library, $this->workFolder] : [$this->library],
        ));
        $guard = new LibraryPathGuard($libraries, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));

        return new DownloadFileLocator($files, $guard, $rootGuard ?? ProbeGuardFactory::probesEverything(), $logger, new \App\Core\Utils\ResultHandler($logger));
    }

    private function row(string $path, ?string $deletedAt = null): MediaFile
    {
        return new MediaFile(
            id: 5,
            mediaItemId: 1,
            libraryId: 1,
            filePath: $path,
            filename: basename($path),
            fileExtension: pathinfo($path, PATHINFO_EXTENSION),
            fileSize: 7,
            edgeHash: null,
            fileMtime: 0,
            deletedAt: $deletedAt,
            deletedReason: null,
            createdAt: '',
        );
    }

    /** @param Response|array{path: string, name: string} $located */
    private function assertRefused(Response|array $located, int $status, string $message): void
    {
        self::assertInstanceOf(Response::class, $located);
        self::assertSame($status, $located->getStatusCode());
        self::assertStringContainsString($message, $located->getBody());
    }
}
