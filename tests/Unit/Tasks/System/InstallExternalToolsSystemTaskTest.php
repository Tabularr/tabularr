<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\AppDataRoot;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Models\FailureCause;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\InstallExternalToolsSystemTask;
use App\Tools\Provisioning\ArchiveExtractor;
use App\Tools\Provisioning\ManagedToolPaths;
use App\Tools\Provisioning\ToolDownload;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolDownloader;
use App\Tools\Provisioning\ToolInstaller;
use App\Tools\Provisioning\ToolInventory;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Outbound\SendsRequestsOnlyToItsOwnListeners;
use Tests\Support\SystemTaskLines;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;

/**
 * The task behind the Install button: which packages a run covers, and what it reports.
 *
 * The install *mechanics* are {@see \Tests\Unit\Tools\Provisioning\ToolInstallerTest}'s
 * job and are not repeated here. What is tested here is everything the task adds on top.
 * The option that says which package, the refusal to guess when that option is wrong, the
 * wording a finished run leaves behind, and the cache bump without which a freshly
 * installed binary stays invisible to the rest of the app.
 *
 * A real {@see ToolInstaller} is wired over fake transfer collaborators rather than mocked,
 * because "already installed ⇒ skipped" is the installer's decision and the skip case
 * is that the task honors it rather than re-deciding.
 */
#[AllowMockObjectsWithoutExpectations]
#[RequiresOperatingSystemFamily('Windows')]
final class InstallExternalToolsSystemTaskTest extends TestCase
{
    use SendsRequestsOnlyToItsOwnListeners;
    use CreatesTemporaryDirectories;

    private string $dataRoot = '';
    private string $binDir = '';
    private string|false $originalDataDir = false;
    private ?string $originalPath = null;
    /** @var \PHPUnit\Framework\MockObject\MockObject&VersionedCache */
    private VersionedCache $cache;

    /**
     * The catalog pins Windows artifacts only, so on any other platform this task refuses by
     * design. See PACKAGING.md "Media tools". The class requires Windows rather than skipping
     * from setUp(), because tearDown() runs after such a skip and would restore a PATH it
     * never saved, leaving it empty for every later test in the process.
     */
    protected function setUp(): void
    {
        $this->dataRoot = $this->createTemporaryDirectory('tool-install-task') . '/tool-install-task';
        $this->binDir = $this->dataRoot . '/bin';
        mkdir($this->binDir, 0o777, true);

        $this->originalDataDir = getenv('TABULARR_DATA_DIR');
        putenv('TABULARR_DATA_DIR=' . $this->dataRoot);
        AppDataRoot::resetForTests();

        // PATH is REPLACED, not prepended. The development host has a real ffmpeg on it, and the
        // all-packages run now asks whether the system already provides a package. So
        // leaving the machine's PATH in place would make these outcomes depend on what
        // happens to be installed on whoever runs the suite.
        $current = getenv('PATH');
        $this->originalPath = is_string($current) ? $current : '';
        putenv('PATH=' . $this->binDir);

        $this->cache = $this->createMock(VersionedCache::class);
    }

    protected function tearDown(): void
    {
        if ($this->originalPath !== null) {
            putenv('PATH=' . $this->originalPath);
        }

        if (is_string($this->originalDataDir)) {
            putenv('TABULARR_DATA_DIR=' . $this->originalDataDir);
        } else {
            putenv('TABULARR_DATA_DIR');
        }
        AppDataRoot::resetForTests();

    }

    // Which packages a run covers

    public function testAnEmptyPackageOptionMeansAllOfThem(): void
    {
        $this->markEveryPackageCurrent();
        $downloader = $this->downloaderThatMustNotRun();

        $result = $this->task($downloader)->execute($this->context([]), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        foreach (ToolPackage::mediaTools() as $package) {
            self::assertStringContainsString($package->label(), $result->getMessage());
        }
    }

    public function testANamedPackageCoversOnlyThatOne(): void
    {
        $this->markEveryPackageCurrent();
        $downloader = $this->downloaderThatMustNotRun();

        $result = $this->task($downloader)->execute($this->context(['package' => 'mediainfo']), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString('MediaInfo', $result->getMessage());
        self::assertStringNotContainsString('MKVToolNix', $result->getMessage());
    }

    /**
 * A name that matches nothing must fail the run.
 *
 * The two silent readings are both worse: falling back to "all" turns a typo into an
 * unrequested 68 MB download, and falling back to "none" reports success over work
 * that never happened.
 */
    public function testAnUnknownPackageIsRejectedRatherThanGuessed(): void
    {
        $validation = $this->task($this->downloaderThatMustNotRun())
            ->validate($this->context(['package' => 'ffmpg']));

        self::assertTrue($validation->isFailure());
        self::assertStringContainsString('ffmpg', $validation->getMessage());
    }

    public function testValidateAcceptsAKnownPackageAndTheAllSentinel(): void
    {
        $task = $this->task($this->downloaderThatMustNotRun());

        self::assertTrue($task->validate($this->context(['package' => 'ffmpeg']))->isSuccess());
        self::assertTrue($task->validate($this->context([]))->isSuccess());
    }

    // What a finished run reports

    /**
 * Pressing "install everything" with everything already installed is a success that
 * says so. Not a failure, and not a silent nothing. This is what makes the button
 * safe to press when only one of the three is actually missing.
 */
    public function testAnAlreadyCurrentPackageIsReportedAsUpToDate(): void
    {
        $this->markEveryPackageCurrent();

        $result = $this->task($this->downloaderThatMustNotRun())
            ->execute($this->context(['package' => 'ffmpeg']), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString('was up to date already', $result->getMessage());
    }

    /** A tool whose name starts with a small letter keeps it at the start of the sentence, because it is the program's name. */
    public function testAToolNameKeepsItsSmallFirstLetter(): void
    {
        $this->markEveryPackageCurrent();

        $result = $this->task($this->downloaderThatMustNotRun())
            ->execute($this->context(['package' => 'dovi_tool']), $this->reporter());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringStartsWith('dovi_tool ', $result->getMessage());
    }

    public function testAFailedDownloadFailsTheRunAndNamesThePackage(): void
    {
        $result = $this->task($this->downloaderFailingWith('the network is on fire'))
            ->execute($this->context(['package' => 'mediainfo']), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('MediaInfo', $result->getMessage());
        self::assertStringContainsString('the network is on fire', $result->getMessage());
        self::assertNull($result->getFailureReason(), 'A failure the internet does not explain carries no internet cause.');
    }

    public function testAnOfflineDownloadKeepsItsSentenceAndLevelThroughTheInstallerAndTask(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', flags: STREAM_SERVER_BIND);
        self::assertIsResource($socket);
        try {
            $address = stream_socket_get_name($socket, false);
            self::assertIsString($address);
            $catalog = new class ($address) extends ToolDownloadCatalog {
                public function __construct(private readonly string $address) {}

                public function find(ToolPackage $package): ToolDownload
                {
                    return new ToolDownload(
                        $package,
                        '1.0',
                        'https://' . $this->address . '/tool.zip',
                        hash('sha256', 'payload'),
                        7,
                        '',
                        ['mediainfo' => 'MediaInfo.exe'],
                    );
                }
            };
            $logger = new SpyLogger();
            $reporter = self::createStub(TaskProgressReporter::class);
            $terminalMessage = '';
            $reporter->method('emit')->willReturnCallback(
                static function (string $status, int $percent, string $message) use (&$terminalMessage): void {
                    if ($status === 'failed') {
                        $terminalMessage = $message;
                    }
                },
            );
            $result = $this->task(new \App\Tools\Provisioning\CurlToolDownloader($logger), $catalog, logger: $logger)
                ->execute($this->context(['package' => 'mediainfo']), $reporter)
                ->log(new ResultHandler($logger));
            SystemTaskLines::assertLeavesTheCountToTheBar($result);

            self::assertTrue($result->isFailure());
            self::assertSame(LogLevel::Notice, $result->getLogLevel());
            self::assertSame('MediaInfo cannot be installed because the download server cannot be reached.', $result->getMessage());
            self::assertSame(FailureCause::Internet, $result->getFailureReason());
            self::assertSame($result->getMessage(), $terminalMessage);
            self::assertSame([], $logger->messagesAt(LogLevel::Warning));
            self::assertSame([], $logger->messagesAt(LogLevel::Error));
            $details = array_filter(
                $logger->messagesAt(LogLevel::Notice),
                static fn(string $message): bool => str_contains($message, 'Failed to connect'),
            );
            self::assertCount(1, $details);
        } finally {
            fclose($socket);
        }
    }

    public function testEveryOfflinePackageFailureStaysBelowTheEventFloor(): void
    {
        $downloader = new class implements ToolDownloader {
            public function download(ToolDownload $download, string $destinationPath, ?callable $onProgress = null): Result
            {
                return Result::commandFailure(
                    $download->package->label() . ' cannot be installed because the download server cannot be reached.',
                    LogLevel::Notice,
                );
            }
        };
        $logger = new SpyLogger();
        $result = $this->task($downloader, logger: $logger)->execute($this->context([]), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Notice, $result->getLogLevel());
        foreach (ToolPackage::mediaTools() as $package) {
            self::assertStringContainsString($package->label() . ' cannot be installed', $result->getMessage());
        }
        self::assertSame([], $logger->messagesAt(LogLevel::Warning));
        self::assertSame([], $logger->messagesAt(LogLevel::Error));
    }

    /** A run is an internet failure only when every package failed for want of a connection. */
    public function testOnlyARunWhoseEveryFailureIsUnreachableIsAnInternetFailure(): void
    {
        $offline = new class implements ToolDownloader {
            public ?ToolPackage $local = null;

            public function download(ToolDownload $download, string $destinationPath, ?callable $onProgress = null): Result
            {
                if ($download->package === $this->local) {
                    return Result::fileSystemFailure('The staging folder is full.');
                }

                return Result::commandFailure(
                    $download->package->label() . ' cannot be installed because the download server cannot be reached.',
                    LogLevel::Notice,
                )->withFailureReason(FailureCause::Internet);
            }
        };

        $allOffline = $this->task($offline)->execute($this->context([]), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($allOffline);
        self::assertTrue($allOffline->isFailure());
        self::assertSame(FailureCause::Internet, $allOffline->getFailureReason());

        $offline->local = ToolPackage::MediaInfo;
        $mixed = $this->task($offline)->execute($this->context([]), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($mixed);
        self::assertTrue($mixed->isFailure());
        self::assertNull($mixed->getFailureReason());
    }

    /** A run that ends in failure must still say which packages were fine. */
    public function testAFailureIsReportedThroughTheProgressReporterAsTerminal(): void
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $seen = [];
        $reporter->method('emit')->willReturnCallback(
            static function (string $status) use (&$seen): void {
                $seen[] = $status;
            },
        );

        $result = $this->task($this->downloaderFailingWith('nope'))
            ->execute($this->context(['package' => 'mediainfo']), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isFailure());
        self::assertContains('failed', $seen);
    }

    // What "everything missing" means

    /**
 * The all-packages run must leave a package the machine already provides alone.
 *
 * Discovery prefers a managed copy over anything on PATH, so downloading here would
 * *shadow* the user's own install. And the button that does it is labeled "install
 * everything missing". On a box where all three came from their own installers it
 * would fetch 68 MB and quietly take over three working tools.
 */
    public function testAllModeLeavesAPackageTheSystemAlreadyProvidesAlone(): void
    {
        // The other two are marked current so the download that must not happen can only
        // be MediaInfo's: without them the run would legitimately install two packages
        // and the fake would fail for the wrong reason.
        $this->putOnPath('mediainfo');
        $this->markPackageCurrent(ToolPackage::Ffmpeg);
        $this->markPackageCurrent(ToolPackage::MkvToolNix);

        $result = $this->task($this->downloaderThatMustNotRun())
            ->execute($this->context([]), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString('MediaInfo comes with this system', $result->getMessage());
        // And the two managed ones keep their own, different wording. A marker at the
        // pinned version is not the same fact as "somebody else installed this".
        self::assertStringContainsString('were up to date already', $result->getMessage());
        self::assertStringNotContainsString('MediaInfo was up to date', $result->getMessage());
    }

    /** Nothing was installed, so nothing should cost every worker its config cache. */
    public function testASystemProvidedSkipDoesNotBumpTheCache(): void
    {
        $this->putOnPath('mediainfo');
        $this->markPackageCurrent(ToolPackage::Ffmpeg);
        $this->markPackageCurrent(ToolPackage::MkvToolNix);
        $this->cache->expects(self::never())->method('bump');

        $result = $this->task($this->downloaderThatMustNotRun())
            ->execute($this->context([]), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
 * Naming the package overrides the skip.
 *
 * "The one I have is broken, give me yours" is exactly what a per-row Install button
 * on a system-provided package means, and it is the only way a user can say it. Only
 * the unnamed all-run is allowed to decide a package is somebody else's business.
 */
    public function testANamedPackageIsInstalledEvenWhenTheSystemProvidesIt(): void
    {
        $this->putOnPath('mediainfo');
        $this->cache->expects(self::once())
            ->method('bump')
            ->with(CacheNamespace::CONFIG_GLOBAL)
            ->willReturn(Result::successWithInt(1));

        $result = $this->taskWithFixtureArtifact()
            ->execute($this->context(['package' => 'mediainfo']), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString('MediaInfo 9.9.9-fixture is new', $result->getMessage());
    }

    // The cache bump

    /** The progress moves back only where the download does, as when a continued file fails its check and starts over. */
    public function testDownloadProgressSuppressesDuplicatesFollowsAFileThatStartsOverAndCapsItsBand(): void
    {
        $this->cache->expects(self::once())->method('bump')->with(CacheNamespace::CONFIG_GLOBAL)->willReturn(Result::successWithInt(1));
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$events): void {
            $events[] = [$status, $percent, $message];
        });
        $result = $this->taskWithFixtureArtifact([[0, 0], [0, -1], [0, 100], [1, 100], [1, 100], [0, 100], [50, 100], [100, 100], [101, 100]])
            ->execute($this->context(['package' => ' mediainfo ']), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        self::assertSame([
            ['running', 1, 'Installing MediaInfo 9.9.9-fixture (21 B)...'],
            ['running', 1, 'Downloading MediaInfo: 0 B of 100 B.'],
            ['running', 1, 'Downloading MediaInfo: 1 B of 100 B.'],
            ['running', 1, 'Downloading MediaInfo: 0 B of 100 B.'],
            ['running', 50, 'Downloading MediaInfo: 50 B of 100 B.'],
            ['running', 99, 'Downloading MediaInfo: 100 B of 100 B.'],
            ['running', 99, 'Downloading MediaInfo: 101 B of 100 B.'],
            ['running', 100, 'Installed MediaInfo 9.9.9-fixture.'],
        ], $events);
        self::assertSame('MediaInfo 9.9.9-fixture is new. 1 tool installed.', $result->getMessage());
    }

    public function testAlreadyCurrentPackagesEachReportTheirOwnProgressSlice(): void
    {
        $this->markEveryPackageCurrent();
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$events): void {
            $events[] = [$status, $percent, $message];
        });
        $result = $this->task($this->downloaderThatMustNotRun())->execute($this->context([]), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess());
        self::assertSame([1, 33, 33, 66, 66, 99], array_column($events, 1));
        self::assertSame(['running', 33, 'FFmpeg is already up to date.'], $events[1]);
        self::assertSame(['running', 66, 'MediaInfo is already up to date.'], $events[3]);
        self::assertSame(['running', 99, 'MKVToolNix is already up to date.'], $events[5]);
    }

    /**
 * Without this the install looks like it did nothing: `ToolAvailability` caches all
 * six locations under CONFIG_GLOBAL, and a new file on disk changes no setting, so
 * every surface would keep reporting the tool missing until something unrelated
 * happened to write config.json.
 */
    public function testASuccessfulInstallInvalidatesTheToolLocationCache(): void
    {
        $this->cache->expects(self::once())
            ->method('bump')
            ->with(CacheNamespace::CONFIG_GLOBAL)
            ->willReturn(Result::successWithInt(1));

        $result = $this->taskWithFixtureArtifact()
            ->execute($this->context(['package' => 'mediainfo']), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString('MediaInfo 9.9.9-fixture is new', $result->getMessage());
        self::assertFileExists(ManagedToolPaths::packageDir(ToolPackage::MediaInfo) . '/MediaInfo.exe');
    }

    /** Nothing changed on disk, so nothing should cost every worker its config cache. */
    public function testARunThatInstalledNothingDoesNotBumpTheCache(): void
    {
        $this->markEveryPackageCurrent();
        $this->cache->expects(self::never())->method('bump');

        $result = $this->task($this->downloaderThatMustNotRun())
            ->execute($this->context([]), $this->reporter());
        SystemTaskLines::assertLeavesTheCountToTheBar($result);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    // Fixtures

    public function testStopsBetweenToolPackages(): void
    {
        $this->markEveryPackageCurrent();
        $clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $deadline = new \App\Tasks\Execution\TaskDeadline($clock);
        $deadline->beginSystemRun(5);
        $downloader = $this->createMock(ToolDownloader::class);
        $downloader->expects(self::never())->method('download');
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function () use ($clock): void {
            $clock->advance(6);
        });
        $result = $this->task($downloader, deadline: $deadline)->execute($this->context([]), $reporter);
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        self::assertTrue($result->isFailure());
        self::assertSame('Stopped after 5 seconds, the time limit per run.', $result->getMessage());
    }

    /** A failure that ends its own sentence, as the bzip2 one does, gets no second period from the run's summary. */
    public function testAFailureThatEndsItsSentenceGetsNoSecondPeriod(): void
    {
        $result = $this->task($this->downloaderFailingWith('Install bzip2 and install the tool again.'))
            ->execute($this->context(['package' => 'mediainfo']), $this->reporter());

        self::assertTrue($result->isFailure());
        self::assertStringEndsWith('Install bzip2 and install the tool again.', $result->getMessage());
        self::assertStringNotContainsString('..', $result->getMessage());
    }

    private function task(ToolDownloader $downloader, ?ToolDownloadCatalog $catalog = null, ?\App\Tasks\Execution\TaskDeadline $deadline = null, ?SpyLogger $logger = null): InstallExternalToolsSystemTask
    {
        $catalog ??= new ToolDownloadCatalog();
        $logger ??= new SpyLogger();

        return new InstallExternalToolsSystemTask(
            new ToolInstaller($downloader, $this->extractorPlanting([]), resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), ),
            $catalog,
            new ToolInventory($catalog, ToolAvailabilityFactory::configured(), resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), ),
            $this->cache,
            new ByteFormatter(),
            $logger,
            new ResultHandler($logger),
            deadline: $deadline ?? new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            ocrModels: new \App\Tools\Provisioning\OcrModelInstaller($downloader, new \App\Tools\Provisioning\OcrModelCatalog(), new \App\Tools\Provisioning\OcrModels(new \App\Tools\Provisioning\OcrModelCatalog())),
        );
    }

    /**
 * A task wired to one small artifact the fakes can genuinely produce, hash and all.
 *
 * The real MediaInfo download is 4 MB behind a pinned SHA-256 that nothing but the
 * real bytes can satisfy. Which is the point of pinning it. So the success path is
 * exercised against a fixture {@see ToolDownload} whose hash is *derived* from the
 * payload here rather than typed in, so the two cannot drift apart.
 * @param list<array{int, int}>|null $progressSamples
 */
    private function taskWithFixtureArtifact(?array $progressSamples = null): InstallExternalToolsSystemTask
    {
        $payload = 'fixture-archive-bytes';
        $catalog = new class ($payload) extends ToolDownloadCatalog {
            public function __construct(private readonly string $payload) {}

            public function find(ToolPackage $package): ToolDownload
            {
                return new ToolDownload(
                    package: $package,
                    version: '9.9.9-fixture',
                    url: 'https://example.invalid/fixture.zip',
                    sha256: hash('sha256', $this->payload),
                    bytes: strlen($this->payload),
                    stripPrefix: '',
                    executables: ['mediainfo' => 'MediaInfo.exe'],
                );
            }
        };

        $downloader = new class ($payload, $progressSamples) implements ToolDownloader {
            /** @param list<array{int, int}>|null $samples */
            public function __construct(private readonly string $payload, private readonly ?array $samples) {}

            public function download(ToolDownload $download, string $destinationPath, ?callable $onProgress = null): Result
            {
                file_put_contents($destinationPath, $this->payload);
                if ($onProgress !== null) {
                    foreach ($this->samples ?? [[strlen($this->payload), strlen($this->payload)]] as [$received, $expected]) {
                        $onProgress($received, $expected);
                    }
                }

                return Result::success('planted');
            }
        };

        return new InstallExternalToolsSystemTask(
            new ToolInstaller($downloader, $this->extractorPlanting(['MediaInfo.exe' => 'binary']), resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), ),
            $catalog,
            new ToolInventory($catalog, ToolAvailabilityFactory::configured(), resultHandler: new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), ),
            $this->cache,
            new ByteFormatter(),
            new SpyLogger(),
            new ResultHandler(new SpyLogger()),
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            ocrModels: new \App\Tools\Provisioning\OcrModelInstaller($downloader, new \App\Tools\Provisioning\OcrModelCatalog(), new \App\Tools\Provisioning\OcrModels(new \App\Tools\Provisioning\OcrModelCatalog())),
        );
    }

    /** @param array<string, mixed> $options */
    private function context(array $options): TaskExecutionContext
    {
        return new TaskExecutionContext(1, TaskKeys::of(InstallExternalToolsSystemTask::class), $options, [], null);
    }

    private function reporter(): TaskProgressReporter
    {
        return self::createStub(TaskProgressReporter::class);
    }

    /** Installs every package at exactly the version the catalog pins, its marker and its programs. */
    private function markEveryPackageCurrent(): void
    {
        foreach (ToolPackage::cases() as $package) {
            $this->markPackageCurrent($package);
        }
    }

    /**
     * Writes the marker of the pinned version and every program it names, because the installer
     * calls a package current only while its programs are there too.
     */
    private function markPackageCurrent(ToolPackage $package): void
    {
        $download = (new ToolDownloadCatalog())->find($package);
        if ($download === null) {
            return;
        }
        $dir = ManagedToolPaths::packageDir($package);
        @mkdir($dir, 0o777, true);
        foreach ($download->executables as $relative) {
            $program = $dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            @mkdir(dirname($program), 0o777, true);
            file_put_contents($program, 'stub');
        }
        file_put_contents(
            ManagedToolPaths::markerPath($package),
            (string) json_encode([
                'package' => $package->value,
                'version' => $download->version,
            ]),
        );
    }

    /**
 * Put every executable of a package on the (replaced) PATH, with no marker.
 *
 * That combination. Runs, but this app did not install it. Is what
 * {@see \App\Tools\Provisioning\ToolInstallStatus::isProvidedBySystem()} reports, and
 * it is the ordinary state of a machine whose owner installed the tool themselves.
 */
    private function putOnPath(string $packageValue): void
    {
        $package = ToolPackage::from($packageValue);
        foreach ($package->tools() as $tool) {
            // `.exe`, because ToolLocator walks PATHEXT and the bare name is not runnable
            // on Windows. Contents are irrelevant: the probe is "exists and is executable",
            // never an invocation.
            file_put_contents($this->binDir . DIRECTORY_SEPARATOR . $tool->value . '.exe', 'stub');
        }
    }

    /**
 * A downloader whose being called at all is the failure.
 *
 * Asserting inside the fake rather than counting afterwards: "the skip path did not
 * download" is the claim, and a fake that answers politely would let a regression pass
 * as long as the summary wording happened to survive.
 */
    private function downloaderThatMustNotRun(): ToolDownloader
    {
        return new class implements ToolDownloader {
            public function download(ToolDownload $download, string $destinationPath, ?callable $onProgress = null): Result
            {
                TestCase::fail('The installer downloaded a package that was already current.');
            }
        };
    }

    private function downloaderFailingWith(string $message): ToolDownloader
    {
        return new class ($message) implements ToolDownloader {
            public function __construct(private readonly string $message) {}

            public function download(ToolDownload $download, string $destinationPath, ?callable $onProgress = null): Result
            {
                return Result::commandFailure($this->message);
            }
        };
    }

    /**
 * An extractor that writes the files a real archive would have contained.
 *
 * @param array<string, string> $files relative path => contents
 */
    private function extractorPlanting(array $files): ArchiveExtractor
    {
        return new class ($files) implements ArchiveExtractor {
            /** @param array<string, string> $files */
            public function __construct(private readonly array $files) {}

            public function extract(string $archivePath, string $destinationDir): Result
            {
                foreach ($this->files as $relative => $contents) {
                    $path = $destinationDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                    @mkdir(dirname($path), 0o777, true);
                    file_put_contents($path, $contents);
                }

                return Result::success('extracted');
            }
        };
    }
}
