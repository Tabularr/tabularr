<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Config;
use App\Core\Diagnostics\AppMemoryProbe;
use App\Core\Diagnostics\AppProcessTableCache;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Diagnostics\HostResources;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\WindowsProcessTable;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Utils\ByteFormatter;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Process\NoNativeWindowsProcesses;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The layout never takes the memory reading itself, and the chip's own request never asks
 * for another one.
 *
 * Taking the reading has no free source on Windows, where it reads the process table through
 * kernel32, or spawns PowerShell for it when FFI is off, which took 1,450 ms inside the
 * installed app. The tests here take the PowerShell path, so the reader counts each reading. A
 * layout that takes it puts that in front of every navigation, and a swapped-in chip that
 * still carries `hx-trigger="load"` asks for it again on arrival, forever.
 */
final class MemSummaryDeferredReadingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** A `/proc` root that resolves to nothing, so the probe takes the Windows branch. */
    private string $absentProcRoot = '';

    private string $tableCacheFile = '';

    #[Override]
    protected function setUp(): void
    {
        $scratch = $this->createTemporaryDirectory('mem-summary-deferred');
        $this->absentProcRoot = $scratch . '/no-such-proc';
        $this->tableCacheFile = $scratch . '/process-table.json';
    }

    /**
     * A probe on a host whose only reading costs a process-table call, with a cold memo and
     * a cold file.
     */
    private function coldWindowsProbe(CommandOutputReader $reader): AppMemoryProbe
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn('/srv/app');

        return new AppMemoryProbe(
            new ProcessMemoryReader($this->absentProcRoot),
            $config,
            new SettableMonotonicClock(),
            new WindowsProcessTable($reader, HostPlatform::Windows, new NoNativeWindowsProcesses()),
            new HostResources($this->absentProcRoot, $this->absentProcRoot),
            new AppProcessTableCache($this->tableCacheFile),
            new \App\Core\Utils\ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)),
            self::createStub(\App\Core\Diagnostics\TaskWorkerRuns::class),
        );
    }

    private function renderLayout(AppMemoryProbe $probe): string
    {
        $projectRoot = dirname(__DIR__, 4);
        $previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $projectRoot . '/web';

        try {
            $renderer = new CheckedViewRenderer($projectRoot . '/src/Web/Views');

            return $renderer->render('layout.php', [
                'activeNav'       => 'general',
                'appMemoryProbe'  => $probe,
                'byteFormatter'   => new ByteFormatter(),
                'contentHtml'     => '',
                'csrfToken'       => 'test-token',
                'pageTitle'       => 'Memory chip deferred reading test',
                'theme'           => 'dark',
            ]);
        } finally {
            if ($previousDocumentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $previousDocumentRoot;
            }
        }
    }

    public function testAColdReadingIsLeftToTheChipRatherThanTakenDuringTheRender(): void
    {
        $reader = new CountingProcessTableReader('[]');

        $html = $this->renderLayout($this->coldWindowsProbe($reader));

        self::assertSame(0, $reader->calls, 'the render must not enumerate the process table');
        self::assertStringContainsString('hx-get="/partials/mem-summary"', $html);
        self::assertMatchesRegularExpression('/id="mem-summary"[^>]*data-tooltip="Tabularr memory"/', $html);
    }

    /** A reading already inside the memo window is free, so there is nothing to fetch. */
    public function testAWarmReadingIsRenderedWithNoFollowUpRequest(): void
    {
        $reader = new CountingProcessTableReader((string) json_encode([[
            'ProcessId'      => getmypid(),
            'Name'           => 'frankenphp.exe',
            'WorkingSetSize' => 300 * 1024 * 1024,
            'CommandLine'    => 'frankenphp.exe run',
        ]]));
        $probe = $this->coldWindowsProbe($reader);
        $probe->snapshot();

        $html = $this->renderLayout($probe);

        self::assertSame(1, $reader->calls, 'the render must reuse the reading it was given');
        self::assertStringNotContainsString('hx-get="/partials/mem-summary"', $html);
        self::assertStringContainsString('300 MB', $html);
    }

    /**
     * The chip that arrives from `/partials/mem-summary` carries no trigger of its own. One
     * that did would fire on arrival and ask again on every answer.
     */
    public function testTheFetchedChipCarriesNoRequestOfItsOwn(): void
    {
        $projectRoot = dirname(__DIR__, 4);
        $renderer = new CheckedViewRenderer($projectRoot . '/src/Web/Views');

        $html = $renderer->render('partials/mem-summary.php', [
            'memSummary' => '300 MB',
            'memTitle'   => 'Tabularr memory across 2 processes',
            'memLazy'    => false,
        ]);

        self::assertSame(1, substr_count($html, 'id="mem-summary"'));
        self::assertStringNotContainsString('hx-get', $html);
        self::assertStringNotContainsString('hx-trigger', $html);
        self::assertStringContainsString('300 MB', $html);
    }
}

/** A process-table reader that answers from a fixed string and counts the calls. */
final class CountingProcessTableReader extends CommandOutputReader
{
    public int $calls = 0;

    public function __construct(private readonly string $json) {}

    #[Override]
    public function read(CommandLine $command, array $emptyExitCodes = [], ?float $limitSeconds = null): Result
    {
        $this->calls++;

        return Result::successWithString($this->json);
    }
}
