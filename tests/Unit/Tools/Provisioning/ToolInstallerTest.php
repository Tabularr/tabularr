<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Config\AppDataRoot;
use App\Core\Models\Result;
use App\Tools\Provisioning\ArchiveExtractor;
use App\Tools\Provisioning\ManagedToolPaths;
use App\Tools\Provisioning\ToolDownload;
use App\Tools\Provisioning\ToolDownloader;
use App\Tools\Provisioning\ToolInstaller;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The install mechanics: verify-then-extract, atomic activation, idempotence, cleanup.
 *
 * Driven through fake collaborators against a temporary data root. The fakes are not
 * there to avoid testing the real thing. {@see \Tests\Unit\Tools\Provisioning\SevenZipExtractorTest}
 * does that against real archives. They are there so these cases can assert what happens
 * when a download is *tampered with*, which is not something a real download can be asked
 * to do on demand.
 *
 * The property most of these defend is the same one: a failure must leave the previous
 * state exactly as it was. A half-installed tool that reports success is worse than one
 * that never installed, because the marker makes it invisible to the next attempt.
 */
final class ToolInstallerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dataRoot = '';
    private string|false $originalDataDir = false;

    protected function setUp(): void
    {
        $this->dataRoot = $this->createTemporaryDirectory('tool-installer');

        $this->originalDataDir = getenv('TABULARR_DATA_DIR');
        putenv('TABULARR_DATA_DIR=' . $this->dataRoot);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        if (is_string($this->originalDataDir)) {
            putenv('TABULARR_DATA_DIR=' . $this->originalDataDir);
        } else {
            putenv('TABULARR_DATA_DIR');
        }
        AppDataRoot::resetForTests();

    }

    public function testInstallActivatesThePackageAndRecordsAMarker(): void
    {
        $download = $this->download('1.0');
        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );

        $result = $installer->install($download);

        self::assertTrue($result->isSuccess(), $result->getMessage());

        $installed = ManagedToolPaths::packageDir(ToolPackage::Ffmpeg) . '/bin/tool.exe';
        self::assertFileExists($installed);
        self::assertSame('binary', file_get_contents($installed));
        self::assertSame('1.0', $installer->installedVersion(ToolPackage::Ffmpeg));
        self::assertTrue($installer->isCurrent($download));
    }

    /**
     * A second install of the same version does nothing. And, critically, does not even
     * ask the downloader.
     *
     * This is what makes the feature safe to wire to an installer checkbox that reruns on
     * every repair and upgrade: the no-op costs nothing, so nobody is tempted to add
     * conditional logic around the call and get the condition wrong.
     */
    public function testReinstallingTheSameVersionIsANoOpAndDoesNotDownload(): void
    {
        $download = $this->download('1.0');

        // Inline rather than via a helper so the call counter stays visible to static
        // analysis: a helper returning the interface hides the property behind it.
        $downloader = new class implements ToolDownloader {
            public int $calls = 0;

            public function download(ToolDownload $download, string $destinationPath, ?callable $onProgress = null): Result
            {
                ++$this->calls;
                file_put_contents($destinationPath, 'payload');

                return Result::success('fake download');
            }
        };

        $installer = new ToolInstaller($downloader, $this->extractorPlanting(['bin/tool.exe' => 'binary']), resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), );

        self::assertTrue($installer->install($download)->isSuccess());
        $second = $installer->install($download);

        self::assertTrue($second->isNoOp(), 'A current install should report a no-op, not a failure.');
        self::assertSame(1, $downloader->calls, 'The second install must not hit the network.');
    }

    /**
     * Claims audit 2026-12-12, finding 7: a managed ffmpeg whose program is gone, as an antivirus
     * that quarantines it leaves it, is not up to date because its marker says so. The install
     * puts the program back rather than say it is already installed.
     */
    public function testAPackageWhoseProgramIsGoneIsNotUpToDate(): void
    {
        $download = $this->download('1.0');
        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
        self::assertTrue($installer->install($download)->isSuccess(), 'The control: the first install puts the program in place.');
        self::assertTrue($installer->isCurrent($download), 'The control: a complete install is current.');
        $installed = ManagedToolPaths::packageDir(ToolPackage::Ffmpeg) . '/bin/tool.exe';
        unlink($installed);

        self::assertFalse($installer->isCurrent($download), 'The program the marker names is gone, so nothing says the install is current.');
        $again = $installer->install($download);
        self::assertTrue($again->isSuccess());
        self::assertFalse($again->isNoOp(), 'A second install must put the program back rather than say it is already installed.');
        self::assertFileExists($installed);
        self::assertTrue($installer->isCurrent($download));
    }

    /**
     * A program an antivirus emptied rather than removed is still there by name, but it cannot
     * run, so the copy is not up to date and the install puts the program back.
     */
    public function testAPackageWhoseProgramIsEmptyIsNotUpToDate(): void
    {
        $download = $this->download('1.0');
        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
        self::assertTrue($installer->install($download)->isSuccess(), 'The control: the first install puts the program in place.');
        $installed = ManagedToolPaths::packageDir(ToolPackage::Ffmpeg) . '/bin/tool.exe';
        file_put_contents($installed, '');

        self::assertFalse($installer->isCurrent($download), 'An empty program cannot run, so nothing says the install is current.');
        $again = $installer->install($download);
        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertFalse($again->isNoOp(), 'A second install must put the program back rather than say it is already installed.');
        self::assertSame('binary', file_get_contents($installed));
    }

    /** A package folder that is gone, marker and all, is installed again. */
    public function testAPackageWhoseFolderIsGoneIsInstalledAgain(): void
    {
        $download = $this->download('1.0');
        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
        self::assertTrue($installer->install($download)->isSuccess(), 'The control: the first install puts the program in place.');
        $packageDir = ManagedToolPaths::packageDir(ToolPackage::Ffmpeg);
        unlink($packageDir . '/bin/tool.exe');
        unlink(ManagedToolPaths::markerPath(ToolPackage::Ffmpeg));
        rmdir($packageDir . '/bin');
        rmdir($packageDir);

        self::assertFalse($installer->isCurrent($download));
        $again = $installer->install($download);
        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertFalse($again->isNoOp());
        self::assertFileExists($packageDir . '/bin/tool.exe');
    }

    /**
     * Without a network a copy whose program is gone fails the install, which never reads as up to
     * date, and the marker stays, so the next run tries again.
     */
    public function testAProgramThatIsGoneFailsTheInstallWithoutANetwork(): void
    {
        $download = $this->download('1.0');
        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
        self::assertTrue($installer->install($download)->isSuccess(), 'The control: the first install puts the program in place.');
        unlink(ManagedToolPaths::packageDir(ToolPackage::Ffmpeg) . '/bin/tool.exe');

        $offline = new ToolInstaller(
            new class implements ToolDownloader {
                public function download(ToolDownload $download, string $destinationPath, ?callable $onProgress = null): Result
                {
                    return Result::runtimeFailure('No network.')->withFailureReason(\App\Core\Models\FailureCause::Internet);
                }
            },
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
        $result = $offline->install($download);

        self::assertTrue($result->isFailure(), 'A program that is gone and cannot be downloaded is a failure, never a no-op.');
        self::assertSame(\App\Core\Models\FailureCause::Internet, $result->getFailureReason());
        self::assertFalse($offline->isCurrent($download));
    }

    /**
     * Windows finds a file whatever the case of its name, so a program whose name an unpacker or a
     * person wrote in another case still counts as there and is not downloaded again.
     */
    public function testAProgramInAnotherCaseIsCurrentOnWindows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Only Windows finds a file whatever the case of its name, and the task installs on Windows only.');
        }
        $download = $this->download('1.0');
        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
        self::assertTrue($installer->install($download)->isSuccess());
        $bin = ManagedToolPaths::packageDir(ToolPackage::Ffmpeg) . '/bin';
        rename($bin . '/tool.exe', $bin . '/TOOL.EXE');

        self::assertTrue($installer->isCurrent($download));
    }

    /**
     * A tampered archive is refused, and nothing is unpacked.
     *
     * The assertion that matters is the second one: the package directory must not exist.
     * Verifying the hash *after* extraction would still fail the install, but only once
     * the archive had already written its own choice of filenames to disk.
     */
    public function testAHashMismatchRefusesToInstallAnything(): void
    {
        $download = new ToolDownload(
            package: ToolPackage::Ffmpeg,
            version: '1.0',
            url: 'https://example.test/tool.zip',
            sha256: hash('sha256', 'what we expected'),
            bytes: strlen('something else entirely'),
            stripPrefix: '',
            executables: ['ffmpeg' => 'bin/tool.exe'],
        );

        // Inline so `wasCalled` is visible to static analysis. This assertion is the
        // point of the case, so it must not be hidden behind an interface-typed helper.
        $extractor = new class implements ArchiveExtractor {
            public bool $wasCalled = false;

            public function extract(string $archivePath, string $destinationDir): Result
            {
                $this->wasCalled = true;

                return Result::success('fake extraction');
            }
        };

        $installer = new ToolInstaller($this->downloaderYielding('something else entirely'), $extractor, resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), );

        $result = $installer->install($download);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('SHA-256', $result->getMessage());
        self::assertDirectoryDoesNotExist(ManagedToolPaths::packageDir(ToolPackage::Ffmpeg));
        self::assertFalse($extractor->wasCalled, 'Extraction must not be attempted for an unverified archive.');
    }

    /** A size that disagrees with the pin is refused before the hash is even computed. */
    public function testASizeMismatchIsRefused(): void
    {
        $download = new ToolDownload(
            package: ToolPackage::Ffmpeg,
            version: '1.0',
            url: 'https://example.test/tool.zip',
            sha256: hash('sha256', 'payload'),
            bytes: 99_999,
            stripPrefix: '',
            executables: ['ffmpeg' => 'bin/tool.exe'],
        );

        $result = (new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        ))->install($download);

        self::assertTrue($result->isFailure());
        self::assertDirectoryDoesNotExist(ManagedToolPaths::packageDir(ToolPackage::Ffmpeg));
    }

    /**
     * An archive whose layout has drifted fails with a message naming the cause.
     *
     * Upstream reorganizing a release is the realistic way this breaks, and the failure
     * has to point at the catalog rather than looking like a corrupt download. Otherwise
     * the next person re-downloads it three times before reading the message.
     */
    public function testAMissingExpectedExecutableFailsAndActivatesNothing(): void
    {
        $download = $this->download('1.0');
        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/somethingelse.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );

        $result = $installer->install($download);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('layout has changed', $result->getMessage());
        self::assertDirectoryDoesNotExist(ManagedToolPaths::packageDir(ToolPackage::Ffmpeg));
    }

    /**
     * A wrapper directory that the archive does not contain is reported as a layout change.
     *
     * The message has to name the missing *directory*, not merely say "layout has changed":
     * the executable check twenty lines further down fails with that same phrase, so an
     * assertion on the phrase alone cannot tell the two apart. And deleting the `return`
     * here makes the run fall through to exactly that second failure with the suite green.
     * Naming the prefix is what separates "upstream renamed the wrapper" from "upstream
     * moved the binaries", which are different one-line catalog edits.
     */
    public function testAMissingStripPrefixIsReportedAsALayoutChange(): void
    {
        $download = new ToolDownload(
            package: ToolPackage::Ffmpeg,
            version: '1.0',
            url: 'https://example.test/tool.zip',
            sha256: hash('sha256', 'payload'),
            bytes: strlen('payload'),
            stripPrefix: 'tool-1.0/',
            executables: ['ffmpeg' => 'bin/tool.exe'],
        );

        $result = (new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        ))->install($download);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('layout has changed', $result->getMessage());
        self::assertStringContainsString("'tool-1.0/'", $result->getMessage());
        self::assertStringContainsString('did not contain the expected folder', $result->getMessage());
        self::assertStringNotContainsString(
            'missing the expected executable',
            $result->getMessage(),
            'A missing wrapper must not be reported as a missing binary.',
        );
    }

    /** The wrapper directory is stripped, so the catalog's paths are relative to its contents. */
    public function testTheWrapperDirectoryIsStripped(): void
    {
        $download = new ToolDownload(
            package: ToolPackage::Ffmpeg,
            version: '1.0',
            url: 'https://example.test/tool.7z',
            sha256: hash('sha256', 'payload'),
            bytes: strlen('payload'),
            stripPrefix: 'tool-1.0/',
            executables: ['ffmpeg' => 'bin/tool.exe'],
        );

        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['tool-1.0/bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );

        self::assertTrue($installer->install($download)->isSuccess());
        self::assertFileExists(ManagedToolPaths::packageDir(ToolPackage::Ffmpeg) . '/bin/tool.exe');
        self::assertDirectoryDoesNotExist(ManagedToolPaths::packageDir(ToolPackage::Ffmpeg) . '/tool-1.0');
    }

    /** Upgrading replaces the previous install rather than merging into it. */
    public function testUpgradingReplacesThePreviousInstall(): void
    {
        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'v1', 'stale.txt' => 'left over']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
        self::assertTrue($installer->install($this->download('1.0'))->isSuccess());

        $upgraded = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'v2']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
        self::assertTrue($upgraded->install($this->download('2.0'))->isSuccess());

        $dir = ManagedToolPaths::packageDir(ToolPackage::Ffmpeg);
        self::assertSame('v2', file_get_contents($dir . '/bin/tool.exe'));
        self::assertFileDoesNotExist($dir . '/stale.txt', 'The old tree must be replaced, not merged into.');
        self::assertSame('2.0', $upgraded->installedVersion(ToolPackage::Ffmpeg));
    }

    /** Staging holds nothing once an install finishes. It is hundreds of MB otherwise. */
    public function testStagingIsEmptyAfterAnInstall(): void
    {
        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
        self::assertTrue($installer->install($this->download('1.0'))->isSuccess());

        self::assertSame([], $this->entriesIn(ManagedToolPaths::stagingRoot()));
    }

    /** Debris from a process that was killed mid-install is swept by the next one. */
    public function testStaleStagingDebrisIsSweptOnTheNextInstall(): void
    {
        $debris = ManagedToolPaths::stagingRoot() . '/ffmpeg-abandoned';
        mkdir($debris . '/extract', 0o777, true);
        file_put_contents($debris . '/extract/huge.bin', 'left behind');

        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
        self::assertTrue($installer->install($this->download('1.0'))->isSuccess());

        self::assertDirectoryDoesNotExist($debris);
    }

    /** No marker means not installed, whatever happens to be on disk. */
    public function testInstalledVersionIsNullWithoutAMarker(): void
    {
        $installer = new ToolInstaller($this->downloaderYielding('x'), $this->extractorPlanting([]), resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), );

        self::assertNull($installer->installedVersion(ToolPackage::MediaInfo));
    }

    /** A marker that is not valid JSON reads as "not installed" rather than crashing. */
    public function testACorruptMarkerReadsAsNotInstalled(): void
    {
        $dir = ManagedToolPaths::packageDir(ToolPackage::MediaInfo);
        mkdir($dir, 0o777, true);
        file_put_contents($dir . '/' . ManagedToolPaths::MARKER_FILE, '{ this is not json');

        $installer = new ToolInstaller($this->downloaderYielding('x'), $this->extractorPlanting([]), resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), );

        self::assertNull($installer->installedVersion(ToolPackage::MediaInfo));
    }

    /**
     * A marker that cannot be written fails the install.
     *
     * The marker is what every later run reads to answer "is this current?", so an install
     * that activates a tree and then fails to record it is the one outcome the whole
     * ordering exists to prevent. Reporting success would leave a package directory that
     * the next run re-installs from scratch, forever, while the settings page shows the
     * tool as absent. Driven by planting a *directory* where the marker file goes, which
     * is the only way to make the write fail without touching filesystem permissions.
     */
    public function testAMarkerThatCannotBeWrittenFailsTheInstall(): void
    {
        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(
                ['bin/tool.exe' => 'binary'],
                directories: [ManagedToolPaths::MARKER_FILE],
            ),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );

        $result = $installer->install($this->download('1.0'));

        self::assertTrue($result->isFailure(), 'An unrecordable install must not report success.');
        self::assertStringContainsString('install marker', $result->getMessage());
        self::assertNull(
            $installer->installedVersion(ToolPackage::Ffmpeg),
            'Nothing may read as installed once the marker write failed.',
        );
    }

    /**
     * The size-mismatch message names both the size found and the size expected.
     *
     * This is the message an operator reads when a pinned artifact has been re-cut
     * upstream, and the only thing it is good for is the comparison: "34372199, expected
     * 34372200" says re-pin the catalog, while a message missing either half says nothing
     * actionable at all.
     */
    public function testTheSizeMismatchMessageNamesTheSizeFoundAndTheSizeExpected(): void
    {
        $body = 'something else entirely';

        $download = new ToolDownload(
            package: ToolPackage::Ffmpeg,
            version: '1.0',
            url: 'https://example.test/tool.zip',
            sha256: hash('sha256', 'payload'),
            bytes: 99_999,
            stripPrefix: '',
            executables: ['ffmpeg' => 'bin/tool.exe'],
        );

        $result = (new ToolInstaller(
            $this->downloaderYielding($body),
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        ))->install($download);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString((string) strlen($body), $result->getMessage());
        self::assertStringContainsString('99999', $result->getMessage());
        self::assertStringContainsString('The upstream file has changed', $result->getMessage());
    }

    /**
     * A download that left no file at all says so, rather than naming a size it never read.
     *
     * The other arm of the same ternary, and a real shape: a downloader that reports
     * success without writing (a proxy answering 200 with an empty body, a disk that
     * filled between the write and the close) leaves `filesize()` with nothing to measure.
     */
    public function testAnAbsentDownloadIsReportedAsAnUnknownSize(): void
    {
        $downloader = new class implements ToolDownloader {
            public function download(ToolDownload $download, string $destinationPath, ?callable $onProgress = null): Result
            {
                return Result::success('reported success without writing anything');
            }
        };

        $result = (new ToolInstaller($downloader, $this->extractorPlanting(['bin/tool.exe' => 'binary']), resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), ))
            ->install($this->download('1.0'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('an unknown number of', $result->getMessage());
        self::assertDirectoryDoesNotExist(ManagedToolPaths::packageDir(ToolPackage::Ffmpeg));
    }

    /**
     * Every missing executable is named, not just the first one.
     *
     * A package pins several binaries. Mkvtoolnix pins three. And upstream moving all of
     * them is one catalog edit only if the message lists all of them. Reporting the first
     * turns that into three download-and-retry cycles.
     */
    public function testEveryMissingExecutableIsNamed(): void
    {
        $download = new ToolDownload(
            package: ToolPackage::MkvToolNix,
            version: '1.0',
            url: 'https://example.test/tool.zip',
            sha256: hash('sha256', 'payload'),
            bytes: strlen('payload'),
            stripPrefix: '',
            executables: [
                'mkvmerge'    => 'bin/mkvmerge.exe',
                'mkvpropedit' => 'bin/mkvpropedit.exe',
                'mkvextract'  => 'bin/mkvextract.exe',
            ],
        );

        $result = (new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['readme.txt' => 'nothing useful here']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        ))->install($download);

        self::assertTrue($result->isFailure());
        foreach (['mkvmerge', 'mkvpropedit', 'mkvextract'] as $tool) {
            self::assertStringContainsString($tool, $result->getMessage(), "{$tool} was not named.");
        }
    }

    /**
     * Installing one tool leaves every other installed tool alone.
     *
     * The staging sweep walks `scandir()` and skips `.` and `..`; letting either through
     * hands the recursive delete the staging root's own *parent*, which is the directory
     * holding every activated package. The blast radius is "installing mediainfo silently
     * uninstalls ffmpeg", and nothing about the mediainfo install would look wrong.
     */
    public function testInstallingOneToolDoesNotDisturbAnother(): void
    {
        $ffmpeg = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'ffmpeg binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
        self::assertTrue($ffmpeg->install($this->download('1.0'))->isSuccess());

        $second = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/other.exe' => 'mediainfo binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
        $mediaInfo = new ToolDownload(
            package: ToolPackage::MediaInfo,
            version: '2.0',
            url: 'https://example.test/other.zip',
            sha256: hash('sha256', 'payload'),
            bytes: strlen('payload'),
            stripPrefix: '',
            executables: ['mediainfo' => 'bin/other.exe'],
        );
        self::assertTrue($second->install($mediaInfo)->isSuccess());

        self::assertSame(
            'ffmpeg binary',
            file_get_contents(ManagedToolPaths::packageDir(ToolPackage::Ffmpeg) . '/bin/tool.exe'),
            'The first install must survive the second one’s staging sweep.',
        );
        self::assertSame('1.0', $ffmpeg->installedVersion(ToolPackage::Ffmpeg));
        self::assertSame('2.0', $second->installedVersion(ToolPackage::MediaInfo));
    }

    /**
     * An upgrade leaves nothing behind in staging either.
     *
     * The displaced previous install is moved into staging and deleted from there, and
     * that delete is the last statement of a method that has already returned everything
     * its caller looks at. Skipping it costs the whole size of the old tool. 68 MB for
     * ffmpeg. On every single upgrade, and the existing staging assertion covers only a
     * first install, where nothing is displaced.
     */
    public function testAnUpgradeLeavesNothingInStaging(): void
    {
        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'v1']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
        self::assertTrue($installer->install($this->download('1.0'))->isSuccess());

        $upgraded = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'v2']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
        self::assertTrue($upgraded->install($this->download('2.0'))->isSuccess());

        self::assertSame(
            [],
            $this->entriesIn(ManagedToolPaths::stagingRoot()),
            'The displaced previous install must not be left in staging.',
        );
    }

    /**
     * The marker records the provenance of the install, in a form a person can read.
     *
     * Its five fields answer different questions offline, which release, from which URL,
     * against which hash, when. And the settings page, the CLI and the upgrade check each
     * read a different one. Nothing was asserting any field but `version`, so four of them
     * could be renamed, re-keyed or dropped with the suite green. The formatting is part of
     * the contract too: this file exists to be read by whoever is working out why a tool is
     * the version it is, and an escaped-slash one-liner is not that.
     */
    public function testTheMarkerRecordsTheProvenanceOfTheInstall(): void
    {
        $download = $this->download('1.0');

        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );
        self::assertTrue($installer->install($download)->isSuccess());

        $raw = file_get_contents(ManagedToolPaths::markerPath(ToolPackage::Ffmpeg));
        self::assertIsString($raw);

        $marker = json_decode($raw, true);
        self::assertIsArray($marker);

        self::assertSame('ffmpeg', $marker['package'] ?? null);
        self::assertSame('1.0', $marker['version'] ?? null);
        self::assertSame('https://example.test/tool.zip', $marker['source'] ?? null);
        self::assertSame($download->sha256, $marker['sha256'] ?? null);

        $installedAt = $marker['installedAt'] ?? null;
        self::assertIsString($installedAt);
        self::assertNotFalse(
            strtotime($installedAt),
            'installedAt must be a timestamp something can parse.',
        );

        self::assertStringContainsString(
            'https://example.test/tool.zip',
            $raw,
            'The source URL must be stored unescaped — JSON_UNESCAPED_SLASHES.',
        );
        self::assertStringContainsString(
            "\n    \"package\"",
            $raw,
            'The marker must be pretty-printed — JSON_PRETTY_PRINT.',
        );
        self::assertStringEndsWith("\n", $raw, 'The marker must end with a newline.');
    }

    /**
     * A file sitting where the tools directory belongs fails the install by name.
     *
     * `makeDirectory()` ends in a second `is_dir()` that exists to tolerate a concurrent
     * creator; negate it and the method reports success for a directory that does not and
     * cannot exist, so the install walks on and fails several steps later with a message
     * about the download instead of about the data root. The realistic cause is a stray
     * `tools` file. Or a data root on a volume that has gone read-only. And the operator
     * needs the message to point at the directory.
     */
    public function testAFileWhereTheToolsDirectoryBelongsFailsTheInstallByName(): void
    {
        file_put_contents(ManagedToolPaths::root(), 'not a folder');

        $downloader = new class implements ToolDownloader {
            public function download(ToolDownload $download, string $destinationPath, ?callable $onProgress = null): Result
            {
                @file_put_contents($destinationPath, 'payload');

                return Result::success('fake download');
            }
        };

        $result = (new ToolInstaller($downloader, $this->extractorPlanting(['bin/tool.exe' => 'binary']), resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), ))
            ->install($this->download('1.0'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('staging folder', $result->getMessage());
    }

    /** An archive that holds many programs installs only the paths the package keeps. */
    public function testAnInstallKeepsOnlyThePathsThePackageRuns(): void
    {
        $download = new ToolDownload(
            package: ToolPackage::SpeechLanguageModel,
            version: '1.0',
            url: 'https://example.test/tool.tar.bz2',
            sha256: hash('sha256', 'payload'),
            bytes: strlen('payload'),
            stripPrefix: '',
            executables: ['sherpa-onnx-vad' => 'bin/vad', 'sherpa-onnx-offline-language-identification' => 'bin/lid'],
            keep: ['bin/vad', 'bin/lid', 'lib'],
        );
        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/vad' => 'v', 'bin/lid' => 'l', 'bin/tts' => 't', 'lib/libonnxruntime.so' => 'o', 'lib/nested/x.so' => 'x', 'readme.txt' => 'r']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );

        self::assertTrue($installer->install($download)->isSuccess());
        $dir = ManagedToolPaths::packageDir(ToolPackage::SpeechLanguageModel);
        self::assertSame([true, true, false, true, true, false], [
            is_file($dir . '/bin/vad'), is_file($dir . '/bin/lid'), is_file($dir . '/bin/tts'),
            is_file($dir . '/lib/libonnxruntime.so'), is_file($dir . '/lib/nested/x.so'), is_file($dir . '/readme.txt'),
        ]);
    }

    /** A pinned file beside the archive is downloaded, verified, and installed with the programs, and a copy without it is not current. */
    public function testThePinnedFilesAreInstalledBesideThePrograms(): void
    {
        $download = $this->withFile(hash('sha256', 'payload'));
        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );

        self::assertTrue($installer->install($download)->isSuccess());
        $model = ManagedToolPaths::packageDir(ToolPackage::Ffmpeg) . '/models/model.onnx';
        self::assertSame('payload', file_get_contents($model));
        self::assertTrue($installer->isCurrent($download));

        unlink($model);
        self::assertFalse($installer->isCurrent($download), 'a copy whose model is gone is installed again');
    }

    /** A package with files beside its archive reports one progress over every byte it downloads. */
    public function testTheProgressOfAPackageWithFilesCountsEveryDownload(): void
    {
        $seen = [];
        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );

        self::assertTrue($installer->install($this->withFile(hash('sha256', 'payload')), static function (int $received, int $expected) use (&$seen): void {
            $seen[] = [$received, $expected];
        })->isSuccess());
        self::assertSame([[7, 14], [14, 14]], $seen);
    }

    /** A pinned file whose SHA-256 differs installs nothing. */
    public function testAPinnedFileWhoseHashDiffersRefusesTheInstall(): void
    {
        $installer = new ToolInstaller(
            $this->downloaderYielding('payload'),
            $this->extractorPlanting(['bin/tool.exe' => 'binary']),
            resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()),
        );

        $result = $installer->install($this->withFile(str_repeat('0', 64)));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('does not match its expected SHA-256', $result->getMessage());
        self::assertDirectoryDoesNotExist(ManagedToolPaths::packageDir(ToolPackage::Ffmpeg));
    }

    private function withFile(string $sha256): ToolDownload
    {
        return new ToolDownload(
            package: ToolPackage::Ffmpeg,
            version: '1.0',
            url: 'https://example.test/tool.zip',
            sha256: hash('sha256', 'payload'),
            bytes: strlen('payload'),
            stripPrefix: '',
            executables: ['ffmpeg' => 'bin/tool.exe'],
            files: [new \App\Tools\Provisioning\ToolDownloadFile('https://example.test/model.onnx', $sha256, strlen('payload'), 'models/model.onnx')],
        );
    }

    private function download(string $version): ToolDownload
    {
        return new ToolDownload(
            package: ToolPackage::Ffmpeg,
            version: $version,
            url: 'https://example.test/tool.zip',
            sha256: hash('sha256', 'payload'),
            bytes: strlen('payload'),
            stripPrefix: '',
            executables: ['ffmpeg' => 'bin/tool.exe'],
        );
    }

    /** A downloader that writes fixed content to the requested path. */
    private function downloaderYielding(string $content): ToolDownloader
    {
        return new class ($content) implements ToolDownloader {
            public function __construct(private readonly string $content) {}

            public function download(ToolDownload $download, string $destinationPath, ?callable $onProgress = null): Result
            {
                file_put_contents($destinationPath, $this->content);
                if ($onProgress !== null) {
                    $onProgress(strlen($this->content), strlen($this->content));
                }

                return Result::success('fake download');
            }
        };
    }

    /**
     * An extractor that plants a fixed set of relative paths, standing in for an archive
     * with that layout.
     *
     * `$directories` plants entries as directories rather than files. An archive can
     * legitimately contain one where the installer expects a file. That is the whole
     * shape of an upstream layout change. And it is also the only way to make a later
     * `file_put_contents()` at that path fail without touching permissions, which on
     * Windows are not a thing a test can rely on.
     *
     * @param array<string, string> $entries     relative path => contents
     * @param list<string>          $directories relative paths to create as directories
     */
    private function extractorPlanting(array $entries, array $directories = []): ArchiveExtractor
    {
        return new class ($entries, $directories) implements ArchiveExtractor {
            public bool $wasCalled = false;

            /**
             * @param array<string, string> $entries
             * @param list<string>          $directories
             */
            public function __construct(
                private readonly array $entries,
                private readonly array $directories = [],
            ) {}

            public function extract(string $archivePath, string $destinationDir): Result
            {
                $this->wasCalled = true;

                foreach ($this->entries as $relative => $contents) {
                    $target = $destinationDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                    $parent = dirname($target);
                    if (!is_dir($parent)) {
                        mkdir($parent, 0o777, true);
                    }
                    file_put_contents($target, $contents);
                }

                foreach ($this->directories as $relative) {
                    $target = $destinationDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                    if (!is_dir($target)) {
                        mkdir($target, 0o777, true);
                    }
                }

                return Result::success('fake extraction');
            }
        };
    }

    /** @return list<string> */
    private function entriesIn(string $directory): array
    {
        $entries = @scandir($directory);
        if ($entries === false) {
            return [];
        }

        return array_values(array_filter($entries, static fn(string $e): bool => $e !== '.' && $e !== '..'));
    }
}
