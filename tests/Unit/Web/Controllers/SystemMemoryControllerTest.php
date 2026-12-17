<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Diagnostics\AllocatorTrimmer;
use App\Core\Diagnostics\AppMemoryProbe;
use App\Core\Diagnostics\AppProcessTableCache;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Diagnostics\HostResources;
use App\Core\Diagnostics\MemoryCompositionProbe;
use App\Core\Diagnostics\MemoryReclaimer;
use App\Core\Diagnostics\OpcacheStatusSource;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\RunnerReleaseRequest;
use App\Core\Diagnostics\SqliteMemoryReleaser;
use App\Core\Diagnostics\SqlitePageCacheReporter;
use App\Core\Diagnostics\WindowsProcessTable;
use App\Core\Logging\ConsoleSink;
use App\Core\Logging\LogClock;
use App\Core\Logging\Logger;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\TaskLogCapture;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\SystemMonotonicClock;
use App\Web\Controllers\SystemMemoryController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

/**
 * The topbar memory widget's partials, and the JSON snapshot and release behind its button,
 * served by {@see SystemMemoryController}.
 */
#[AllowMockObjectsWithoutExpectations]
final class SystemMemoryControllerTest extends TestCase
{
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    private SystemMemoryController $controller;
    /** @var MockObject&Config */
    private Config $config;

    /** @var list<array{template: string, data: array<string, mixed>}> */
    private array $rendered = [];

    private string $runnerRequestPath = '';

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->runnerRequestPath = $this->createTemporaryDirectory('runner-release') . '/' . RunnerReleaseRequest::FILE_NAME;

        $this->rebuildController();
    }

    /** Build the controller again, for the tests that set an expectation on the config first. */
    private function rebuildController(string $procRoot = '', bool $released = false, ?bool $trimmed = null): void
    {
        $viewRenderer = self::createStub(ViewRenderer::class);
        $viewRenderer->method('render')->willReturnCallback(
            function (string $template, array $data = []): string {
                /** @var array<string, mixed> $data */
                $this->rendered[] = ['template' => $template, 'data' => $data];

                return '<!-- ' . $template . ' -->';
            },
        );

        $releaser = self::createStub(SqliteMemoryReleaser::class);
        $releaser->method('releaseCachedMemory')->willReturn($released);
        $trimmer = self::createStub(AllocatorTrimmer::class);
        $trimmer->method('trim')->willReturn($trimmed);
        $this->controller = new SystemMemoryController(
            new AppMemoryProbe(
                new ProcessMemoryReader($procRoot),
                $this->config,
                new SystemMonotonicClock(),
                new WindowsProcessTable(new CommandOutputReader(), HostPlatform::Linux),
                new HostResources('', ''),
                new AppProcessTableCache(
                    sys_get_temp_dir() . '/system-memory-process-table-' . uniqid('', true) . '.json',
                ),
                new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)),
                self::createStub(\App\Core\Diagnostics\TaskWorkerRuns::class),
            ),
            new MemoryCompositionProbe(
                self::createStub(SqlitePageCacheReporter::class),
                self::createStub(OpcacheStatusSource::class),
                new ProcessMemoryReader($procRoot),
            ),
            new MemoryReclaimer(
                $releaser,
                new ProcessMemoryReader($procRoot),
                $trimmer,
            ),
            new RunnerReleaseRequest($this->runnerRequestPath),
            new ByteFormatter(),
            $viewRenderer,
            $this->config,
            $this->silentLogger(),
        );
    }

    /**
     * The breakdown is gated because it is not free. It reads opcache statistics and
     * issues two PRAGMAs on the library connection, on a partial the widget re-fetches
     * every time the panel is opened.
     */
    public function testTheMemoryJsonOmitsTheBreakdownWhileThePreferenceIsOff(): void
    {
        // Expected by name: whether a composition would come back at all depends on
        // whether this machine has a /proc to apportion, so "the answer was null" alone
        // would pass on a box that never consulted the preference.
        $this->config->expects(self::atLeastOnce())
            ->method('settingBool')
            ->with('general.memory_breakdown')
            ->willReturn(false);
        $this->rebuildController();

        $body = $this->decode($this->controller->memoryJson(new Request('GET', '/ui/system/memory')));

        self::assertTrue($body['ok']);
        self::assertNull($body['breakdown']);
    }

    /**
     * `php_arena_bytes` is reported alongside the total and labeled as this process only:
     * it is the figure everything here used to report, and keeping it visible makes the
     * difference between the two self-evident rather than a silent change of meaning.
     */
    public function testTheMemoryJsonSeparatesTheAppTotalFromThisProcessesArena(): void
    {
        $body = $this->decode($this->controller->memoryJson(new Request('GET', '/ui/system/memory')));

        foreach ([
            'total_bytes', 'total', 'metric', 'metric_label', 'metric_caveat',
            'process_count', 'processes', 'php_arena_bytes', 'php_peak_bytes',
            'php_version', 'worker_mode',
        ] as $key) {
            self::assertArrayHasKey($key, $body);
        }
        self::assertSame(PHP_VERSION, $body['php_version']);
        self::assertGreaterThan(0, $body['php_arena_bytes']);
        self::assertIsArray($body['processes']);
        self::assertSame(count($body['processes']), $body['process_count']);
    }

    /**
     * One request reaches one worker, so the caller needs `worker_mode` to know whether
     * the figure is the whole process or a fraction of it.
     */
    public function testTheReleaseEndpointReportsWhatItFreedAndWhoseMemoryThatWas(): void
    {
        $body = $this->decode($this->controller->releaseMemoryJson(new Request('POST', '/ui/system/memory/release')));

        foreach ([
            'ok', 'measured', 'metric', 'before_bytes', 'before', 'after_bytes', 'after',
            'freed_bytes', 'freed', 'php_cycles_collected', 'allocator_trimmed', 'note',
            'worker_mode',
        ] as $key) {
            self::assertArrayHasKey($key, $body);
        }
        self::assertIsBool($body['measured']);
        self::assertIsBool($body['worker_mode']);
    }

    /**
     * The background runner is a process of its own, which the worker serving the button cannot
     * reach into, so the release asks it through the request file it reads at its next look.
     */
    public function testTheReleaseEndpointAsksTheBackgroundRunnerToReleaseToo(): void
    {
        self::assertFileDoesNotExist($this->runnerRequestPath);

        $this->controller->releaseMemoryJson(new Request('POST', '/ui/system/memory/release'));

        self::assertNotNull((new RunnerReleaseRequest($this->runnerRequestPath))->askedAt());
    }

    /**
     * The chip this endpoint answers with must not re-arm its own loading. A `memLazy`
     * chip carries `hx-trigger="load"`, which fires the moment the swap lands and asks
     * again for every answer.
     */
    public function testTheFetchedMemorySummaryDoesNotAskForItselfAgain(): void
    {
        $this->controller->memSummaryPartial(new Request('GET', '/partials/mem-summary'));

        self::assertSame('partials/mem-summary.php', $this->rendered[0]['template']);
        $data = $this->rendered[0]['data'];
        self::assertFalse($data['memLazy']);
        self::assertIsString($data['memSummary']);
        self::assertIsString($data['memTitle']);
        self::assertStringContainsString('Tabularr memory across', $data['memTitle']);
    }

    public function testTheMemoryWidgetPanelDistinguishesTurnedOffFromUnavailableHere(): void
    {
        $this->config->method('settingBool')->willReturnCallback(
            static fn(string $key): bool => $key !== 'general.memory_breakdown' && $key !== 'memory.auto_release_enabled',
        );
        $this->rebuildController();

        $this->controller->memWidgetPanelPartial(new Request('GET', '/partials/mem-widget-panel'));

        self::assertSame('partials/mem-widget-panel.php', $this->rendered[0]['template']);
        $data = $this->rendered[0]['data'];
        // Passed separately so the panel can say "turned off" rather than "on but there is
        // nothing to show", which reads as a setting that did not save.
        self::assertFalse($data['breakdown_on']);
        self::assertNull($data['composition']);
        self::assertSame(PHP_VERSION, $data['php_version']);
        self::assertArrayHasKey('snapshot', $data);
        self::assertArrayHasKey('auto_release_enabled', $data);
    }

    public function testMeasuredBreakdownCarriesComponentsAndMappingDiagnostics(): void
    {
        $root = $this->createTemporaryDirectory('controller-memory');
        mkdir($root . '/self');
        file_put_contents($root . '/self/smaps_rollup', "Pss: 1048576 kB\n");
        file_put_contents(
            $root . '/self/smaps',
            "7f3c00123000-7f3c01123000 r-xp 00000000 08:01 4213326 /usr/bin/php\nSize: 4096 kB\nPss: 1024 kB\n",
        );
        $this->config->method('settingBool')->willReturn(true);
        $this->rebuildController($root);
        $response = $this->controller->memoryJson(new Request('GET', '/ui/system/memory'));
        $payload = $this->decode($response);
        $breakdown = $payload['breakdown'];
        self::assertIsArray($breakdown);
        self::assertIsArray($breakdown['components']);
        $program = array_values(array_filter($breakdown['components'], static fn(mixed $row): bool => is_array($row) && ($row['label'] ?? '') === 'Program + shared libraries'));
        self::assertSame([200, 1073741824, false, [[
            'label' => 'Program + shared libraries',
            'bytes' => 1048576,
            'formatted' => '1.00 MB',
            'kind' => 'measured',
            'percent' => 0.1,
            'note' => 'The FrankenPHP binary and every shared library mapped into the process, counted as this process\'s share of files it may hold in common with others. Tabularr neither allocates this nor can release it; it is the floor a running install sits on.',
        ]], [
            'shared_memory_bytes' => 0,
            'largest' => [['kind' => 'file', 'file' => 'php', 'size' => 16777216, 'pss' => 1048576, 'formatted' => '1.00 MB']],
        ]], [$response->getStatusCode(), $breakdown['process_bytes'], $breakdown['multi_worker'], $program, $breakdown['mappings']]);
        unlink($root . '/self/smaps');
        $this->rebuildController($root);
        $withoutMappings = $this->decode($this->controller->memoryJson(new Request('GET', '/ui/system/memory')))['breakdown'];
        self::assertIsArray($withoutMappings);
        self::assertNull($withoutMappings['mappings']);
    }

    public function testARefusedMemoryReleaseReportsItsExactNoteAndMeasuredFigures(): void
    {
        $root = $this->createTemporaryDirectory('controller-release');
        mkdir($root . '/self');
        file_put_contents($root . '/self/smaps_rollup', "Pss: 1024 kB\n");
        $this->rebuildController($root, false, false);
        $response = $this->controller->releaseMemoryJson(new Request('POST', '/ui/system/memory/release'));
        $payload = $this->decode($response);
        self::assertSame([
            200, false, true, 'pss', 1048576, '1.00 MB', 1048576, '1.00 MB', 0, '0 B', false,
            'SQLite refused PRAGMA shrink_memory, so the page cache is untouched. Any change in the total is ordinary request traffic, not this action.',
        ], [
            $response->getStatusCode(), $payload['ok'], $payload['measured'], $payload['metric'],
            $payload['before_bytes'], $payload['before'], $payload['after_bytes'], $payload['after'],
            $payload['freed_bytes'], $payload['freed'], $payload['allocator_trimmed'], $payload['note'],
        ]);
    }

    public function testAnArenaOnlySnapshotHasNoMeasuredBreakdown(): void
    {
        $this->config->method('settingBool')->willReturn(true);
        $this->rebuildController();
        $response = $this->controller->memoryJson(new Request('GET', '/ui/system/memory'));
        $payload = $this->decode($response);
        self::assertSame([200, true, 'php_arena', null], [
            $response->getStatusCode(), $payload['ok'], $payload['metric'], $payload['breakdown'],
        ]);
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /** Logger is final, so a real one at the Silent threshold with no sinks stands in. */
    private function silentLogger(): Logger
    {
        return new Logger(
            LogThreshold::Silent,
            LogThreshold::Silent,
            new LogClock($this->config),
            'test',
            0,
            new ConsoleSink(RunOptionsFactory::with(['formatting' => false]), false),
            [],
            new TaskLogCapture(),
        );
    }
}
