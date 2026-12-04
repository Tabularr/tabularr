<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Libraries\LibraryRepository;
use App\Web\Services\ServerFilesystemRoots;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The allowlist behind the settings folder picker's server scope, and the whole-disk roots
 * of the library path field beside it.
 *
 * Every root comes from configuration this test supplies, so nothing here depends on the
 * machine it runs on. The earlier version asserted over the host's own drive letters, which
 * passed on any box and would have passed just as well against `/`.
 *
 * The behavior worth holding is that the set is bounded. A directory nobody configured is
 * absent, and the parent the class infers from a library path is refused when it is a whole
 * disk.
 */
final class ServerFilesystemRootsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $base;
    private string $dataRoot;

    protected function setUp(): void
    {
        $sep = DIRECTORY_SEPARATOR;
        $this->base = str_replace('/', $sep, $this->createTemporaryDirectory('serverroots'));

        $this->dataRoot = $this->base . $sep . 'data';
        mkdir($this->dataRoot, 0777, true);
        mkdir($this->base . $sep . 'media' . $sep . 'Movies', 0777, true);
        mkdir($this->base . $sep . 'media' . $sep . 'Shows', 0777, true);
        mkdir($this->base . $sep . 'elsewhere', 0777, true);
        mkdir($this->base . $sep . 'spare-trash', 0777, true);
    }

    private function path(string ...$segments): string
    {
        return $this->base . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
    }

    /**
     * @param list<string> $libraryPaths
     * @param array<string, string> $directorySettings
     * @return list<string>
     */
    private function roots(array $libraryPaths = [], array $directorySettings = [], ?string $dataRoot = null): array
    {
        return $this->service($libraryPaths, $directorySettings, $dataRoot)->roots();
    }

    /**
     * @param list<string> $libraryPaths
     * @param array<string, string> $directorySettings
     */
    private function service(array $libraryPaths = [], array $directorySettings = [], ?string $dataRoot = null, ?HostPlatform $platform = null): ServerFilesystemRoots
    {
        $libraryRepository = self::createStub(LibraryRepository::class);
        $libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray($libraryPaths));

        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturnCallback(
            static fn(string $key): string => $directorySettings[$key] ?? '',
        );

        $guard = new LibraryPathGuard(
            $libraryRepository,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );

        return new ServerFilesystemRoots($guard, $config, $dataRoot ?? $this->dataRoot, $platform);
    }

    public function testTheDataRootIsAlwaysAvailable(): void
    {
        self::assertSame([realpath($this->dataRoot)], $this->roots());
    }

    /**
     * The point of the change. A directory that no library, no setting and no data root
     * names is not reachable, where the whole filesystem used to be.
     */
    public function testADirectoryNothingConfiguredIsNotARoot(): void
    {
        $roots = $this->roots([$this->path('media', 'Movies')]);

        self::assertNotContains(realpath($this->path('elsewhere')), $roots);
        self::assertNotContains($this->filesystemRoot(), $roots);
    }

    /**
     * A trash or working directory belongs beside the media rather than inside it, so the
     * parent of a library path is navigable. The library path itself is then redundant and
     * collapses into it.
     */
    public function testALibraryPathContributesItsParentAndCollapsesIntoIt(): void
    {
        $roots = $this->roots([$this->path('media', 'Movies'), $this->path('media', 'Shows')]);

        self::assertSame([realpath($this->dataRoot), realpath($this->path('media'))], self::sorted($roots));
    }

    /**
     * The parent of a library path directly under a filesystem root is that root, and
     * inferring the whole disk from a setting that named one directory is the thing this
     * class exists to stop. The library path is still reachable on its own.
     *
     * The library path here is the test's own temporary directory walked up to its topmost
     * segment, so the case is exercised against a directory that certainly exists without
     * the test knowing anything about this machine.
     */
    public function testAParentThatIsAFilesystemRootIsRefused(): void
    {
        $topLevel = $this->topLevelAncestor();

        $roots = $this->roots([$topLevel]);

        // The top-level directory holds the data root here, so it is the only root left.
        self::assertSame([$topLevel], $roots);
        self::assertNotContains($this->filesystemRoot(), $roots);
    }

    /** A library path that is itself a whole drive was named by the operator, so it stands. */
    public function testALibraryPathThatIsAFilesystemRootStands(): void
    {
        $roots = $this->roots([$this->filesystemRoot()]);

        // It swallows the data root, which is on the same filesystem in this test.
        self::assertSame([$this->filesystemRoot()], $roots);
    }

    /** Opening the picker on a configured value has to start where the user left it. */
    public function testAConfiguredDirectorySettingIsNavigable(): void
    {
        $roots = $this->roots([], ['trash_dir' => $this->path('spare-trash')]);

        self::assertContains(realpath($this->path('spare-trash')), $roots);
    }

    public function testEveryDirectorySettingKeyIsConsulted(): void
    {
        foreach (['db_backup_dir', 'temp_dir', 'transcode_dir', 'trash_dir'] as $key) {
            $roots = $this->roots([], [$key => $this->path('spare-trash')]);

            self::assertContains(realpath($this->path('spare-trash')), $roots, $key);
        }
    }

    public function testABlankOrMissingCandidateIsDropped(): void
    {
        $roots = $this->roots(
            [$this->path('media', 'gone')],
            ['trash_dir' => '', 'temp_dir' => $this->path('also-gone')],
        );

        self::assertSame([realpath($this->dataRoot)], $roots);
    }

    /**
     * The library path field browses the whole disk, because a new library is a folder no
     * configuration names yet. The disk here is the one the fixture sits on.
     */
    public function testLibraryPathRootsStartAtTheTopOfTheFilesystem(): void
    {
        $roots = $this->service([$this->path('media', 'Movies')])->libraryPathRoots();

        self::assertContains($this->filesystemRoot(), $roots);
        self::assertNotContains(realpath($this->path('media')), $roots, 'A server root under a disk top collapses into it.');
    }

    public function testTheFilesystemTopsAreTheRootOnPosixAndEveryDriveLetterOnWindows(): void
    {
        self::assertSame(['/'], ServerFilesystemRoots::filesystemTops(HostPlatform::Linux));
        self::assertSame(['/'], ServerFilesystemRoots::filesystemTops(HostPlatform::MacOs));

        $drives = ServerFilesystemRoots::filesystemTops(HostPlatform::Windows);
        self::assertCount(26, $drives);
        self::assertSame('A:\\', $drives[0]);
        self::assertSame('Z:\\', $drives[25]);
    }

    /** On a POSIX host `/` holds every absolute path, and no other root holds more than its own folders. */
    public function testALibraryPathFolderIsSpelledUnderTheRootOfAPosixDisk(): void
    {
        foreach ([HostPlatform::Linux, HostPlatform::MacOs] as $platform) {
            $service = $this->service(platform: $platform);
            foreach (['/', '/home', '/home/pat/Videos', '/etc'] as $path) {
                self::assertTrue($service->spellsLibraryPathFolder($path, ['/']), $path);
                self::assertFalse($service->spellsLibraryPathFolder($path, ['/srv/media']), $path);
                self::assertFalse($service->spellsLibraryPathFolder($path, ['/srv/..']), $path);
                self::assertFalse($service->spellsLibraryPathFolder($path, []), $path);
                self::assertFalse($service->spellsLibraryPathFolder($path, ['']), $path);
            }
            foreach (['', 'home', './home', '../etc'] as $path) {
                self::assertFalse($service->spellsLibraryPathFolder($path, ['/']), $path);
            }
            self::assertTrue($service->spellsLibraryPathFolder('/srv/media/Movies', ['/srv/media']));
            self::assertFalse($service->spellsLibraryPathFolder('/srv/media/../etc', ['/srv/media']));
        }
    }

    /** Windows lists its drives, so a root of `/` names nothing there and a share outside the roots stays out. */
    public function testALibraryPathFolderOnWindowsIsSpelledUnderADriveOrAListedShare(): void
    {
        $service = $this->service(platform: HostPlatform::Windows);

        self::assertTrue($service->spellsLibraryPathFolder('C:/Media', ['C:/']));
        self::assertTrue($service->spellsLibraryPathFolder('//nas/media/Movies', ['C:/', '//nas/media']));
        foreach (['/home', '//attacker/share', 'D:/Media'] as $path) {
            self::assertFalse($service->spellsLibraryPathFolder($path, ['C:/', '//nas/media', '/']), $path);
        }
    }

    /**
     * @param list<string> $roots
     * @return list<string>
     */
    private static function sorted(array $roots): array
    {
        sort($roots);

        return $roots;
    }

    /** The filesystem root the test's own temporary directory sits on, as realpath spells it. */
    private function filesystemRoot(): string
    {
        $path = realpath($this->base);
        self::assertIsString($path);

        while (dirname($path) !== $path) {
            $path = dirname($path);
        }

        return $path;
    }

    /** The outermost directory under that root which contains the test's temporary tree. */
    private function topLevelAncestor(): string
    {
        $path = realpath($this->base);
        self::assertIsString($path);

        while (dirname(dirname($path)) !== dirname($path)) {
            $path = dirname($path);
        }

        return $path;
    }
}
