<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Cli;

use App\Config\Cli\TaskOptionArgParser;
use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Core\Models\LogLevel;
use App\Core\Utils\ResultHandler;
use App\Library\Services\LibraryConfigSyncService;
use App\Library\Services\WorkFolderService;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\Cli\BatchTaskCliExecutor;
use App\Tasks\Cli\CliTaskCatalog;
use App\Tasks\Cli\CliTaskRunner;
use App\Tasks\Cli\SystemTaskCliExecutor;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\TaskConnectionPreflight;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Library\InMemoryLibraryFirstScans;
use Tests\Support\Library\TaskFirstScanGateFactory;
use Tests\Support\LibraryPathGuardFactory;
use Tests\Support\Logging\DetachedLoggerFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RunOptionsFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\TitleTagPolicyFixture;
use Tests\Support\ToolAvailabilityFactory;

/** CLI option refusals happen before hydration, work-folder creation or executor dispatch. */
final class CliTaskOptionRequirementsTest extends TestCase
{
    /** @return iterable<string, array{list<string>, string}> */
    public static function refusals(): iterable
    {
        yield 'audio defaults' => [['--run', 'remove-audio-tracks'], 'Remove Audio Tracks cannot run until one of its options is set.'];
        yield 'subtitles defaults' => [['--run', 'remove-subtitle-tracks'], 'Remove Subtitle Tracks cannot run until one of its options is set.'];
        yield 'keep forced alone' => [['--run', 'remove-subtitle-tracks', '--option', 'keep_forced=true'], 'Remove Subtitle Tracks cannot run until one of its options is set.'];
        yield 'channel bounds' => [['--run', 'remove-audio-tracks', '--option', 'min_channels=8', '--option', 'max_channels=6'], 'Maximum Channels to Keep cannot be less than Minimum Channels to Keep'];
        yield 'blank list' => [['--run', 'remove-audio-tracks', '--option', 'languages_to_remove=[" "]'], 'cannot run until one of its options is set.'];
    }

    /** @param list<string> $arguments */
    #[DataProvider('refusals')]
    public function testRefusalBeforeStartingTheRun(array $arguments, string $message): void
    {
        $logger = new SpyLogger();
        $config = self::createStub(Config::class);
        $options = RunOptionsFactory::with();
        $registry = new TaskRegistry();
        $hydrator = $this->createMock(ConfigSettingsHydrator::class);
        $hydrator->expects(self::never())->method('hydrate');
        $folders = $this->createMock(WorkFolderService::class);
        $folders->expects(self::never())->method('create');
        $runner = new CliTaskRunner(
            new CliTaskCatalog($registry),
            (new ReflectionClass(SystemTaskCliExecutor::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(BatchTaskCliExecutor::class))->newInstanceWithoutConstructor(),
            $config,
            $options,
            $hydrator,
            $logger,
            new ResultHandler($logger),
            (new ReflectionClass(MercureSettings::class))->newInstanceWithoutConstructor(),
            new TaskOptionArgParser(),
            $registry,
            FixedWritePolicy::readAndWrite(),
            new LaunchOptionSanitizer($logger),
            LibraryPathGuardFactory::withRoots(['/media/Movies']),
            $folders,
            self::createConfiguredStub(LibraryConfigSyncService::class, ['syncFromConfigIfNeeded' => \App\Core\Models\Result::noOp('in sync')]),
            DetachedLoggerFactory::create($config, $options),
            new TaskToolPreflight(ToolAvailabilityFactory::configured()),
            new TaskConnectionPreflight(StubConnectionRegistry::allScanProviders()->providers()),
            TaskFirstScanGateFactory::over(InMemoryLibraryFirstScans::none()),
            TitleTagPolicyFixture::unprotected(),
            new \App\Tasks\Execution\WorkerMemoryLimit(self::createStub(\App\Core\Logging\LoggerInterface::class), new \App\Core\Diagnostics\HostResources('', '')),
            new \App\Core\Database\Changes\SharedCountRefresher(new \Tests\Support\Database\KeptSharedCounts(), []),
        );
        self::assertSame(1, $runner->run(['run.php', ...$arguments]));
        $echoes = [];
        foreach ($logger->entries as $entry) {
            if ($entry['level'] === LogLevel::Echo) {
                array_push($echoes, ...(is_array($entry['message']) ? $entry['message'] : [$entry['message']]));
            }
        }
        self::assertStringContainsString($message, implode(' ', $echoes));
        self::assertNotEmpty($logger->messagesAt(LogLevel::Warning));
    }
}
