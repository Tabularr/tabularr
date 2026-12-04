<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Files;

use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Files\FileTransfer;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Access\LibraryWriteAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedDirectoriesConfig;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FixedDirectoryWriteAccess;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A linked folder inside a writable library leads elsewhere, and a file placed through it lands there. Every
 * placement asks where the folder lands, so nothing reaches a read-only library or a folder outside every library.
 */
final class LinkedFolderPlacementTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    private string $base = '';

    protected function setUp(): void
    {
        $this->base = PathNormalizer::toUnix($this->createTemporaryDirectory('linked-folders'));
        foreach (['movies/Plain', 'series/Show', 'other/Show', 'outside/Away', 'work'] as $folder) {
            mkdir($this->base . '/' . $folder, 0o777, true);
        }
        file_put_contents($this->base . '/movies/Film.mkv', 'film');
        file_put_contents($this->base . '/series/Show/episode.srt', 'cue');
        file_put_contents($this->base . '/outside/Away/kept.srt', 'cue');
    }

    #[DataProvider('directoryLinkKinds')]
    public function testANewFileThroughALinkIntoAReadOnlyLibraryIsRefused(string $kind): void
    {
        $this->createDirectoryLink($kind, $this->base . '/series/Show', $this->base . '/movies/Show');
        $files = $this->files();

        $written = $files->writeFile($this->base . '/movies/Show/tvshow.nfo', '<tvshow/>', TransferOptions::labeled('nfo'));

        self::assertTrue($written->isFailure());
        self::assertStringContainsString('This library is read only', $written->getMessage());
        self::assertSame(['episode.srt'], $this->entries($this->base . '/series/Show'), 'Nothing lands in the read-only library, no staging folder either.');
    }

    #[DataProvider('directoryLinkKinds')]
    public function testEveryPlacementThroughALinkOutOfEveryLibraryIsRefused(string $kind): void
    {
        $this->createDirectoryLink($kind, $this->base . '/outside/Away', $this->base . '/movies/Away');
        $files = $this->files();
        $away = $this->base . '/movies/Away';

        $refused = [
            'write'  => $files->writeFile($away . '/movie.nfo', '<movie/>', TransferOptions::labeled('nfo')),
            'folder' => $files->createDirectory($away . '/Extras/Deep'),
            'copy'   => $files->copy($this->base . '/movies/Film.mkv', $away . '/Film.mkv', TransferOptions::labeled('copy')),
            'move'   => $files->move($this->base . '/movies/Film.mkv', $away . '/Film.mkv', TransferOptions::labeled('move')),
            'rename' => $files->rename($away . '/kept.srt', $this->base . '/movies/kept.srt'),
            'remove' => $files->removeEmptyFile($away . '/kept.srt', TransferOptions::labeled('empty')),
        ];

        foreach ($refused as $name => $result) {
            self::assertTrue($result->isFailure(), $name);
            self::assertStringContainsString('outside every library', $result->getMessage(), $name);
        }
        self::assertSame(['kept.srt'], $this->entries($this->base . '/outside/Away'));
        self::assertFileExists($this->base . '/movies/Film.mkv');
    }

    #[DataProvider('directoryLinkKinds')]
    public function testALinkIntoAnotherWritableLibraryOrAWorkFolderIsWrittenAsBefore(string $kind): void
    {
        $this->createDirectoryLink($kind, $this->base . '/other/Show', $this->base . '/movies/Other');
        $this->createDirectoryLink($kind, $this->base . '/work', $this->base . '/movies/Work');
        $files = $this->files();

        self::assertTrue($files->writeFile($this->base . '/movies/Other/tvshow.nfo', '<tvshow/>', TransferOptions::labeled('nfo'))->isSuccess());
        self::assertTrue($files->writeFile($this->base . '/movies/Work/clip.nfo', '<movie/>', TransferOptions::labeled('nfo'))->isSuccess());
        self::assertFileExists($this->base . '/other/Show/tvshow.nfo');
        self::assertFileExists($this->base . '/work/clip.nfo');
    }

    /** A write is staged in the `.tmp` folder beside it, so a `.tmp` that is a link leads the staging copy elsewhere. */
    #[DataProvider('directoryLinkKinds')]
    public function testALinkedStagingFolderTakesNoStagingCopy(string $kind): void
    {
        $this->createDirectoryLink($kind, $this->base . '/outside/Away', TempDirectoryNames::outputTempDirectoryFor($this->base . '/movies/Plain'));
        $this->createDirectoryLink($kind, $this->base . '/series/Show', TempDirectoryNames::outputTempDirectoryFor($this->base . '/movies'));
        $files = $this->files();

        $written = $files->writeFile($this->base . '/movies/Plain/movie.nfo', '<movie/>', TransferOptions::labeled('nfo'));
        $copied = $files->copy($this->base . '/movies/Film.mkv', $this->base . '/movies/Copy.mkv', TransferOptions::labeled('copy'));

        self::assertStringContainsString('outside every library', $written->getMessage());
        self::assertStringContainsString('This library is read only', $copied->getMessage());
        self::assertFileDoesNotExist($this->base . '/movies/Plain/movie.nfo');
        self::assertFileDoesNotExist($this->base . '/movies/Copy.mkv');
        self::assertSame(['kept.srt'], $this->entries($this->base . '/outside/Away'));
        self::assertSame(['episode.srt'], $this->entries($this->base . '/series/Show'));
    }

    public function testAPlainFolderIsWrittenAsBefore(): void
    {
        $files = $this->files();

        self::assertTrue($files->writeFile($this->base . '/movies/Plain/movie.nfo', '<movie/>', TransferOptions::labeled('nfo'))->isSuccess());
        self::assertTrue($files->createDirectory($this->base . '/movies/Plain/Season 01/Extras')->isSuccess());
        self::assertTrue($files->writeFile($this->base . '/outside/Away/free.nfo', '<movie/>', TransferOptions::labeled('nfo'))->isSuccess(), 'Outside every library by name and by landing, as Library Access allows.');
    }

    /** A library whose folder is configured through a link holds what lands under it. */
    #[DataProvider('directoryLinkKinds')]
    public function testALibraryConfiguredThroughALinkIsWrittenAsBefore(string $kind): void
    {
        $this->createDirectoryLink($kind, $this->base . '/movies', $this->base . '/movies-link');
        $files = FileTransferFactory::withPolicy($this->access($this->base . '/movies-link'));

        self::assertTrue($files->writeFile($this->base . '/movies-link/Plain/movie.nfo', '<movie/>', TransferOptions::labeled('nfo'))->isSuccess());
    }

    private function files(): FileTransfer
    {
        return FileTransferFactory::withPolicy($this->access($this->base . '/movies'));
    }

    private function access(string $movies): LibraryWriteAccess
    {
        $versions = self::createStub(CacheVersionRepository::class);
        $versions->method('getAllVersions')->willReturn(Result::successWithArray([]));

        return new LibraryWriteAccess(
            new FixedDirectoriesConfig(PathNormalizer::toUnix($this->createTemporaryDirectory('linked-folders-data')), fileBooleans: ['library_read_only' => false]),
            FixedLibraryRegistry::of([
                new Library('movies', 'Movies', '', [new LibraryPath(PathNormalizer::normalize($movies), 'movie', 1, null, false)]),
                new Library('series', 'Series', '', [new LibraryPath(PathNormalizer::normalize($this->base . '/series'), 'series', 1, null, false, readOnly: true)]),
                new Library('other', 'Other', '', [new LibraryPath(PathNormalizer::normalize($this->base . '/other'), 'series', 1, null, false)]),
                new Library('work', 'Work', '', [new LibraryPath(PathNormalizer::normalize($this->base . '/work'), 'movie', 1, null, false)], LibraryKind::WorkFolder),
            ]),
            FixedDirectoryWriteAccess::allWritable(),
            new VersionedCache($versions, self::createStub(LoggerInterface::class), new DatabaseEpoch(sys_get_temp_dir() . '/linked-folders-epoch-never-written')),
        );
    }

    /** @return list<string> */
    private function entries(string $folder): array
    {
        return array_values(array_diff(scandir($folder) ?: [], ['.', '..']));
    }
}
