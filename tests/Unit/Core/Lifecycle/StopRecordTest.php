<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Lifecycle;

use App\Core\Lifecycle\StopRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Unit\Deployment\ContainerEntrypointRefusalTest;

/**
 * The stop record is a contract with the two supervisor scripts, so the file name and the
 * timestamp shape they write are pinned here against the scripts themselves.
 */
final class StopRecordTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path = '';

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('stop-record') . '/' . StopRecord::FILE_NAME;
    }

    public function testTheTimeTheShellSupervisorWritesIsRead(): void
    {
        file_put_contents($this->path, "2026-10-11T14:03:09Z\n");

        self::assertSame(gmmktime(14, 3, 9, 10, 11, 2026), new StopRecord($this->path)->requestedAt());
    }

    public function testTheTimeTheWindowsSupervisorWritesIsRead(): void
    {
        file_put_contents($this->path, "2026-10-11T14:03:09Z\r\n");

        self::assertSame(gmmktime(14, 3, 9, 10, 11, 2026), new StopRecord($this->path)->requestedAt());
    }

    public function testNoRecordAndAnUnreadableRecordAreNoStop(): void
    {
        self::assertNull(new StopRecord($this->path)->requestedAt());

        file_put_contents($this->path, "yesterday\n");
        self::assertNull(new StopRecord($this->path)->requestedAt());
    }

    /** run-app.sh writes the record on a stop signal and on a power intent, each before it stops the server. */
    public function testTheShellSupervisorWritesTheRecordBeforeEachRequestedStop(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 4) . '/deploy/run-app.sh');

        self::assertStringContainsString('STOP_RECORD="$RUNTIME_DIR/' . StopRecord::FILE_NAME . '"', $script);
        self::assertStringContainsString("date -u '+%Y-%m-%dT%H:%M:%SZ' > \"\$STOP_RECORD\"", $script);
        self::assertMatchesRegularExpression('/on_stop_signal\(\) \{\n    record_stop\n/', $script);
        self::assertMatchesRegularExpression('/intent="\$\(read_and_clear_intent\)"\n\s+record_stop\n\s+log "intent \'\$intent\' received; stopping server/', $script);
    }

    /**
     * run-app.sh writes the stop's time with no process of its own. systemd's control-group kill
     * sends SIGTERM to every process of the service, a process the supervisor starts while it does
     * so included, and a `date` ended that way left the record empty, so on lab guest 1634 every
     * run a package update stopped read as a crash. Here no `date` can be found, as one that was
     * ended writes nothing either.
     */
    public function testTheShellSupervisorWritesTheTimeWithoutStartingAProcess(): void
    {
        $before = time();
        $this->runShellFunction('record_stop', 'STOP_RECORD="$1"; record_stop', ContainerEntrypointRefusalTest::posixPath($this->path));
        $after = time();

        $at = new StopRecord($this->path)->requestedAt();
        self::assertNotNull($at, 'The record is empty or unreadable: ' . (string) @file_get_contents($this->path));
        self::assertGreaterThanOrEqual($before, $at);
        self::assertLessThanOrEqual($after, $at);
    }

    /** @return iterable<string, array{int}> */
    public static function seconds(): iterable
    {
        yield 'the epoch' => [0];
        yield 'a leap day' => [951_782_400];
        yield 'the last second of a leap year' => [1_735_689_599];
        yield 'the end of February in a year that is no leap year' => [4_107_542_399];
        yield 'a stop on guest 1634' => [1_797_851_727];
    }

    /** The UTC time run-app.sh works out from a Unix time is the one PHP writes for it. */
    #[DataProvider('seconds')]
    public function testTheShellSupervisorWritesTheUtcTimeOfASecond(int $second): void
    {
        $written = $this->runShellFunction('utc_stamp', 'utc_stamp "$1" stamp; printf "%s" "$stamp"', (string) $second);

        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $second), $written);
    }

    /** Runs one function of run-app.sh under bash with no PATH, with the command given and its one argument, and returns its output. */
    private function runShellFunction(string $function, string $command, string $argument): string
    {
        $bash = ContainerEntrypointRefusalTest::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run deploy/run-app.sh with.');
        }
        $script = (string) file_get_contents(dirname(__DIR__, 4) . '/deploy/run-app.sh');
        self::assertSame(1, preg_match('/^' . $function . '\(\) \{\n.*?^\}\n/ms', $script, $match), "run-app.sh has no function {$function}.");
        $functions = preg_match_all('/^(utc_stamp|record_stop)\(\) \{\n.*?^\}\n/ms', $script, $all) > 0 ? implode('', $all[0]) : $match[0];
        $process = new Process([$bash, '-c', $functions . 'PATH=/nowhere; ' . $command, 'bash', $argument]);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return $process->getOutput();
    }

    /** run-app.ps1 writes it on a power intent, before the stop ends the task workers. */
    public function testTheWindowsSupervisorWritesTheRecordOnAPowerIntent(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 4) . '/deploy/run-app.ps1');

        self::assertStringContainsString("\$stopRecordFile = Join-Path \$runtimeDir '" . StopRecord::FILE_NAME . "'", $script);
        self::assertMatchesRegularExpression(
            '/Write-Log "intent \'\$intent\' received"\n(?:\s+#.*\n)*\s+try \{\n\s+Set-Content -LiteralPath \$stopRecordFile -Value \(\[DateTime\]::UtcNow\.ToString\("yyyy-MM-dd\'T\'HH:mm:ss\'Z\'", \[Globalization\.CultureInfo\]::InvariantCulture\)\) -Encoding ASCII/',
            $script,
        );
    }
}
