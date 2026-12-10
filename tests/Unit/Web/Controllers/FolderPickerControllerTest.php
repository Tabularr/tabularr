<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Libraries\LibraryRepository;
use App\Web\Controllers\FolderPickerController;
use App\Web\Http\Request;
use App\Web\Services\ServerFilesystemRoots;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\PosixDiskGuard;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The reusable folder picker's HTTP boundary. Navigation is sandboxed to a named,
 * server-owned root policy: configured libraries by default, or the settings allowlist that
 * {@see ServerFilesystemRoots} builds. The security-relevant behavior is that
 * childrenPartial() refuses any path resolving outside the selected policy and that the old
 * `constrain=0&base=` escape hatch is gone rather than merely unused.
 *
 * Both policies are bounded here. The server scope's roots come from a stubbed data root and
 * stubbed settings, so a test that walks a directory says which configuration put it in
 * reach. It reached everything when the scope was the whole filesystem, which is a test that
 * passes whatever the sandbox does.
 *
 * LibraryPathGuard and ServerFilesystemRoots are `final`, so these build real ones (over a
 * mocked LibraryRepository and Config) against real temp directories, and capture the view
 * data the controller hands the renderer rather than rendering the actual template.
 */
final class FolderPickerControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The folders of a Linux machine whose one library is `/srv/media`. */
    private const array POSIX_FOLDERS = ['/home', '/home/pat', '/home/pat/Videos', '/mnt', '/srv', '/srv/media', '/srv/media/Movies', '/var', '/var/lib', '/var/lib/tabularr'];

    private LibraryRepository&Stub $libraryRepository;
    private ViewRenderer&Stub $viewRenderer;

    /** @var array{template: string, data: array<array-key, mixed>}|null */
    private ?array $rendered = null;

    private string $base;
    private string $lib1;
    private string $lib2;
    private string $outside;

    protected function setUp(): void
    {
        $this->libraryRepository = self::createStub(LibraryRepository::class);
        $this->viewRenderer = self::createStub(ViewRenderer::class);

        $sep = DIRECTORY_SEPARATOR;
        $this->base = str_replace('/', $sep, $this->createTemporaryDirectory('folderpicker'));
        $this->lib1 = $this->base . $sep . 'lib1';
        $this->lib2 = $this->base . $sep . 'lib2';
        $this->outside = $this->base . $sep . 'outside';
        // lib1 holds two visible subdirs, one hidden dir, and a plain file.
        // only the two visible directories should surface as pickable rows.
        mkdir($this->lib1 . $sep . 'Movies', 0777, true);
        mkdir($this->lib1 . $sep . 'Shows', 0777, true);
        mkdir($this->lib1 . $sep . '.hidden', 0777, true);
        file_put_contents($this->lib1 . $sep . 'note.txt', 'x');
        mkdir($this->lib2, 0777, true);
        mkdir($this->outside, 0777, true);

        // Capture what the controller would render instead of running the template.
        $this->viewRenderer->method('render')->willReturnCallback(
            function (string $template, array $data): string {
                $this->rendered = ['template' => $template, 'data' => $data];
                return 'RENDERED:' . $template;
            },
        );
    }

    protected function tearDown(): void
    {
        foreach (['Movies', 'Shows', '.hidden'] as $sub) {
            @rmdir($this->lib1 . DIRECTORY_SEPARATOR . $sub);
        }
        @unlink($this->lib1 . DIRECTORY_SEPARATOR . 'note.txt');
    }

    /**
     * Each path as a library of its own.
     *
     * @param list<string> $paths
     */
    private function roots(array $paths): void
    {
        $libraries = [];
        foreach ($paths as $index => $path) {
            $libraries[] = ['id' => $index + 1, 'name' => 'Library ' . ($index + 1), 'paths' => [$path]];
        }
        $this->libraries($libraries);
    }

    /**
     * The libraries in the order Settings lists them, each with its configured paths.
     *
     * @param list<array{id: int, name: string, paths: list<string>}> $libraries
     */
    private function libraries(array $libraries): void
    {
        $paths = [];
        $rows = [];
        foreach ($libraries as $library) {
            array_push($paths, ...$library['paths']);
            $rows[] = [
                'id' => $library['id'],
                'name' => $library['name'],
                'paths' => array_map(static fn(string $path): array => ['path' => $path], $library['paths']),
            ];
        }
        $this->libraryRepository->method('listPathStrings')->willReturn(Result::successWithArray($paths));
        $this->libraryRepository->method('listLibrariesWithPaths')->willReturn(Result::successWithArray($rows));
    }

    /**
     * The crumbs of the rendered level, each as its label, path, level, and library.
     *
     * @return list<array{label: string, path: string, isCurrent: bool, level: string, library: int}>
     */
    private function crumbs(): array
    {
        $crumbs = $this->renderedData()['crumbs'];
        self::assertIsArray($crumbs);
        $read = [];
        foreach ($crumbs as $crumb) {
            self::assertIsArray($crumb);
            $read[] = [
                'label' => Cast::toString($crumb['label'] ?? null),
                'path' => Cast::toString($crumb['path'] ?? null),
                'isCurrent' => (bool) ($crumb['isCurrent'] ?? false),
                'level' => Cast::toString($crumb['level'] ?? ''),
                'library' => Cast::toInt($crumb['library'] ?? 0),
            ];
        }
        return $read;
    }

    /** @param array<string, string> $query */
    private function children(array $query): void
    {
        $this->controller()->childrenPartial(new Request('GET', '/partials/folder-picker/children', $query));
    }

    /**
     * @param string|null $serverDataRoot the data root the settings scope starts from, or
     *        null for a data root outside this fixture, which leaves the settings scope with
     *        no reach into it at all.
     */
    private function controller(?string $serverDataRoot = null, ?\App\Core\Files\UnreachableRootGuard $rootGuard = null): FolderPickerController
    {
        $guard = new LibraryPathGuard(
            $this->libraryRepository,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );

        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturn('');

        return new FolderPickerController(
            $guard,
            new ServerFilesystemRoots($guard, $config, $serverDataRoot ?? $this->base),
            $this->viewRenderer,
            self::createStub(LoggerInterface::class),
            $rootGuard ?? \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }

    /** @return array<array-key, mixed> */
    private function renderedData(): array
    {
        self::assertNotNull($this->rendered, 'expected the controller to render a template');
        return $this->rendered['data'];
    }

    private function renderedTemplate(): string
    {
        self::assertNotNull($this->rendered, 'expected the controller to render a template');
        return $this->rendered['template'];
    }

    /**
     * The crumb labels of the captured view data, with the current one marked by a star.
     *
     * @return list<string>
     */
    private function crumbLabels(): array
    {
        $crumbs = $this->renderedData()['crumbs'];
        self::assertIsArray($crumbs);
        $labels = [];
        foreach ($crumbs as $crumb) {
            self::assertIsArray($crumb);
            $labels[] = Cast::toString($crumb['label'] ?? null) . (($crumb['isCurrent'] ?? false) === true ? '*' : '');
        }
        return $labels;
    }

    /**
     * Pull the child-row names out of the captured view data.
     *
     * @return list<string>
     */
    private function childNames(): array
    {
        $children = $this->renderedData()['children'];
        self::assertIsArray($children);
        $names = [];
        foreach ($children as $child) {
            self::assertIsArray($child);
            $names[] = Cast::toString($child['name'] ?? null);
        }
        return $names;
    }

    // shellPartial

    /**
     * A share on another computer outside every root is refused before the disk resolves it,
     * so a page that names one cannot make the server open a connection to that computer.
     */
    public function testAShareOutsideEveryRootIsNeverResolved(): void
    {
        $this->roots([$this->lib1]);
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $guard = new LibraryPathGuard(
            $this->libraryRepository,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturn('');
        $controller = new FolderPickerController(
            $guard,
            new ServerFilesystemRoots($guard, $config, $this->base),
            $this->viewRenderer,
            self::createStub(LoggerInterface::class),
            \Tests\Support\Files\ProbeGuardFactory::silentShare('//attacker/share', $disk),
        );

        $response = $controller->childrenPartial(new Request('GET', '/partials/folder-picker/children', ['path' => '//attacker/share/x']));

        self::assertSame('That folder is outside the allowed paths.', $this->renderedData()['errorMessage']);
        self::assertSame([], $disk->asked);
    }

    /**
     * The picker opened at an initial share outside every root opens at the roots, and the
     * share is never resolved, so a page that names one cannot make the server reach it.
     */
    public function testAnInitialShareOutsideEveryRootIsNeverResolved(): void
    {
        $this->roots([$this->lib1, $this->lib2]);
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $guard = new LibraryPathGuard(
            $this->libraryRepository,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturn('');
        $controller = new FolderPickerController(
            $guard,
            new ServerFilesystemRoots($guard, $config, $this->base),
            $this->viewRenderer,
            self::createStub(LoggerInterface::class),
            \Tests\Support\Files\ProbeGuardFactory::silentShare('//attacker/share', $disk),
        );

        $controller->shellPartial(new Request('GET', '/partials/folder-picker', ['initial' => '//attacker/share/x']));

        self::assertSame([], $disk->asked);
        self::assertSame('', $this->renderedData()['parentPath']);
    }

    /** An initial folder inside a library opens there, in the spelling the library is configured with. */
    public function testAnInitialFolderInsideALibraryStillOpensThere(): void
    {
        $this->roots([$this->lib1, $this->lib2]);
        $inside = $this->lib1 . DIRECTORY_SEPARATOR . 'Movies';

        $this->controller()->shellPartial(new Request('GET', '/partials/folder-picker', ['initial' => $inside]));

        self::assertSame(realpath($inside), $this->renderedData()['parentPath']);
    }

    public function testOutsideLibrariesScopeExcludesLibrariesAndRefusesDirectNavigation(): void
    {
        $this->roots([$this->lib1, $this->lib2]);
        $controller = $this->controller();
        $controller->shellPartial(new Request('GET', '/partials/folder-picker', ['scope' => 'outside-libraries']));
        self::assertSame(['outside'], $this->childNames());
        $response = $controller->childrenPartial(new Request('GET', '/partials/folder-picker/children', ['scope' => 'outside-libraries', 'path' => $this->lib1]));
        self::assertSame('That folder is outside the allowed paths.', $this->renderedData()['errorMessage']);
        $controller->childrenPartial(new Request('GET', '/partials/folder-picker/children', ['scope' => 'outside-libraries', 'path' => $this->outside]));
        self::assertSame($this->outside, $this->renderedData()['parentPath']);
    }

    public function testShellDrillsIntoTheSingleRootListingOnlyVisibleSubdirectories(): void
    {
        $this->roots([$this->lib1]);

        $response = $this->controller()->shellPartial(new Request('GET', '/partials/folder-picker'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('partials/folder-picker.php', $this->renderedTemplate());
        // Hidden dir and the plain file are excluded; only Movies + Shows survive.
        self::assertSame(['Movies', 'Shows'], $this->childNames());
    }

    public function testMultiSelectShellShowsTheSingleRootAsASelectableRow(): void
    {
        $this->roots([$this->lib1]);

        $this->controller()->shellPartial(new Request('GET', '/partials/folder-picker', [
            'multi' => '1',
        ]));

        self::assertSame('', $this->renderedData()['parentPath']);
        self::assertSame([basename($this->lib1)], $this->childNames());
        $children = $this->renderedData()['children'];
        self::assertIsArray($children);
        self::assertIsArray($children[0]);
        self::assertSame($this->lib1, $children[0]['path']);
    }

    public function testMultiSelectCanNavigateBackToTheSingleRootCheckbox(): void
    {
        $this->roots([$this->lib1]);

        $this->controller()->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path' => $this->lib1,
            'multi' => '1',
        ]));

        $crumbs = $this->renderedData()['crumbs'];
        self::assertIsArray($crumbs);
        self::assertIsArray($crumbs[0]);
        self::assertSame('', $crumbs[0]['path']);
        self::assertSame($this->lib1, $this->renderedData()['parentPath']);

        $this->controller()->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path' => '',
            'multi' => '1',
        ]));

        self::assertSame('', $this->renderedData()['parentPath']);
        $children = $this->renderedData()['children'];
        self::assertIsArray($children);
        self::assertIsArray($children[0]);
        self::assertSame($this->lib1, $children[0]['path']);
    }

    public function testShellReportsMissingLibraryPathsWhenConstrainedWithNoRoots(): void
    {
        $this->roots([]);

        $this->controller()->shellPartial(new Request('GET', '/partials/folder-picker'));

        self::assertSame('No library paths are configured.', $this->renderedData()['errorMessage']);
    }

    /**
     * A picker whose every library path is on a share that does not answer says that the share
     * at that path did not answer, as a folder inside it does, rather than that no library path
     * is configured, which sent a person to Settings for a path that is already there. The top
     * level of a picker over the roots says it too.
     */
    public function testAPickerWhoseEveryLibraryPathIsOnASilentShareSaysTheShareDidNotAnswer(): void
    {
        $this->roots([$this->lib1]);
        $silent = 'The drive or share that holds ' . $this->lib1 . ' did not answer, so its folders cannot be listed. Check that it is connected, then try again.';

        $this->controller(null, \Tests\Support\Files\ProbeGuardFactory::skipping($this->lib1))->shellPartial(new Request('GET', '/partials/folder-picker'));
        $shell = $this->renderedData()['errorMessage'];
        $this->controller(null, \Tests\Support\Files\ProbeGuardFactory::skipping($this->lib1))->childrenPartial(new Request('GET', '/partials/folder-picker/children', ['path' => '', 'multi' => '1']));

        self::assertSame([$silent, $silent, []], [$shell, $this->renderedData()['errorMessage'], $this->renderedData()['children']]);
    }

    /** Several library paths on shares that do not answer are each named. */
    public function testAPickerWhoseLibraryPathsAreOnSilentSharesNamesEachPath(): void
    {
        $this->roots([$this->lib1, $this->lib2]);

        $this->controller(null, \Tests\Support\Files\ProbeGuardFactory::skipping($this->lib1, $this->lib2))->shellPartial(new Request('GET', '/partials/folder-picker', ['multi' => '1']));

        self::assertSame(
            'The drives or shares that hold ' . $this->lib1 . ' and ' . $this->lib2 . ' did not answer, so their folders cannot be listed. Check that they are connected, then try again.',
            $this->renderedData()['errorMessage'],
        );
    }

    public function testShellPassesTheRequestedSizesToThePartial(): void
    {
        $this->roots([$this->lib1]);

        $this->controller()->shellPartial(new Request('GET', '/partials/folder-picker', [
            'fill' => '1',
        ]));

        self::assertTrue($this->renderedData()['fill']);
        self::assertFalse($this->renderedData()['flush']);
    }

    /**
     * THE REGRESSION THIS FILE EXISTS FOR NOW.
     *
     * `?constrain=0&base=<dir>` used to replace the library roots with whatever
     * directory the request named, which made the picker an arbitrary-directory
     * enumerator wearing the word "sandbox". Both parameters are gone; the shell is
     * rooted in the library paths whatever the query string says.
     *
     * Asserted with NO library roots configured and a base pointing at a directory
     * that really exists: the old code answered with that directory's contents, so a
     * pass here can only mean the parameter is genuinely dead rather than merely
     * pointed somewhere harmless.
     */
    public function testShellIgnoresAConstrainZeroBaseAndStaysInTheLibraryRoots(): void
    {
        $this->roots([]);

        $this->controller()->shellPartial(new Request('GET', '/partials/folder-picker', [
            'constrain' => '0',
            'base'      => $this->lib1,
        ]));

        self::assertSame('No library paths are configured.', $this->renderedData()['errorMessage']);
        self::assertSame([], $this->childNames());
    }

    public function testServerShellStartsAtAValidInitialFolderAndOffersCurrentFolderSelection(): void
    {
        $this->roots([]);

        $this->controller()->shellPartial(new Request('GET', '/partials/folder-picker', [
            'scope'          => 'server',
            'initial'        => $this->outside,
            'select_current' => '1',
        ]));

        self::assertSame($this->outside, $this->renderedData()['parentPath']);
        self::assertSame('server', $this->renderedData()['scope']);
        self::assertTrue($this->renderedData()['selectCurrent']);
    }

    /**
     * The same for the level endpoint, which is the one that actually walks a
     * directory. A `base` outside every library must not make its own subtree
     * reachable. Containment is re-decided per request against the library roots.
     */
    public function testChildrenIgnoresAConstrainZeroBaseAndStillRefusesAnOutsidePath(): void
    {
        $this->roots([$this->lib1]);

        $response = $this->controller()->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path'      => $this->outside,
            'constrain' => '0',
            'base'      => $this->outside,
        ]));

        self::assertSame('That folder is outside the allowed paths.', $this->renderedData()['errorMessage']);
    }

    // childrenPartial

    public function testChildrenRejectsAPathOutsideTheRoots(): void
    {
        $this->roots([$this->lib1]);

        $response = $this->controller()->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path' => $this->outside,
        ]));

        self::assertSame('That folder is outside the allowed paths.', $this->renderedData()['errorMessage']);
        // A rejected path lists nothing and offers nothing to choose.
        self::assertSame([], $this->renderedData()['children']);
        self::assertSame('', $this->renderedData()['parentPath']);
    }

    /**
     * A folder the picker showed can be moved by a run, as Shorten the Title Folder moves a title
     * folder, so a request for a folder that is gone lists the nearest folder above it that is
     * still there, inside the roots, rather than an error.
     */
    public function testChildrenOfAFolderThatIsGoneListTheNearestFolderStillThere(): void
    {
        $this->roots([$this->lib1]);

        $this->controller()->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path' => $this->lib1 . DIRECTORY_SEPARATOR . 'Movies' . DIRECTORY_SEPARATOR . 'Gone (2004)' . DIRECTORY_SEPARATOR . 'Season 01',
        ]));

        self::assertSame('partials/folder-picker-rows.php', $this->renderedTemplate());
        self::assertSame($this->lib1 . DIRECTORY_SEPARATOR . 'Movies', $this->renderedData()['parentPath']);
    }

    /**
     * A folder whose storage gave no answer says so, rather than calling a library folder one
     * outside the allowed paths, as the picker did on guest 1088 on 2026-12-08 with the NFS
     * share under a library stalled.
     */
    public function testChildrenOfAFolderWhoseStorageDidNotAnswerSayItDidNotAnswer(): void
    {
        $this->roots([$this->lib1]);

        $response = $this->controller(null, \Tests\Support\Files\ProbeGuardFactory::skipping($this->lib1))->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path' => $this->lib1 . DIRECTORY_SEPARATOR . 'Movies',
        ]));

        self::assertSame('RENDERED:partials/folder-picker-rows.php', $response->getBody());
        self::assertSame(FolderPickerController::STORAGE_SILENT, $this->renderedData()['errorMessage']);
        self::assertSame([], $this->renderedData()['children']);
    }

    /**
     * A share that answers a folder's stat from its cache and gives no answer to its listing, as
     * the NFS share on guest 1094 did on 2026-12-08, is marked by that listing. The picker says
     * the storage did not answer, where it said the folder had no subfolders.
     */
    public function testAFolderWhoseShareStopsAnsweringWhileItIsListedSaysItDidNotAnswer(): void
    {
        $share = '//nas-listing/media';
        $this->roots([$share]);
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $disk->holdReads($share, [\App\Core\Files\DiskOps::IS_DIR => true, \App\Core\Files\DiskOps::REALPATH => true, \App\Core\Files\DiskOps::FINAL_PATH => true], [\App\Core\Files\DiskOps::LIST]);
        $rootGuard = new \App\Core\Files\UnreachableRootGuard(
            new \Tests\Support\Logging\SpyLogger(),
            new \Tests\Support\Clock\SettableMonotonicClock(),
            $disk,
            new \App\Core\Files\MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'),
        );

        $this->controller(null, $rootGuard)->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path' => $share . '/Movies',
        ]));

        self::assertSame(FolderPickerController::STORAGE_SILENT, $this->renderedData()['errorMessage'] ?? null);
        self::assertSame([], $this->renderedData()['children']);
        self::assertNotSame([], $this->renderedData()['crumbs']);
    }

    /**
     * A folder the picker cannot list keeps the crumbs of the way there above the error, built
     * from the configured library path without asking the share, so the person goes back up
     * without closing the picker.
     */
    public function testAFolderWhoseStorageDidNotAnswerKeepsItsCrumbsAboveTheError(): void
    {
        $this->roots([$this->lib1]);

        $this->controller(null, \Tests\Support\Files\ProbeGuardFactory::skipping($this->lib1))->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path' => $this->lib1 . DIRECTORY_SEPARATOR . 'Movies',
        ]));

        self::assertSame(['Library Paths', 'lib1', 'Movies*'], $this->crumbLabels());
        self::assertSame('', $this->renderedData()['parentPath'], 'nothing can be chosen as the current folder');
    }

    /** A path outside the roots keeps a crumb back to the roots above the error. */
    public function testAPathOutsideTheRootsKeepsACrumbBackToTheRoots(): void
    {
        $this->roots([$this->lib1]);

        $this->controller()->childrenPartial(new Request('GET', '/partials/folder-picker/children', ['path' => $this->outside]));

        self::assertSame('That folder is outside the allowed paths.', $this->renderedData()['errorMessage']);
        self::assertSame(['Library Paths', 'outside*'], $this->crumbLabels());
    }

    /** With no root to reach, the error still stands under the crumb of the roots, whose bar keeps Run Task's switch to Libraries. */
    public function testNoAccessibleRootsKeepTheCrumbsAboveTheError(): void
    {
        $this->roots([]);

        $this->controller()->childrenPartial(new Request('GET', '/partials/folder-picker/children', ['path' => '', 'multi' => '1', 'library_level' => '1']));

        self::assertSame('No accessible root paths.', $this->renderedData()['errorMessage']);
        self::assertSame(['Library Paths*'], $this->crumbLabels());
        self::assertTrue($this->renderedData()['libraryLevel']);

        $this->controller()->childrenPartial(new Request('GET', '/partials/folder-picker/children', ['path' => '', 'multi' => '1', 'library_level' => '1', 'level' => 'libraries']));

        self::assertSame(['Libraries*'], $this->crumbLabels(), 'the error stands under the level the person opened');
    }

    public function testChildrenReportsNoAccessibleRoots(): void
    {
        $this->roots([]);

        $response = $this->controller()->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path' => $this->lib1,
        ]));

        self::assertSame('RENDERED:partials/folder-picker-rows.php', $response->getBody());
        self::assertSame('No accessible root paths.', $this->renderedData()['errorMessage']);
    }

    public function testChildrenListsAValidPathWithinTheRoots(): void
    {
        $this->roots([$this->lib1]);

        $this->controller()->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path' => $this->lib1 . DIRECTORY_SEPARATOR . 'Movies',
        ]));

        self::assertSame('partials/folder-picker-rows.php', $this->renderedTemplate());
        $data = $this->renderedData();
        self::assertSame($this->lib1 . DIRECTORY_SEPARATOR . 'Movies', $data['parentPath']);
        // Breadcrumb ends on the current folder.
        $crumbs = $data['crumbs'];
        self::assertIsArray($crumbs);
        self::assertNotEmpty($crumbs);
        $lastKey = array_key_last($crumbs);
        self::assertNotNull($lastKey);
        $last = $crumbs[$lastKey];
        self::assertIsArray($last);
        self::assertSame('Movies', $last['label']);
        self::assertTrue($last['isCurrent']);
    }

    public function testChildrenAtTheRootLevelListsEveryConfiguredRoot(): void
    {
        $this->roots([$this->lib1, $this->lib2]);

        $this->controller()->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path' => '',
        ]));

        // Empty path + multiple roots to the Library Paths level: one row per root.
        self::assertSame(['lib1', 'lib2'], $this->childNames());
    }

    // The Library Paths and Libraries levels

    /**
     * The list of the library roots holds paths, not libraries, so its crumb says Library
     * Paths, in Run Task and in the single-folder picker of a destination field alike.
     */
    public function testTheRootsOfTheLibrariesScopeAreCalledLibraryPaths(): void
    {
        $this->roots([$this->lib1, $this->lib2]);

        $this->children(['path' => '', 'multi' => '1']);
        self::assertSame([['label' => 'Library Paths', 'path' => '', 'isCurrent' => true, 'level' => '', 'library' => 0]], $this->crumbs());

        $this->controller()->shellPartial(new Request('GET', '/partials/folder-picker', ['select_current' => '1']));
        self::assertSame('Library Paths', $this->crumbs()[0]['label']);

        $this->children(['path' => $this->lib1 . DIRECTORY_SEPARATOR . 'Movies']);
        self::assertSame(['Library Paths', 'lib1', 'Movies'], array_column($this->crumbs(), 'label'));
    }

    public function testTheServerScopeKeepsCallingItsRootsComputer(): void
    {
        $this->roots([]);

        $this->controller(null)->childrenPartial(new Request('GET', '/partials/folder-picker/children', ['path' => '', 'scope' => 'server', 'multi' => '1']));

        self::assertSame('Computer', $this->crumbs()[0]['label']);
    }

    /**
     * Run Task still opens on Library Paths. Its crumbs start there, because the switch beside
     * them, not a crumb, leads to Libraries, and the level says it has that switch.
     */
    public function testRunTasksLibraryPathsStartsItsCrumbsAtLibraryPaths(): void
    {
        $this->roots([$this->lib1]);

        $this->controller()->shellPartial(new Request('GET', '/partials/folder-picker', ['multi' => '1', 'library_level' => '1']));

        self::assertSame([$this->lib1], array_column(self::listOf($this->renderedData()['children']), 'path'));
        self::assertSame([
            ['label' => 'Library Paths', 'path' => '', 'isCurrent' => true, 'level' => '', 'library' => 0],
        ], $this->crumbs());
        self::assertTrue($this->renderedData()['libraryLevel']);
        self::assertTrue($this->renderedData()['multi']);
        self::assertSame([['id' => 1, 'name' => 'Library 1', 'paths' => [$this->lib1]]], $this->renderedData()['libraries']);

        $this->children(['path' => $this->lib1 . DIRECTORY_SEPARATOR . 'Movies', 'multi' => '1', 'library_level' => '1']);
        self::assertSame(['Library Paths', 'lib1', 'Movies'], array_column($this->crumbs(), 'label'));
        self::assertTrue($this->renderedData()['libraryLevel']);
    }

    /**
     * The Libraries level lists every library in the order of Settings, each with the paths its
     * check box checks, including one that has no path to reach.
     */
    public function testTheLibrariesLevelListsEachLibraryWithItsPaths(): void
    {
        $this->libraries([
            ['id' => 7, 'name' => 'Films', 'paths' => [$this->lib1, $this->lib2]],
            ['id' => 3, 'name' => 'Lost', 'paths' => [$this->base . DIRECTORY_SEPARATOR . 'gone']],
        ]);

        $this->children(['path' => '', 'multi' => '1', 'library_level' => '1', 'level' => 'libraries']);

        self::assertSame([
            ['name' => 'Films', 'path' => '', 'libraryId' => 7, 'paths' => [$this->lib1, $this->lib2]],
            ['name' => 'Lost', 'path' => '', 'libraryId' => 3, 'paths' => []],
        ], $this->renderedData()['children']);
        self::assertSame([['label' => 'Libraries', 'path' => '', 'isCurrent' => true, 'level' => 'libraries', 'library' => 0]], $this->crumbs());
        self::assertSame('libraries', $this->renderedData()['level']);
    }

    public function testALibrarysArrowListsJustItsPathsWithACrumbBackToLibraries(): void
    {
        $this->libraries([
            ['id' => 7, 'name' => 'Films', 'paths' => [$this->lib1]],
            ['id' => 8, 'name' => 'Series', 'paths' => [$this->lib2]],
        ]);

        $this->children(['path' => '', 'multi' => '1', 'library_level' => '1', 'level' => 'library', 'library' => '8']);

        self::assertSame([$this->lib2], array_column(self::listOf($this->renderedData()['children']), 'path'));
        self::assertSame([
            ['label' => 'Libraries', 'path' => '', 'isCurrent' => false, 'level' => 'libraries', 'library' => 0],
            ['label' => 'Series', 'path' => '', 'isCurrent' => true, 'level' => 'library', 'library' => 8],
        ], $this->crumbs());
        self::assertSame(8, $this->renderedData()['libraryId']);
    }

    /** A folder opened from a library's paths keeps that library in its crumbs. */
    public function testAFolderOpenedFromALibraryKeepsItsLibraryInTheCrumbs(): void
    {
        $this->libraries([['id' => 7, 'name' => 'Films', 'paths' => [$this->lib1]], ['id' => 8, 'name' => 'Series', 'paths' => [$this->lib2]]]);

        $this->children(['path' => $this->lib1 . DIRECTORY_SEPARATOR . 'Movies', 'multi' => '1', 'library_level' => '1', 'library' => '7']);

        self::assertSame(['Libraries', 'Films', 'lib1', 'Movies'], array_column($this->crumbs(), 'label'));
        self::assertSame(['libraries', 'library', '', ''], array_column($this->crumbs(), 'level'));

        // A library the folder is not in is not named, and the trail goes through Library Paths.
        $this->children(['path' => $this->lib1 . DIRECTORY_SEPARATOR . 'Movies', 'multi' => '1', 'library_level' => '1', 'library' => '8']);
        self::assertSame(['Library Paths', 'lib1', 'Movies'], array_column($this->crumbs(), 'label'));
    }

    /**
     * The Libraries level belongs to Run Task alone, which asks for it. A picker that takes one
     * folder, or does not ask, answers a request for it with Library Paths.
     */
    public function testTheLibrariesLevelIsOnlyForAPickerThatAsksForIt(): void
    {
        $this->roots([$this->lib1, $this->lib2]);

        $this->children(['path' => '', 'multi' => '1', 'level' => 'libraries']);
        self::assertSame(['Library Paths'], array_column($this->crumbs(), 'label'));
        self::assertSame(['lib1', 'lib2'], $this->childNames());

        $this->children(['path' => '', 'library_level' => '1', 'level' => 'libraries']);
        self::assertSame(['Library Paths'], array_column($this->crumbs(), 'label'));

        $this->children(['path' => '', 'multi' => '1', 'library_level' => '1', 'level' => 'libraries', 'scope' => 'server']);
        self::assertSame(['Computer'], array_column($this->crumbs(), 'label'));
    }

    /**
     * Every path on Library Paths names the libraries it belongs to, whether or not another
     * path shares its folder name, so the name reads as the path's library and not as a way to
     * tell two folders apart. A path in two libraries names both.
     */
    public function testEveryLibraryPathNamesTheLibrariesItBelongsTo(): void
    {
        $sep = DIRECTORY_SEPARATOR;
        mkdir($this->base . $sep . 'a' . $sep . 'Movies', 0777, true);
        mkdir($this->base . $sep . 'b' . $sep . 'movies', 0777, true);
        $this->libraries([
            ['id' => 1, 'name' => 'Films', 'paths' => [$this->base . $sep . 'a' . $sep . 'Movies', $this->lib1]],
            ['id' => 2, 'name' => 'Kids', 'paths' => [$this->base . $sep . 'b' . $sep . 'movies', $this->lib2]],
            ['id' => 3, 'name' => 'Family', 'paths' => [$this->lib2]],
        ]);

        $this->children(['path' => '', 'multi' => '1']);

        $labels = [];
        foreach (self::listOf($this->renderedData()['children']) as $child) {
            $labels[Cast::toString($child['name'])] = $child['libraryNames'] ?? null;
        }
        self::assertSame(['Movies' => ['Films'], 'lib1' => ['Films'], 'movies' => ['Kids'], 'lib2' => ['Kids', 'Family']], $labels);
    }

    /** A folder inside a library path, and a root of the server scope, name no library. */
    public function testOnlyTheLibraryPathsNameALibrary(): void
    {
        $this->roots([$this->lib1, $this->lib2]);

        $this->children(['path' => $this->lib1, 'multi' => '1']);
        self::assertSame([[], []], array_map(static fn(array $child): mixed => $child['libraryNames'] ?? [], self::listOf($this->renderedData()['children'])));

        $this->controller()->childrenPartial(new Request('GET', '/partials/folder-picker/children', ['path' => '', 'scope' => 'server', 'multi' => '1']));
        foreach (self::listOf($this->renderedData()['children']) as $child) {
            self::assertArrayNotHasKey('libraryNames', $child);
        }
    }

    /** @return list<array<array-key, mixed>> */
    private static function listOf(mixed $rows): array
    {
        self::assertIsArray($rows);
        $list = [];
        foreach ($rows as $row) {
            self::assertIsArray($row);
            $list[] = $row;
        }
        return $list;
    }

    public function testServerScopeUsesServerRootsInsteadOfLibraryRoots(): void
    {
        $this->roots([$this->lib1]);

        $this->controller()->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path'  => $this->outside,
            'scope' => 'server',
        ]));

        self::assertSame('partials/folder-picker-rows.php', $this->renderedTemplate());
        self::assertSame($this->outside, $this->renderedData()['parentPath']);
    }

    /**
     * THE REGRESSION THIS SCOPE EXISTS TO AVOID.
     *
     * `scope=server` was `/` on Linux and every drive letter on Windows, so a signed-in user
     * walked the whole tree one level at a time through an endpoint whose purpose is to
     * refuse that. The roots are now an allowlist the server builds from its own data root,
     * its library paths and the directories its settings already name, and a directory none
     * of those reach is refused exactly as a library-scoped one is.
     *
     * Asserted with a data root outside the fixture, so the refusal can only mean the scope
     * is bounded rather than pointed somewhere that happens to exclude this path.
     */
    public function testServerScopeRefusesADirectoryNoConfigurationReaches(): void
    {
        $this->roots([]);
        $unreachable = $this->createTemporaryDirectory('folderpicker_unreachable');

        $response = $this->controller($unreachable)->childrenPartial(
            new Request('GET', '/partials/folder-picker/children', [
                'path'  => $this->outside,
                'scope' => 'server',
            ]),
        );

        self::assertSame('That folder is outside the allowed paths.', $this->renderedData()['errorMessage']);
        self::assertSame([], $this->renderedData()['children']);
    }

    /**
     * A filesystem root is not reachable by naming it either, which is the same refusal read
     * from the other end. The old scope answered this request with the top of the disk.
     */
    public function testServerScopeRefusesTheFilesystemRoot(): void
    {
        $this->roots([]);
        $unreachable = $this->createTemporaryDirectory('folderpicker_unreachable');

        $root = realpath($this->base);
        self::assertIsString($root);
        while (dirname($root) !== $root) {
            $root = dirname($root);
        }

        $response = $this->controller($unreachable)->childrenPartial(
            new Request('GET', '/partials/folder-picker/children', [
                'path'  => $root,
                'scope' => 'server',
            ]),
        );

        self::assertSame('That folder is outside the allowed paths.', $this->renderedData()['errorMessage']);
    }

    /** A directory a settings field already names stays navigable, or the picker loses it. */
    public function testServerScopeReachesADirectoryASettingAlreadyNames(): void
    {
        $this->roots([]);
        $unreachable = $this->createTemporaryDirectory('folderpicker_unreachable');

        $guard = new LibraryPathGuard(
            $this->libraryRepository,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturnCallback(
            fn(string $key): string => $key === 'trash_dir' ? $this->outside : '',
        );

        $controller = new FolderPickerController(
            $guard,
            new ServerFilesystemRoots($guard, $config, $unreachable),
            $this->viewRenderer,
            self::createStub(LoggerInterface::class),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );

        $controller->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path'  => $this->outside,
            'scope' => 'server',
        ]));

        self::assertSame('partials/folder-picker-rows.php', $this->renderedTemplate());
        self::assertSame($this->outside, $this->renderedData()['parentPath']);
    }

    /**
     * The library path field reaches the folder the server scope refuses above, with no
     * library and no setting naming it, because a first library is named by nothing yet.
     */
    public function testLibraryPathScopeReachesAFolderNoConfigurationNames(): void
    {
        $this->roots([]);
        $unreachable = $this->createTemporaryDirectory('folderpicker_unreachable');

        $this->controller($unreachable)->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path'  => $this->outside,
            'scope' => 'library-path',
        ]));

        self::assertSame('partials/folder-picker-rows.php', $this->renderedTemplate());
        self::assertSame(realpath($this->outside), $this->renderedData()['parentPath']);
    }

    /** It opens at a typed path anywhere on the disk, as a picker opened on an edited path does. */
    public function testLibraryPathScopeStartsAtAnInitialFolderNoConfigurationNames(): void
    {
        $this->roots([]);
        $unreachable = $this->createTemporaryDirectory('folderpicker_unreachable');

        $this->controller($unreachable)->shellPartial(new Request('GET', '/partials/folder-picker', [
            'scope'   => 'library-path',
            'initial' => $this->outside,
        ]));

        self::assertSame(realpath($this->outside), $this->renderedData()['parentPath']);
    }

    /** The top of each disk reads as the system names it: `/`, or a drive letter and colon. */
    public function testLibraryPathScopeNamesEachDiskTopAsTheSystemDoes(): void
    {
        $this->roots([]);

        $this->controller()->shellPartial(new Request('GET', '/partials/folder-picker', [
            'scope' => 'library-path',
            'multi' => '1',
        ]));

        $children = $this->renderedData()['children'];
        self::assertIsArray($children);
        self::assertNotSame([], $children);
        foreach ($children as $child) {
            self::assertIsArray($child);
            $path = Cast::toString($child['path'] ?? '');
            $name = Cast::toString($child['name'] ?? '');
            if (preg_match('/^([A-Za-z]):[\\\\\/]?$/', $path, $drive) === 1) {
                self::assertSame(strtoupper($drive[1]) . ':', $name);
            } elseif ($path === '/') {
                self::assertSame('/', $name);
            }
        }
    }

    /**
     * A picker on a Linux machine, whose disk has the one top `/`, on whatever host the test
     * runs. On Linux the library path scope refused every folder, and no test on Windows saw it.
     */
    private function posixController(PosixDiskGuard $disk, HostPlatform $platform = HostPlatform::Linux): FolderPickerController
    {
        $guard = new LibraryPathGuard(
            $this->libraryRepository,
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturn('');

        return new FolderPickerController(
            $guard,
            new ServerFilesystemRoots($guard->bounded($disk), $config, '/var/lib/tabularr', $platform, $disk),
            $this->viewRenderer,
            self::createStub(LoggerInterface::class),
            $disk,
        );
    }

    /** @return iterable<string, array{HostPlatform, string, list<string>}> */
    public static function posixFolders(): iterable
    {
        foreach ([HostPlatform::Linux, HostPlatform::MacOs] as $platform) {
            yield $platform->name . ' top' => [$platform, '/', ['home', 'mnt', 'srv', 'var']];
            yield $platform->name . ' first level' => [$platform, '/home', ['pat']];
            yield $platform->name . ' deep' => [$platform, '/home/pat', ['Videos']];
            yield $platform->name . ' inside a library' => [$platform, '/srv/media', ['Movies']];
            yield $platform->name . ' empty folder' => [$platform, '/mnt', []];
        }
    }

    /** @param list<string> $children */
    #[DataProvider('posixFolders')]
    public function testLibraryPathScopeOpensEveryFolderOfADiskThatStartsAtTheRoot(HostPlatform $platform, string $folder, array $children): void
    {
        $this->roots(['/srv/media']);

        $this->posixController(new PosixDiskGuard(self::POSIX_FOLDERS), $platform)->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path'  => $folder,
            'scope' => 'library-path',
        ]));

        self::assertSame('partials/folder-picker-rows.php', $this->renderedTemplate());
        self::assertSame(PosixDiskGuard::native($folder), $this->renderedData()['parentPath']);
        self::assertSame($children, $this->childNames());
    }

    /** It opens at the path typed in the field, which no configuration names. */
    public function testLibraryPathScopeStartsAtATypedFolderOfADiskThatStartsAtTheRoot(): void
    {
        $this->roots([]);

        $this->posixController(new PosixDiskGuard(self::POSIX_FOLDERS))->shellPartial(new Request('GET', '/partials/folder-picker', [
            'scope'   => 'library-path',
            'initial' => '/home/pat',
        ]));

        self::assertSame(PosixDiskGuard::native('/home/pat'), $this->renderedData()['parentPath']);
        self::assertSame(['Videos'], $this->childNames());
    }

    /** A typed folder that is not there opens the picker at the top, and a relative one is never resolved. */
    public function testLibraryPathScopeOpensAtTheTopForAFolderThatIsNotThere(): void
    {
        $this->roots([]);
        $disk = new PosixDiskGuard(self::POSIX_FOLDERS);

        foreach (['/nowhere', 'home/pat', '../home'] as $initial) {
            $this->posixController($disk)->shellPartial(new Request('GET', '/partials/folder-picker', [
                'scope'   => 'library-path',
                'initial' => $initial,
            ]));
            self::assertSame(['home', 'mnt', 'srv', 'var'], $this->childNames(), $initial);
        }
        self::assertNotContains('home/pat', $disk->asked);
        self::assertNotContains('../home', $disk->asked);
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function scopesThatStayBounded(): iterable
    {
        foreach (['libraries', 'server', 'outside-libraries', 'request-chosen-root', ''] as $scope) {
            yield $scope . ' beside a library' => [$scope, ['/srv/media'], '/home/pat'];
            yield $scope . ' at the top' => [$scope, ['/srv/media'], '/'];
            yield $scope . ' with the library /' => [$scope, ['/'], '/home/pat'];
            yield $scope . ' with the library / spelled another way' => [$scope, ['/srv/..'], '/home/pat'];
        }
    }

    /**
     * No other scope gains a folder from the one that starts at `/`, not even with a library
     * path that is `/`, and the disk is never asked about the folder.
     *
     * @param list<string> $libraries
     */
    #[DataProvider('scopesThatStayBounded')]
    public function testNoOtherScopeReadsTheRootAsHoldingEverything(string $scope, array $libraries, string $folder): void
    {
        $this->roots($libraries);
        $disk = new PosixDiskGuard(self::POSIX_FOLDERS);
        $controller = $this->posixController($disk);

        $response = $controller->childrenPartial(new Request('GET', '/partials/folder-picker/children', ['path' => $folder, 'scope' => $scope]));

        // The refusal lists nothing and offers nothing to choose.
        self::assertNotSame('', $this->renderedData()['errorMessage']);
        self::assertSame([], $this->renderedData()['children']);
        self::assertSame('', $this->renderedData()['parentPath']);

        $controller->shellPartial(new Request('GET', '/partials/folder-picker', ['initial' => '/home/pat', 'scope' => $scope]));

        self::assertNotSame(PosixDiskGuard::native('/home/pat'), $this->renderedData()['parentPath']);
        self::assertNotContains('/home/pat', $disk->asked);
    }

    public function testUnknownScopeFallsBackToLibraryRoots(): void
    {
        $this->roots([$this->lib1]);

        $response = $this->controller()->childrenPartial(new Request('GET', '/partials/folder-picker/children', [
            'path'  => $this->outside,
            'scope' => 'request-chosen-root',
        ]));

        self::assertSame('That folder is outside the allowed paths.', $this->renderedData()['errorMessage']);
        self::assertSame([], $this->renderedData()['children']);
    }
}
