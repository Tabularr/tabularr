<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The install checks wait for the app the way it starts: through a database update, which it answers
 * with 503 while `/migration-status` says the update is running, and through a restarted container's
 * start, which on an emulated arm64 guest took 21.4 seconds.
 *
 * Each case runs the scripts' own functions, cut out of `deploy/linux/verify-install.sh`,
 * `deploy/macos/verify-agent.sh`, and `deploy/windows/installer/verify-install.ps1`, with the
 * requests and the clock replaced: an answer comes from a list by the second it is asked at, and a
 * wait moves the clock on without waiting.
 */
final class VerifyInstallWaitsForTheAppTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The seconds the shell runs wait for an update, in place of the scripts' 600. */
    private const int SHELL_UPDATE_WAIT = 120;

    private string $dir = '';

    /**
     * What the app answers from each second on, what `/migration-status` says, the seconds T3 waits,
     * and whether it then has an answer.
     *
     * @return iterable<string, array{array<int, string>, string, bool}>
     */
    public static function starts(): iterable
    {
        yield 'it answers at once' => [[0 => '302'], 'idle', true];
        yield 'it answers after 30 seconds' => [[0 => '000', 30 => '302'], 'idle', true];
        yield 'it never answers' => [[0 => '000'], 'idle', false];
        yield 'it updates its database for 90 seconds' => [[0 => '503', 90 => '302'], 'running', true];
        yield 'its update never ends' => [[0 => '503'], 'running', false];
        yield 'its update failed' => [[0 => '503', 90 => '302'], 'failed', false];
    }

    /** @param array<int, string> $answers */
    #[DataProvider('starts')]
    public function testTheLinuxCheckWaitsOutADatabaseUpdate(array $answers, string $state, bool $answered): void
    {
        $run = $this->runShell('deploy/linux/verify-install.sh', $answers, $state, 'code="$(http_status 7676 40)"; echo "answer=$code"');

        $this->assertWaited($run, $answers, $state, $answered, 40, self::SHELL_UPDATE_WAIT);
    }

    /** @param array<int, string> $answers */
    #[DataProvider('starts')]
    public function testTheMacCheckWaitsOutADatabaseUpdate(array $answers, string $state, bool $answered): void
    {
        $run = $this->runShell('deploy/macos/verify-agent.sh', $answers, $state, 'code="$(http_status 7676 60)"; echo "answer=$code"', 60);

        $this->assertWaited($run, $answers, $state, $answered, 60, self::SHELL_UPDATE_WAIT);
    }

    /** @param array<int, string> $answers */
    #[DataProvider('starts')]
    public function testTheWindowsCheckWaitsOutADatabaseUpdate(array $answers, string $state, bool $answered): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('verify-install.ps1 runs under Windows PowerShell.');
        }
        $this->dir = $this->createTemporaryDirectory('verify-wait');
        $script    = $this->read('deploy/windows/installer/verify-install.ps1');
        $start     = strpos($script, "\nfunction Get-HttpStatus");
        $end       = strpos($script, "\n# As in startup-issue.ps1");
        self::assertIsInt($start, 'verify-install.ps1 no longer reads one answer with Get-HttpStatus.');
        self::assertIsInt($end);
        // Each answer is added with a comma in front, because PowerShell unrolls an array of one array.
        $list = implode('; ', array_map(static fn(int $at, string $code): string => "\$script:answers += ,@({$at}, {$code})", array_keys($answers), $answers));
        file_put_contents($this->dir . '/probe.ps1', implode("\n", [
            '$ErrorActionPreference = "Stop"',
            '$Port = 7676',
            '$script:now = [datetime]::new(2026, 12, 21)',
            '$script:begin = $script:now',
            '$script:answers = @()',
            $list,
            'function Get-Date { return $script:now }',
            'function Start-Sleep([int] $Seconds) { $script:now = $script:now.AddSeconds($Seconds) }',
            substr($script, $start, $end - $start),
            // The stand-ins replace the two requests after the real functions, as the shell stand-ins do.
            'function Get-HttpStatus([string] $Uri) {',
            '    $second = ($script:now - $script:begin).TotalSeconds',
            '    $code = 0',
            '    foreach ($answer in $script:answers) { if ($second -ge $answer[0]) { $code = $answer[1] } }',
            '    Add-Content -LiteralPath (Join-Path $PSScriptRoot "asked.log") -Value $second',
            '    return $code',
            '}',
            'function Get-MigrationState { return "' . $state . '" }',
            '$code = Wait-Http',
            'if ($code -ge 200 -and $code -lt 400) { Write-Host "answer=$code" } else { Write-Host "answer=" }',
            'Write-Host "waited=$(($script:now - $script:begin).TotalSeconds)"',
        ]));
        $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $this->dir . '/probe.ps1']);
        $process->setTimeout(120);
        $process->run();

        $this->assertWaited(['passed' => $process->getExitCode() === 0, 'text' => $process->getOutput() . $process->getErrorOutput()], $answers, $state, $answered, 60, 600);
    }

    /** Every shape waits ten minutes for a database update before T3 fails. */
    public function testEveryShapeWaitsTenMinutesForAnUpdate(): void
    {
        foreach (['deploy/linux/verify-install.sh', 'deploy/macos/verify-agent.sh'] as $script) {
            self::assertSame(1, preg_match('/^UPDATE_WAIT=600$/m', $this->read($script)), "{$script} waits another time for an update.");
        }
        self::assertStringContainsString('function Wait-Http([int] $timeoutSeconds = 60, [int] $updateSeconds = 600)', $this->read('deploy/windows/installer/verify-install.ps1'));
    }

    /**
     * T9 starts the container again after the shutdown intent and then waits for the app up to 60
     * seconds, as T3 waits for a first start, rather than asking once after 15 seconds.
     */
    public function testT9WaitsUpTo60SecondsForARestartedContainer(): void
    {
        $script = $this->read('deploy/linux/verify-install.sh');
        $start  = strpos($script, "\nif row T9; then");
        $end    = strpos($script, "\n# T10, the graceful stop budget.");
        self::assertIsInt($start);
        self::assertIsInt($end);
        // The container is down from the shutdown intent at second 0 until 21.4 seconds after the
        // restart, which comes after the row's two waits of 20 seconds.
        $run = $this->runShell('deploy/linux/verify-install.sh', [0 => '000', 62 => '302'], 'idle', implode("\n", [
            'SHAPE=docker CONTAINER=tabularr',
            'row() { true; }',
            'runtime() { echo true; }',
            'exec_as_app() { true; }',
            'app_port() { echo 7676; }',
            'pass() { echo "PASS  $*"; }',
            'fail() { echo "FAIL  $*"; }',
            substr($script, $start, $end - $start),
        ]));

        self::assertStringContainsString('PASS  shutdown intent: the app stopped serving and stayed down for 40s', $run['text']);
        self::assertStringContainsString('PASS  shutdown intent: an explicit start brings it back', $run['text']);
        self::assertStringNotContainsString('FAIL', $run['text']);
    }

    /**
     * @param array{passed: bool, text: string} $run
     * @param array<int, string>                $answers
     * @param int                               $update  The seconds an update is waited for in this run.
     */
    private function assertWaited(array $run, array $answers, string $state, bool $answered, int $deadline, int $update): void
    {
        self::assertTrue($run['passed'], $run['text']);
        self::assertSame(1, preg_match('/answer=(\d*)/', $run['text'], $answer), $run['text']);
        self::assertSame(1, preg_match('/waited=(\d+)/', $run['text'], $waited), $run['text']);
        self::assertSame($answered, ($answer[1] ?? '') !== '', $run['text']);
        $last = (int) ($waited[1] ?? 0);
        if (!$answered && $state === 'running') {
            // An update is waited for up to its own limit, and then the row fails.
            self::assertGreaterThanOrEqual($update, $last, 'An update was given up before its limit: ' . $run['text']);
            self::assertLessThan($update + 10, $last);
        } elseif (!$answered) {
            // Without an update, the row ends at its own time limit, as before.
            self::assertLessThanOrEqual($deadline + 2, $last, 'A start that never answered was waited for past the row\'s limit: ' . $run['text']);
        } else {
            self::assertLessThanOrEqual(max([0, ...array_keys($answers)]) + 2, $last, $run['text']);
        }
    }

    /**
     * Runs a script's waits under bash, with curl and sleep replaced, and `$body` after them.
     *
     * @param array<int, string> $answers
     * @return array{passed: bool, text: string}
     */
    private function runShell(string $relative, array $answers, string $state, string $body, int $deadline = 40): array
    {
        $bash = self::bash();
        if ($bash === null) {
            self::markTestSkipped('No bash on this host to run the install checks with.');
        }
        $this->dir = $this->createTemporaryDirectory('verify-wait');
        $script    = $this->read($relative);
        $functions = [];
        foreach (['UPDATE_WAIT', 'database_updating', 'http_status', 'app_responds'] as $name) {
            $found = preg_match('/^' . $name . '(?:=[^\n]*|\(\) \{.*?\n\}|\(\) \{[^\n]*\})$/sm', $script, $match);
            if ($found === 1) {
                $functions[] = $match[0];
            }
        }
        $clock = str_replace('\\', '/', $this->dir) . '/clock';
        file_put_contents($clock, '0');
        $table = implode(' ', array_map(static fn(int $at, string $code): string => "{$at}:{$code}", array_keys($answers), $answers));
        file_put_contents($this->dir . '/probe.sh', implode("\n", [
            'set -u',
            'CLOCK=' . escapeshellarg($clock),
            'ANSWERS=' . escapeshellarg($table),
            'STATE=' . escapeshellarg($state),
            ...$functions,
            // Each wait of the shell runs a few programs, which take a while under Git for Windows, so
            // a shorter limit stands in for ten minutes and testEveryShapeWaitsTenMinutesForAnUpdate reads the real one.
            'UPDATE_WAIT=' . self::SHELL_UPDATE_WAIT,
            // The stand-ins come after the script's functions, so the script's own waits run with them.
            'sleep() { echo $(( $(cat "$CLOCK") + ${1%%.*} )) > "$CLOCK"; }',
            'curl() {',
            '    case "$*" in',
            '    */migration-status*) printf \'{"status":"%s","currentVersion":345,"targetVersion":346}\' "$STATE"; return 0 ;;',
            '    esac',
            '    now=$(cat "$CLOCK"); code=000',
            '    for pair in $ANSWERS; do [ "$now" -ge "${pair%%:*}" ] && code="${pair#*:}"; done',
            '    printf %s "$code"',
            '}',
            $body,
            'echo "waited=$(cat "$CLOCK")"',
        ]));
        $process = new Process([$bash, str_replace('\\', '/', $this->dir) . '/probe.sh']);
        $process->setTimeout(120);
        $process->run();
        self::assertNotSame([], $functions, "{$relative} no longer defines http_status.");

        return ['passed' => $process->getExitCode() === 0, 'text' => $process->getOutput() . $process->getErrorOutput()];
    }

    /** bash, which on Windows is Git for Windows' own, never the WSL launcher in System32. */
    private static function bash(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            foreach (['/bin/bash', '/usr/bin/bash'] as $candidate) {
                if (is_file($candidate)) {
                    return $candidate;
                }
            }

            return null;
        }
        $git = new Process(['git', '--exec-path']);
        $git->run();
        $candidate = dirname(trim($git->getOutput()), 3) . '/bin/bash.exe';

        return is_file($candidate) ? $candidate : null;
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
