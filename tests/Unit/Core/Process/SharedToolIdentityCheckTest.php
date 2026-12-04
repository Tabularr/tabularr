<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Logging\LoggerInterface;
use App\Core\Process\ExternalTool;
use App\Core\Process\SharedToolIdentityCheck;
use App\Core\Process\ToolIdentityCheck;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Kernel\Definitions\CoreDefinitions;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A program's version banner is asked once for every process of the app, which a newly started web
 * worker paid for all six media tools before its first page. Each check here counts the banners
 * asked rather than timing them, so the machine's load cannot change a verdict.
 */
final class SharedToolIdentityCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory;

    private string $program;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('shared-tool-identity');
        $this->program = $this->directory . '/ffmpeg.exe';
        file_put_contents($this->program, 'a program');
        touch($this->program, 1_700_000_000);
    }

    public function testASecondWorkerTakesThePassTheFirstOneStored(): void
    {
        $banners = $this->banners(null);

        self::assertNull($this->worker($banners)->mismatch(ExternalTool::Ffmpeg, $this->program));
        self::assertNull($this->worker($banners)->mismatch(ExternalTool::Ffmpeg, $this->program));
        self::assertNull($this->worker($banners)->mismatch(ExternalTool::Ffmpeg, $this->program));

        self::assertSame(1, $banners->asked);
    }

    public function testAProgramThatChangedIsAskedAgain(): void
    {
        $banners = $this->banners(null);
        $this->worker($banners)->mismatch(ExternalTool::Ffmpeg, $this->program);

        touch($this->program, 1_700_000_100);
        $this->worker($banners)->mismatch(ExternalTool::Ffmpeg, $this->program);
        file_put_contents($this->program, 'a larger program');
        touch($this->program, 1_700_000_100);
        $this->worker($banners)->mismatch(ExternalTool::Ffmpeg, $this->program);

        self::assertSame(3, $banners->asked);
    }

    public function testEachToolIsAskedForItself(): void
    {
        $banners = $this->banners(null);
        $this->worker($banners)->mismatch(ExternalTool::Ffmpeg, $this->program);
        $this->worker($banners)->mismatch(ExternalTool::Ffprobe, $this->program);

        self::assertSame(2, $banners->asked);
    }

    public function testARefusalIsAskedAgainByTheNextWorker(): void
    {
        $banners = $this->banners('The program at x is not FFmpeg.');

        self::assertSame('The program at x is not FFmpeg.', $this->worker($banners)->mismatch(ExternalTool::Ffmpeg, $this->program));
        self::assertSame('The program at x is not FFmpeg.', $this->worker($banners)->mismatch(ExternalTool::Ffmpeg, $this->program));

        self::assertSame(2, $banners->asked);
    }

    public function testAMissingProgramIsAskedEveryTimeAndNothingIsStored(): void
    {
        $banners = $this->banners('missing');
        $missing = $this->directory . '/absent.exe';

        $this->worker($banners)->mismatch(ExternalTool::Ffmpeg, $missing);
        $this->worker($banners)->mismatch(ExternalTool::Ffmpeg, $missing);

        self::assertSame(2, $banners->asked);
        self::assertFileDoesNotExist($this->store());
    }

    public function testAnUnreadableStoreIsAskedAgainAndWrittenAnew(): void
    {
        mkdir(dirname($this->store()));
        file_put_contents($this->store(), '{broken');
        $banners = $this->banners(null);

        $this->worker($banners)->mismatch(ExternalTool::Ffmpeg, $this->program);
        $this->worker($banners)->mismatch(ExternalTool::Ffmpeg, $this->program);

        self::assertSame(1, $banners->asked);
    }

    public function testTheStoreKeepsOneVerdictPerToolAndPath(): void
    {
        $banners = $this->banners(null);
        $this->worker($banners)->mismatch(ExternalTool::Ffmpeg, $this->program);
        touch($this->program, 1_700_000_200);
        $this->worker($banners)->mismatch(ExternalTool::Ffmpeg, $this->program);

        $stored = json_decode((string) file_get_contents($this->store()), true);

        self::assertIsArray($stored);
        $key = SharedToolIdentityCheck::key(ExternalTool::Ffmpeg, $this->program);
        self::assertNotNull($key);
        self::assertSame([$key => true], $stored['passed'] ?? null);
    }

    /** The app's own wiring shares the verdicts, so a check the definitions leave out fails here. */
    public function testTheAppAsksThroughTheSharedCheck(): void
    {
        $definition = CoreDefinitions::definitions()[ToolIdentityCheck::class] ?? null;
        self::assertInstanceOf(\Closure::class, $definition);

        $check = $definition(self::createStub(MonotonicClock::class), $this->results());

        self::assertInstanceOf(SharedToolIdentityCheck::class, $check);
    }

    private function store(): string
    {
        return $this->directory . '/runtime/' . SharedToolIdentityCheck::FILE_NAME;
    }

    /** A worker's check, which reads and writes the one store every worker shares. */
    private function worker(ToolIdentityCheck $banners): SharedToolIdentityCheck
    {
        return new SharedToolIdentityCheck($banners, $this->store(), $this->results());
    }

    private function results(): ResultHandler
    {
        return new ResultHandler(self::createStub(LoggerInterface::class));
    }

    /** @return ToolIdentityCheck&object{asked: int} */
    private function banners(?string $answer): ToolIdentityCheck
    {
        return new class ($answer) implements ToolIdentityCheck {
            public int $asked = 0;

            public function __construct(private readonly ?string $answer) {}

            public function mismatch(ExternalTool $tool, string $path): ?string
            {
                $this->asked++;

                return $this->answer;
            }
        };
    }
}
