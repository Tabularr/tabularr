<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Access;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteRefusal;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Utils\PathNormalizer;
use App\Library\Access\LibraryWriteAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedDirectoriesConfig;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FixedDirectoryWriteAccess;
use Tests\Support\Temp\CreatesDirectoryLinks;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The decision order behind "Library Access", which is five rules that have to be asked in
 * one sequence.
 *
 * Each rule can be right on its own and wrong in company. An app directory checked after the
 * general setting stops the log pruner on a read-only install. A path's own access checked
 * before the general setting lets a writable library through on an install the user set to
 * read only. Nothing in the UI distinguishes either from correct behavior until files are
 * changed that should not have been.
 *
 * See docs/LIBRARY_ACCESS.md "The decision order".
 */
final class LibraryWriteAccessTest extends TestCase
{
    use CreatesDirectoryLinks;
    use CreatesTemporaryDirectories;

    private const string DATA_ROOT = '/srv/appdata';
    private const string LIBRARY = '/data/media';
    private const string READ_ONLY_LIBRARY = '/data/archive';

    public function testAnAppDirectoryIsWritableWhileTheInstallIsReadOnly(): void
    {
        $verdict = $this->access(globalReadOnly: true)->verdictFor(self::DATA_ROOT . '/logs/app.log');

        self::assertTrue($verdict->allowed, 'read only is about the user\'s files, not Tabularr\'s own state');
    }

    /**
     * A library at `/data/media` with the data root under it is a normal Docker layout, and
     * the app directory has to win there. A predicate reading "outside the data root" gets
     * this backwards and refuses the app its own log directory.
     */
    public function testAnAppDirectoryNestedUnderALibraryRootIsStillWritable(): void
    {
        $access = new LibraryWriteAccess(
            new FixedDirectoriesConfig(self::LIBRARY . '/.appdata', fileBooleans: ['library_read_only' => true]),
            FixedLibraryRegistry::withPaths([$this->libraryPath(self::LIBRARY, readOnly: false)]),
            FixedDirectoryWriteAccess::allWritable(),
            self::versionedCache(),
        );

        self::assertTrue($access->verdictFor(self::LIBRARY . '/.appdata/logs/app.log')->allowed);
        self::assertFalse($access->verdictFor(self::LIBRARY . '/Dune (2021)/Dune.mkv')->allowed);
    }

    /** No setting opens the tasks folder or config.json, and nothing in the order comes first. */
    public function testTheAppFilesAreRefusedWhateverTheSettingsSay(): void
    {
        $access = new LibraryWriteAccess(
            new FixedDirectoriesConfig(AppDataRoot::resolve(), fileBooleans: ['library_read_only' => false]),
            FixedLibraryRegistry::withPaths([$this->libraryPath(AppDataRoot::resolve(), readOnly: false)]),
            FixedDirectoryWriteAccess::allWritable(),
            self::versionedCache(),
        );

        foreach ([AppDataRoot::tasksDir() . '/Evil.php', AppDataRoot::configJsonPath(), AppDataRoot::scriptsDir() . '/evil.sh'] as $path) {
            $verdict = $access->verdictFor($path);
            self::assertFalse($verdict->allowed, $path);
            self::assertSame(WriteRefusal::AppFiles, $verdict->refusal, $path);
        }
    }

    /** The other nesting: a library root under the data root, where the library still wins. */
    public function testALibraryRootNestedUnderTheDataRootIsRefused(): void
    {
        $access = new LibraryWriteAccess(
            new FixedDirectoriesConfig(self::DATA_ROOT, fileBooleans: ['library_read_only' => true]),
            FixedLibraryRegistry::withPaths([$this->libraryPath(self::DATA_ROOT . '/media', readOnly: false)]),
            FixedDirectoryWriteAccess::allWritable(),
            self::versionedCache(),
        );

        $verdict = $access->verdictFor(self::DATA_ROOT . '/media/Dune (2021)/Dune.mkv');

        self::assertFalse(
            $verdict->allowed,
            'a library configured inside the data root holds the user\'s files, not Tabularr\'s',
        );
    }

    /**
     * The trash directory holds the user's files on the user's filesystem. A read-only
     * install must neither move more of them into it nor delete them out of it on a
     * retention timer.
     */
    public function testTheTrashDirectoryIsNotAnAppDirectory(): void
    {
        $access = new LibraryWriteAccess(
            new FixedDirectoriesConfig(
                self::DATA_ROOT,
                directories: ['trash' => '/data/.trash'],
                fileBooleans: ['library_read_only' => true],
            ),
            FixedLibraryRegistry::withPaths([]),
            FixedDirectoryWriteAccess::allWritable(),
            self::versionedCache(),
        );

        self::assertFalse($access->verdictFor('/data/.trash/Dune.mkv')->allowed);
    }

    public function testGlobalReadOnlyRefusesAPathInNoLibraryAtAll(): void
    {
        $verdict = $this->access(globalReadOnly: true)->verdictFor('/elsewhere/Dune.mkv');

        self::assertSame(WriteRefusal::GlobalReadOnly, $verdict->refusal);
        self::assertSame(WritePolicy::GLOBAL_READ_ONLY_MESSAGE, $verdict->message);
    }

    public function testGlobalReadOnlyWinsOverAWritableLibrary(): void
    {
        $verdict = $this->access(globalReadOnly: true)->verdictFor(self::LIBRARY . '/Dune (2021)/Dune.mkv');

        self::assertSame(
            WriteRefusal::GlobalReadOnly,
            $verdict->refusal,
            'the general setting decides the whole install, so the path\'s own access never runs',
        );
    }

    public function testAReadOnlyLibraryRefusesWhileTheInstallIsWritable(): void
    {
        $verdict = $this->access(globalReadOnly: false)->verdictFor(self::READ_ONLY_LIBRARY . '/Dune (2021)/Dune.mkv');

        self::assertSame(WriteRefusal::LibraryReadOnly, $verdict->refusal);
        self::assertStringContainsString('This library is read only', $verdict->message);
        self::assertStringContainsString('archive', $verdict->message, 'the refusal names the library');
    }

    public function testAWritableLibraryIsAllowedWhileAnotherIsReadOnly(): void
    {
        $verdict = $this->access(globalReadOnly: false)->verdictFor(self::LIBRARY . '/Dune (2021)/Dune.mkv');

        self::assertTrue($verdict->allowed);
        self::assertNull($verdict->refusal);
    }

    /** `/data/archive2` is not inside `/data/archive`, so it does not inherit its access. */
    public function testASiblingPrefixDoesNotInheritTheReadOnlyLibrarysAccess(): void
    {
        $access = new LibraryWriteAccess(
            new FixedDirectoriesConfig(self::DATA_ROOT, fileBooleans: ['library_read_only' => false]),
            FixedLibraryRegistry::withPaths([
                $this->libraryPath(self::READ_ONLY_LIBRARY, readOnly: true),
                $this->libraryPath(self::READ_ONLY_LIBRARY . '2', readOnly: false),
            ]),
            FixedDirectoryWriteAccess::allWritable(),
            self::versionedCache(),
        );

        self::assertTrue($access->verdictFor(self::READ_ONLY_LIBRARY . '2/Dune.mkv')->allowed);
        self::assertFalse($access->verdictFor(self::READ_ONLY_LIBRARY . '/Dune.mkv')->allowed);
    }

    /**
     * The fourth rule: a library the app measured and could not write.
     *
     * The refusal names the filesystem's own reason, because that is what separates a wrong
     * owner from a read-only mount, and it offers both fixes, because the app cannot tell
     * from this side which one the user wants.
     */
    public function testALibraryThatFailedItsWriteProbeIsRefused(): void
    {
        $verdict = $this->access(
            globalReadOnly: false,
            refusals: [self::LIBRARY => 'Permission denied'],
        )->verdictFor(self::LIBRARY . '/Dune (2021)/Dune.mkv');

        self::assertSame(WriteRefusal::LibraryNotWritable, $verdict->refusal);
        self::assertStringContainsString('Tabularr cannot write to', $verdict->message);
        self::assertStringContainsString('media', $verdict->message, 'the refusal names the library');
        self::assertStringContainsString('Permission denied', $verdict->message);
        self::assertStringContainsString('mark this library read only', $verdict->message);
    }

    /** A probe that recorded no reason is still a refusal, and the sentence still reads. */
    public function testAFailedProbeWithNoReasonStillRefuses(): void
    {
        $verdict = $this->access(globalReadOnly: false, refusals: [self::LIBRARY => ''])
            ->verdictFor(self::LIBRARY . '/Dune.mkv');

        self::assertSame(WriteRefusal::LibraryNotWritable, $verdict->refusal);
        self::assertStringNotContainsString('::', $verdict->message);
        self::assertStringContainsString('/data/media. Fix the ownership', $verdict->message);
    }

    /**
     * Never probed means allowed, which is what keeps a fresh install from refusing every
     * task until its first scan has run.
     */
    public function testALibraryNothingHasProbedIsAllowed(): void
    {
        $verdict = $this->access(globalReadOnly: false, refusals: [self::READ_ONLY_LIBRARY => 'Permission denied'])
            ->verdictFor(self::LIBRARY . '/Dune.mkv');

        self::assertTrue($verdict->allowed);
        self::assertNull($verdict->refusal);
    }

    /**
     * A library the user set to read only is never reported as a fault, even when a probe of
     * it failed. The choice is the answer, and there is nothing for the user to fix.
     */
    public function testTheChosenReadOnlyReasonWinsOverAFailedProbe(): void
    {
        $verdict = $this->access(
            globalReadOnly: false,
            refusals: [self::READ_ONLY_LIBRARY => 'Permission denied'],
        )->verdictFor(self::READ_ONLY_LIBRARY . '/Dune.mkv');

        self::assertSame(WriteRefusal::LibraryReadOnly, $verdict->refusal);
    }

    /** The general setting still decides the whole install, so a failed probe never runs. */
    public function testGlobalReadOnlyWinsOverAFailedProbe(): void
    {
        $verdict = $this->access(globalReadOnly: true, refusals: [self::LIBRARY => 'Permission denied'])
            ->verdictFor(self::LIBRARY . '/Dune.mkv');

        self::assertSame(WriteRefusal::GlobalReadOnly, $verdict->refusal);
    }

    /**
     * An app directory is writable whatever a probe of the library above it said. A probe of
     * a library root says nothing about the app's own tree, and refusing here would stop the
     * log pruner on a Docker layout whose data root sits inside the media folder.
     */
    public function testAnAppDirectoryIsWritableUnderALibraryThatFailedItsProbe(): void
    {
        $access = new LibraryWriteAccess(
            new FixedDirectoriesConfig(self::LIBRARY . '/.appdata'),
            FixedLibraryRegistry::withPaths([$this->libraryPath(self::LIBRARY, readOnly: false)]),
            FixedDirectoryWriteAccess::refusing([self::LIBRARY => 'Permission denied']),
            self::versionedCache(),
        );

        self::assertTrue($access->verdictFor(self::LIBRARY . '/.appdata/logs/app.log')->allowed);
    }

    /**
     * A work folder is asked as a library is. The general setting refuses it like any path,
     * and a work folder whose entry says read only is refused on its own access.
     */
    public function testAWorkFolderAnswersToItsOwnAccessAndToTheGeneralSetting(): void
    {
        $registry = FixedLibraryRegistry::of([
            new Library('downloads', 'Downloads', '', [$this->libraryPath('/downloads', readOnly: true)], LibraryKind::WorkFolder),
            new Library('scratch', 'Scratch', '', [$this->libraryPath('/scratch', readOnly: false)], LibraryKind::WorkFolder),
        ]);
        $access = static fn(bool $globalReadOnly): LibraryWriteAccess => new LibraryWriteAccess(
            new FixedDirectoriesConfig(self::DATA_ROOT, fileBooleans: ['library_read_only' => $globalReadOnly]),
            $registry,
            FixedDirectoryWriteAccess::allWritable(),
            self::versionedCache(),
        );

        self::assertSame(WriteRefusal::LibraryReadOnly, $access(false)->verdictFor('/downloads/Release/clip.srt')->refusal);
        self::assertTrue($access(false)->verdictFor('/scratch/clip.srt')->allowed);
        self::assertSame(WriteRefusal::GlobalReadOnly, $access(true)->verdictFor('/scratch/clip.srt')->refusal);
    }

    public function testIsReadOnlyReportsTheGeneralSettingAlone(): void
    {
        self::assertTrue($this->access(globalReadOnly: true)->isReadOnly());
        self::assertFalse(
            $this->access(globalReadOnly: false)->isReadOnly(),
            'a read-only library does not make the install read only',
        );
    }

    /** @param array<string, string> $refusals library path to the reason a probe recorded */
    private function access(bool $globalReadOnly, array $refusals = []): LibraryWriteAccess
    {
        return new LibraryWriteAccess(
            new FixedDirectoriesConfig(self::DATA_ROOT, fileBooleans: ['library_read_only' => $globalReadOnly]),
            FixedLibraryRegistry::withPaths([
                $this->libraryPath(self::LIBRARY, readOnly: false),
                $this->libraryPath(self::READ_ONLY_LIBRARY, readOnly: true),
            ]),
            $refusals === []
                ? FixedDirectoryWriteAccess::allWritable()
                : FixedDirectoryWriteAccess::refusing($refusals),
            self::versionedCache(),
        );
    }

    /**
     * One access lives as long as a worker, and its kept boundary must follow the setting
     * between two checks with no request boundary in between.
     */
    public function testOneAccessFollowsAChangedTrustedFolder(): void
    {
        $trusted = [];
        $config = self::createStub(Config::class);
        $config->method('fileSettingBool')->willReturn(false);
        $config->method('fileSettingStringList')->willReturnCallback(static function () use (&$trusted): array {
            return $trusted;
        });
        $access = new LibraryWriteAccess($config, FixedLibraryRegistry::withPaths([]), FixedDirectoryWriteAccess::allWritable(), self::versionedCache());
        $tool = '/opt/hand-tools/ffmpeg';

        self::assertTrue($access->verdictFor($tool)->allowed);

        $trusted = ['/opt/hand-tools'];
        self::assertSame(WriteRefusal::AppFiles, $access->verdictFor($tool)->refusal, 'a folder listed for tools is never written');

        $trusted = [];
        self::assertTrue($access->verdictFor($tool)->allowed, 'a folder taken off the list is a user folder again');
    }

    /** The data root and the program folder are boot-only, and the kept boundary still follows each. */
    public function testOneAccessFollowsAMovedDataRootAndProgramFolder(): void
    {
        $original = getenv(AppDataRoot::ENV_VAR);
        $base = PathNormalizer::toUnix($this->createTemporaryDirectory('write-boundary'));
        $access = new LibraryWriteAccess(
            new FixedDirectoriesConfig(self::DATA_ROOT, fileBooleans: ['library_read_only' => false]),
            FixedLibraryRegistry::withPaths([]),
            FixedDirectoryWriteAccess::allWritable(),
            self::versionedCache(),
        );

        try {
            putenv(AppDataRoot::ENV_VAR . '=' . $base . '/first');
            AppDataRoot::resetForTests();
            AppDataRoot::setAppRootForTests($base . '/program-one');
            self::assertSame(WriteRefusal::AppFiles, $access->verdictFor($base . '/first/tasks/Evil.php')->refusal);
            self::assertSame(WriteRefusal::AppFiles, $access->verdictFor($base . '/program-one/web/index.php')->refusal);
            self::assertTrue($access->verdictFor($base . '/second/tasks/Evil.php')->allowed);

            putenv(AppDataRoot::ENV_VAR . '=' . $base . '/second');
            AppDataRoot::resetForTests();
            AppDataRoot::setAppRootForTests($base . '/program-one');
            self::assertTrue($access->verdictFor($base . '/first/tasks/Evil.php')->allowed, 'the old data root is a user folder now');
            self::assertSame(WriteRefusal::AppFiles, $access->verdictFor($base . '/second/tasks/Evil.php')->refusal);

            AppDataRoot::setAppRootForTests($base . '/program-two');
            self::assertTrue($access->verdictFor($base . '/program-one/web/index.php')->allowed, 'the old program folder is a user folder now');
            self::assertSame(WriteRefusal::AppFiles, $access->verdictFor($base . '/program-two/web/index.php')->refusal);
        } finally {
            putenv($original === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $original);
            AppDataRoot::resetForTests();
        }
    }

    /** An edit through a link lands at its target, so a target outside every library is refused. */
    public function testAnInPlaceEditThroughALinkToOutsideEveryLibraryIsRefused(): void
    {
        $base = $this->linkTree();
        $this->linkFile($base . '/outside/real.srt', $base . '/movies/Film.en.srt');

        $verdict = $this->linkAccess($base)->inPlaceVerdictFor($base . '/movies/Film.en.srt');

        self::assertSame(WriteRefusal::OutsideLibraries, $verdict->refusal);
        self::assertStringContainsString(' is a link to ', $verdict->message);
        self::assertStringContainsString('real.srt, which is outside every library', $verdict->message);
        self::assertTrue($this->linkAccess($base)->verdictFor($base . '/movies/Film.en.srt')->allowed, 'a move or a rename changes only the link');
    }

    /** A file the app was pointed at directly is held to the same rule as the target of a link. */
    public function testAnInPlaceEditOfAPlainFileOutsideEveryLibraryIsRefused(): void
    {
        $base = $this->linkTree();

        $verdict = $this->linkAccess($base)->inPlaceVerdictFor($base . '/outside/real.srt');

        self::assertSame(WriteRefusal::OutsideLibraries, $verdict->refusal);
        self::assertStringEndsWith('real.srt is outside every library, so Tabularr does not edit it in place.', $verdict->message);
    }

    public function testAnInPlaceEditOfAFileInALibraryIsAllowed(): void
    {
        $base = $this->linkTree();

        self::assertTrue($this->linkAccess($base)->inPlaceVerdictFor($base . '/movies/Film.mkv')->allowed);
    }

    /** A link between two libraries, or into a work folder, edits a file the user gave the app. */
    public function testAnInPlaceEditThroughALinkIntoAnotherLibraryOrAWorkFolderIsAllowed(): void
    {
        $base = $this->linkTree();
        $this->linkFile($base . '/series/Show.mkv', $base . '/movies/Linked.mkv');
        $this->linkFile($base . '/work/clip.srt', $base . '/movies/Clip.srt');

        self::assertTrue($this->linkAccess($base)->inPlaceVerdictFor($base . '/movies/Linked.mkv')->allowed);
        self::assertTrue($this->linkAccess($base)->inPlaceVerdictFor($base . '/movies/Clip.srt')->allowed);
    }

    /** The target's own library decides, so a link cannot reach into a read-only library. */
    public function testAnInPlaceEditThroughALinkIntoAReadOnlyLibraryIsRefused(): void
    {
        $base = $this->linkTree(seriesReadOnly: true);
        $this->linkFile($base . '/series/Show.mkv', $base . '/movies/Linked.mkv');

        self::assertSame(WriteRefusal::LibraryReadOnly, $this->linkAccess($base, seriesReadOnly: true)->inPlaceVerdictFor($base . '/movies/Linked.mkv')->refusal);
    }

    /** A library configured as a link to its folder still holds every file under it. */
    #[DataProvider('directoryLinkKinds')]
    public function testAnInPlaceEditUnderALibraryRootThatIsALinkIsAllowed(string $kind): void
    {
        $base = $this->linkTree();
        $this->createDirectoryLink($kind, $base . '/movies', $base . '/movies-link');
        $access = new LibraryWriteAccess(
            new FixedDirectoriesConfig(self::DATA_ROOT, fileBooleans: ['library_read_only' => false]),
            FixedLibraryRegistry::withPaths([$this->libraryPath(PathNormalizer::normalize($base . '/movies-link'), readOnly: false)]),
            FixedDirectoryWriteAccess::allWritable(),
            self::versionedCache(),
        );

        self::assertTrue($access->inPlaceVerdictFor($base . '/movies-link/Film.mkv')->allowed);
    }

    /**
     * A link into a read-only library whose configured root spells it through a link is judged by
     * that library's access, as a mapped or substituted drive's final path spells it too.
     */
    #[DataProvider('directoryLinkKinds')]
    public function testAnInPlaceEditThroughALinkIntoAReadOnlyLibraryConfiguredThroughALinkIsRefused(string $kind): void
    {
        $base = $this->linkTree();
        $this->createDirectoryLink($kind, $base . '/series', $base . '/series-link');
        $this->linkFile($base . '/series/Show.mkv', $base . '/movies/Linked.mkv');
        $access = new LibraryWriteAccess(
            new FixedDirectoriesConfig(self::DATA_ROOT, fileBooleans: ['library_read_only' => false]),
            FixedLibraryRegistry::of([
                new Library('movies', 'Movies', '', [$this->libraryPath(PathNormalizer::normalize($base . '/movies'), readOnly: false)]),
                new Library('series', 'Series', '', [$this->libraryPath(PathNormalizer::normalize($base . '/series-link'), readOnly: true)]),
            ]),
            FixedDirectoryWriteAccess::allWritable(),
            self::versionedCache(),
        );

        self::assertSame(WriteRefusal::LibraryReadOnly, $access->inPlaceVerdictFor($base . '/movies/Linked.mkv')->refusal);
        self::assertTrue($access->inPlaceVerdictFor($base . '/movies/Film.mkv')->allowed);
    }

    /** A link whose target runs through a folder link leads where that folder link does, which the edit reaches. */
    public function testAnInPlaceEditThroughALinkWhoseTargetRunsThroughAFolderLinkIsRefused(): void
    {
        $base = $this->linkTree();
        $this->createDirectoryLink(PHP_OS_FAMILY === 'Windows' ? 'junction' : 'symlink', $base . '/outside', $base . '/movies/jn');
        $this->linkFile($base . '/movies/jn/real.srt', $base . '/movies/Chain.en.srt');

        $verdict = $this->linkAccess($base)->inPlaceVerdictFor($base . '/movies/Chain.en.srt');

        self::assertSame(WriteRefusal::OutsideLibraries, $verdict->refusal);
        self::assertStringContainsString('real.srt, which is outside every library', $verdict->message);
    }

    /** A link to a link inside the library leads where the second one does. */
    public function testAnInPlaceEditThroughALinkToALinkIsRefused(): void
    {
        $base = $this->linkTree();
        $this->linkFile($base . '/outside/real.srt', $base . '/movies/First.en.srt');
        $this->linkFile($base . '/movies/First.en.srt', $base . '/movies/Second.en.srt');

        self::assertSame(WriteRefusal::OutsideLibraries, $this->linkAccess($base)->inPlaceVerdictFor($base . '/movies/Second.en.srt')->refusal);
    }

    /** A tool edits the app's own copy in the temp or transcode directory, plainly or through a link. */
    #[DataProvider('inPlaceAppDirectories')]
    public function testAnInPlaceEditInTheTempOrTranscodeDirectoryIsAllowed(string $directory): void
    {
        $base = $this->linkTree();
        mkdir($base . '/appdata/' . $directory, 0777, true);
        file_put_contents($base . '/appdata/' . $directory . '/copy.mkv', 'copy');
        $this->linkFile($base . '/appdata/' . $directory . '/copy.mkv', $base . '/movies/Copy.mkv');
        $access = $this->linkAccess($base, globalReadOnly: true, dataRoot: $base . '/appdata');

        self::assertTrue($access->inPlaceVerdictFor($base . '/appdata/' . $directory . '/copy.mkv')->allowed);
        self::assertTrue($this->linkAccess($base, dataRoot: $base . '/appdata')->inPlaceVerdictFor($base . '/movies/Copy.mkv')->allowed);
    }

    /** @return iterable<string, array{string}> */
    public static function inPlaceAppDirectories(): iterable
    {
        yield 'temp' => ['temp'];
        yield 'transcode' => ['transcode'];
    }

    /** Every other app directory holds the app's own state, which no edit in place changes. */
    #[DataProvider('otherAppDirectories')]
    public function testAnInPlaceEditThroughALinkIntoAnyOtherAppDirectoryIsRefused(string $directory, string $file): void
    {
        $base = $this->linkTree();
        mkdir($base . '/appdata/' . $directory, 0777, true);
        file_put_contents($base . '/appdata/' . $directory . '/' . $file, 'state');
        $this->linkFile($base . '/appdata/' . $directory . '/' . $file, $base . '/movies/Film.en.srt');
        $access = $this->linkAccess($base, dataRoot: $base . '/appdata');

        $verdict = $access->inPlaceVerdictFor($base . '/movies/Film.en.srt');

        self::assertSame(WriteRefusal::OutsideLibraries, $verdict->refusal);
        self::assertStringContainsString($file . ', which is outside every library', $verdict->message);
        self::assertSame(WriteRefusal::OutsideLibraries, $access->inPlaceVerdictFor($base . '/appdata/' . $directory . '/' . $file)->refusal);
        self::assertTrue($access->verdictFor($base . '/appdata/' . $directory . '/' . $file)->allowed, 'Tabularr still writes its own state');
    }

    /** @return iterable<string, array{string, string}> */
    public static function otherAppDirectories(): iterable
    {
        yield 'databases' => ['databases', 'tabularr.db'];
        yield 'logs' => ['logs', 'tabularr.log'];
        yield 'backups' => ['backups', 'tabularr-backup.db'];
        yield 'runtime' => ['runtime', 'sessions.json'];
        yield 'support' => ['support', 'support.zip'];
    }

    /** The temp directory counts by its own real path too, so a temp directory configured as a link still holds its copies. */
    #[DataProvider('directoryLinkKinds')]
    public function testAnInPlaceEditUnderATempDirectoryThatIsALinkIsAllowed(string $kind): void
    {
        $base = $this->linkTree();
        mkdir($base . '/scratch');
        file_put_contents($base . '/scratch/copy.mkv', 'copy');
        $this->createDirectoryLink($kind, $base . '/scratch', $base . '/scratch-link');
        $access = new LibraryWriteAccess(
            new FixedDirectoriesConfig(self::DATA_ROOT, ['temp' => $base . '/scratch-link'], ['library_read_only' => false]),
            FixedLibraryRegistry::withPaths([]),
            FixedDirectoryWriteAccess::allWritable(),
            self::versionedCache(),
        );

        self::assertTrue($access->inPlaceVerdictFor($base . '/scratch-link/copy.mkv')->allowed);
    }

    /** A file that is not there keeps its path's own verdict, and the edit fails on its own. */
    public function testAnInPlaceEditOfAMissingFileTakesThePathsOwnVerdict(): void
    {
        $base = $this->linkTree();

        self::assertTrue($this->linkAccess($base)->inPlaceVerdictFor($base . '/movies/Gone.mkv')->allowed);
        self::assertSame(WriteRefusal::GlobalReadOnly, $this->linkAccess($base, globalReadOnly: true)->inPlaceVerdictFor($base . '/movies/Gone.mkv')->refusal);
    }

    /** A junction to a volume name leaves realpath() at the link's own path, so the edit's landing is read from the disk. */
    public function testAnInPlaceEditThroughAJunctionToAVolumeNameIsRefused(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Volume names and junctions are Windows.');
        }
        $base = $this->linkTree();
        $volumeOutput = [];
        exec(CommandLine::quoteFor('mountvol', true) . ' ' . CommandLine::quoteFor(substr($base, 0, 2) . '\\', true) . ' /L', $volumeOutput, $code);
        $volume = trim(implode('', $volumeOutput));
        if ($code !== 0 || preg_match('/\A\\\\\\\\\?\\\\Volume\{[0-9a-f-]+\}\\\\\z/i', $volume) !== 1) {
            self::markTestSkipped('mountvol named no volume for ' . substr($base, 0, 2));
        }
        $this->createDirectoryLink('junction', $volume . str_replace('/', '\\', substr($base, 3)) . '\\outside', $base . '/movies/extras');
        self::assertNotFalse(realpath($base . '/movies/extras/real.srt'));
        self::assertTrue(PathNormalizer::equalsOnDisk((string) realpath($base . '/movies/extras/real.srt'), $base . '/movies/extras/real.srt'), 'realpath() keeps the junction to a volume name');

        $verdict = $this->linkAccess($base)->inPlaceVerdictFor($base . '/movies/extras/real.srt');

        self::assertSame(WriteRefusal::OutsideLibraries, $verdict->refusal);
        self::assertStringContainsString('real.srt, which is outside every library', $verdict->message);
    }

    /** An existing file whose landing the disk does not name is refused, as Windows answers for a volume with no drive letter. */
    public function testAnInPlaceEditWhoseLandingCannotBeNamedIsRefused(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('readlink() names every file on Windows, so a POSIX host stands in for a landing it cannot name.');
        }
        $base = $this->linkTree();

        $verdict = $this->linkAccess($base, platform: HostPlatform::Windows)->inPlaceVerdictFor($base . '/movies/Film.mkv');

        self::assertSame(WriteRefusal::OutsideLibraries, $verdict->refusal);
        self::assertStringEndsWith('Film.mkv leads to a place Tabularr cannot name, so Tabularr does not edit it in place.', $verdict->message);
        self::assertTrue($this->linkAccess($base, platform: HostPlatform::Windows)->inPlaceVerdictFor($base . '/movies/Gone.mkv')->allowed, 'a missing file fails the edit on its own');
    }

    /** A new file goes where its folder leads, so a linked folder into a read-only library takes none. */
    #[DataProvider('directoryLinkKinds')]
    public function testAPlacementThroughAFolderLinkIntoAReadOnlyLibraryIsRefused(string $kind): void
    {
        $base = $this->linkTree();
        $this->createDirectoryLink($kind, $base . '/series', $base . '/movies/Linked');
        $access = $this->linkAccess($base, seriesReadOnly: true);

        self::assertTrue($access->verdictFor($base . '/movies/Linked/new.nfo')->allowed, 'the name alone is in a writable library');
        self::assertSame(WriteRefusal::LibraryReadOnly, $access->placementVerdictFor($base . '/movies/Linked/new.nfo')->refusal);
        self::assertSame(WriteRefusal::LibraryReadOnly, $access->placementVerdictFor($base . '/movies/Linked/Season 01/Extras/new.nfo')->refusal, 'folders not made yet lead where the link does');
        self::assertTrue($access->placementVerdictFor($base . '/movies/new.nfo')->allowed);
    }

    #[DataProvider('directoryLinkKinds')]
    public function testAPlacementThroughAFolderLinkOutOfEveryLibraryIsRefused(string $kind): void
    {
        $base = $this->linkTree();
        $this->createDirectoryLink($kind, $base . '/outside', $base . '/movies/Away');

        $verdict = $this->linkAccess($base)->placementVerdictFor($base . '/movies/Away/new.nfo');

        self::assertSame(WriteRefusal::OutsideLibraries, $verdict->refusal);
        self::assertStringContainsString('new.nfo is in a linked folder that leads to ', $verdict->message);
        self::assertStringEndsWith('outside, which is outside every library, so Tabularr writes nothing there.', $verdict->message);
    }

    /** A folder outside every library that leads into one is that library's, so the trash cannot reach into a read-only one. */
    #[DataProvider('directoryLinkKinds')]
    public function testAPlacementThroughALinkFromOutsideIntoAReadOnlyLibraryIsRefused(string $kind): void
    {
        $base = $this->linkTree();
        $this->createDirectoryLink($kind, $base . '/series', $base . '/outside/trash');
        $access = $this->linkAccess($base, seriesReadOnly: true);

        self::assertSame(WriteRefusal::LibraryReadOnly, $access->placementVerdictFor($base . '/outside/trash/Show.mkv')->refusal);
        self::assertTrue($access->placementVerdictFor($base . '/outside/Show.mkv')->allowed, 'outside every library by name and landing, as before');
    }

    /** The temp directory configured as a link still takes the app's copies, and a link out of it into a library meets the general setting. */
    #[DataProvider('directoryLinkKinds')]
    public function testAPlacementUnderATempDirectoryThatIsALinkIsAllowed(string $kind): void
    {
        $base = $this->linkTree();
        mkdir($base . '/scratch');
        $this->createDirectoryLink($kind, $base . '/scratch', $base . '/scratch-link');
        $this->createDirectoryLink($kind, $base . '/movies', $base . '/scratch/into-movies');
        $config = new FixedDirectoriesConfig(self::DATA_ROOT, ['temp' => $base . '/scratch-link'], ['library_read_only' => true]);
        $access = new LibraryWriteAccess(
            $config,
            FixedLibraryRegistry::withPaths([$this->libraryPath(PathNormalizer::normalize($base . '/movies'), readOnly: false)]),
            FixedDirectoryWriteAccess::allWritable(),
            self::versionedCache(),
        );

        self::assertTrue($access->placementVerdictFor($base . '/scratch-link/copy.mkv')->allowed);
        self::assertSame(WriteRefusal::GlobalReadOnly, $access->placementVerdictFor($base . '/scratch-link/into-movies/copy.mkv')->refusal);
    }

    /** A folder whose landing the disk does not name takes nothing, as Windows answers for a volume with no drive letter. */
    public function testAPlacementWhoseFolderLandingCannotBeNamedIsRefused(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('readlink() names every folder on Windows, so a POSIX host stands in for a landing it cannot name.');
        }
        $base = $this->linkTree();

        $verdict = $this->linkAccess($base, platform: HostPlatform::Windows)->placementVerdictFor($base . '/movies/new.nfo');

        self::assertSame(WriteRefusal::OutsideLibraries, $verdict->refusal);
        self::assertStringEndsWith('movies leads to a place Tabularr cannot name, so Tabularr writes nothing there.', $verdict->message);
    }

    /** Libraries `movies` and `series`, work folder `work` and a folder `outside` that none of them holds. */
    private function linkTree(bool $seriesReadOnly = false): string
    {
        $base = PathNormalizer::toUnix($this->createTemporaryDirectory('in-place-links'));
        foreach (['movies', 'series', 'work', 'outside'] as $folder) {
            mkdir($base . '/' . $folder);
        }
        file_put_contents($base . '/movies/Film.mkv', 'film');
        file_put_contents($base . '/series/Show.mkv', 'show');
        file_put_contents($base . '/work/clip.srt', 'clip');
        file_put_contents($base . '/outside/real.srt', 'real');

        return $base;
    }

    private function linkAccess(string $base, bool $seriesReadOnly = false, bool $globalReadOnly = false, ?HostPlatform $platform = null, string $dataRoot = self::DATA_ROOT): LibraryWriteAccess
    {
        return new LibraryWriteAccess(
            new FixedDirectoriesConfig($dataRoot, fileBooleans: ['library_read_only' => $globalReadOnly]),
            FixedLibraryRegistry::of([
                new Library('movies', 'Movies', '', [$this->libraryPath(PathNormalizer::normalize($base . '/movies'), readOnly: false)]),
                new Library('series', 'Series', '', [$this->libraryPath(PathNormalizer::normalize($base . '/series'), readOnly: $seriesReadOnly)]),
                new Library('work', 'Work', '', [$this->libraryPath(PathNormalizer::normalize($base . '/work'), readOnly: false)], LibraryKind::WorkFolder),
            ]),
            FixedDirectoryWriteAccess::allWritable(),
            self::versionedCache(),
            $platform,
        );
    }

    private function linkFile(string $target, string $link): void
    {
        if (!@symlink($target, $link)) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }
    }

    /** A real cache, so each test asks the kept boundary as a worker does, from a version map that never moves. */
    private static function versionedCache(): VersionedCache
    {
        $versions = self::createStub(CacheVersionRepository::class);
        $versions->method('getAllVersions')->willReturn(Result::successWithArray([]));

        return new VersionedCache(
            $versions,
            self::createStub(LoggerInterface::class),
            new DatabaseEpoch(sys_get_temp_dir() . '/write-boundary-epoch-never-written'),
        );
    }

    private function libraryPath(string $path, bool $readOnly): LibraryPath
    {
        return new LibraryPath($path, 'movie', 1, null, false, readOnly: $readOnly);
    }
}
