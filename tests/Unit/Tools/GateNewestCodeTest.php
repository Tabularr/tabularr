<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Tests\Support\Gate\LandsInARepository;
use Tests\Support\ReadsFolders;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/** A landing that waits while another one changes the gate. */
#[ReadsFolders('tools/gate')]
final class GateNewestCodeTest extends TestCase
{
    use LandsInARepository;

    /** A line the changed gate prints, in two of its files, so a mix of two versions shows. */
    private const string MARK = "echo 'the new gate in ', basename(__FILE__), \"\\n\";";

    public function testAWaitingLandingIsLandedByTheGateTheTargetBranchHasOnItsTurn(): void
    {
        $this->commitTheGate();
        $this->branch('gate', [
            'tools/gate/landing.php' => $this->marked('landing.php', "self::repair(\$this->repository);\n        \$this->phase('preparing');"),
            'tools/gate/runner.php' => $this->marked('runner.php', 'while ($this->step())'),
            'tests/Unit/TwoTest.php' => "<?php // SLEEPS 1\n",
        ]);
        $this->branch('next', ['src/A.php' => "<?php // next\n"]);
        $gate = $this->startCommand('gate', $this->installed('land', 'gate', '--message=Merge gate', '--no-verify'));
        $this->waitFor($this->root . '/asleep');
        $next = $this->startCommand('next', $this->installed('land', 'next', '--message=Merge next — with a dash', '--no-verify'));
        $this->waitForTickets('queue', 2);
        touch($this->root . '/wake');

        self::assertSame(0, proc_close($gate), $this->said('gate'));
        self::assertSame(0, proc_close($next), $this->said('next'));

        self::assertStringNotContainsString('the new gate', $this->said('gate'));
        self::assertStringContainsString('another version of the gate', $this->said('next'));
        self::assertStringContainsString('the new gate in landing.php', $this->said('next'));
        self::assertStringContainsString('the new gate in runner.php', $this->said('next'));
        self::assertSame('Merge next — with a dash', trim($this->git('show', '-s', '--format=%s', 'develop')));
        self::assertSame([], \GateQueue::live($this->state('queue')));
        self::assertFileDoesNotExist($this->state(\GateLanding::RUN));
        self::assertSame(['landed', 'landed'], array_column(\GateFile::tail($this->state('history.jsonl'), 5), 'result'));
    }

    public function testALandingAnotherVersionLandsIsShownOnceAndStops(): void
    {
        $this->commitTheGate();
        $head = $this->head();
        $this->branch('slow', ['tests/Unit/TwoTest.php' => "<?php // SLEEPS\n"]);
        $holder = \GateQueue::join($this->state('queue'), ['branch' => 'holder']);
        $holder->wait();
        $slow = $this->startCommand('slow', $this->installed('land', 'slow', '--message=Merge slow', '--no-verify'));
        $this->waitForTickets('queue', 2);
        $this->commit(['tools/gate/README' => 'another version'], 'a change of the gate');
        $changed = $this->head();
        $holder->leave();
        $this->waitFor($this->root . '/asleep');

        $status = $this->gate('status')['out'];
        self::assertStringContainsString('Landing  slow', $status);
        self::assertStringContainsString('Waiting  0', $status);
        self::assertStringContainsString('Stopped the landing of slow', $this->gateIn('slow', 'stop')['out']);
        self::assertNotSame(0, proc_close($slow), $this->said('slow'));
        self::assertSame([], \GateQueue::live($this->state('queue')));
        self::assertFalse(\GateQueue::isHeld($this->state('queue') . '/turn.lock'));
        self::assertFileDoesNotExist($this->state(\GateLanding::RUN));
        self::assertNotSame($head, $changed);
        self::assertSame($changed, $this->head());
    }

    public function testALandingAnotherVersionLandsEndsWithTheProcessThatWaited(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\' || !extension_loaded('ffi')) {
            self::markTestSkipped('Only a Windows job ends what a killed process started.');
        }
        $this->commitTheGate();
        $this->branch('slow', ['tests/Unit/TwoTest.php' => "<?php // SLEEPS
"]);
        $holder = \GateQueue::join($this->state('queue'), ['branch' => 'holder']);
        $holder->wait();
        $slow = $this->startCommand('slow', $this->installed('land', 'slow', '--message=Merge slow', '--no-verify'));
        $this->waitForTickets('queue', 2);
        $this->commit(['tools/gate/README' => 'another version'], 'a change of the gate');
        $head = $this->head();
        $holder->leave();
        $this->waitFor($this->root . '/asleep');
        $ticket = \GateQueue::live($this->state('queue'))[0] ?? [];
        self::assertIsString($ticket['id'] ?? null);
        self::assertSame(\GateFile::read($this->state(\GateLanding::RUN))['pid'], $ticket['pid'] ?? null);
        $pid = (int) substr($ticket['id'], (int) strrpos($ticket['id'], '-') + 1);
        self::assertNotSame($pid, $ticket['pid'] ?? null);

        exec('taskkill /F /PID ' . $pid . ' >NUL 2>&1');
        self::assertNotSame(0, proc_close($slow), $this->said('slow'));

        $until = microtime(true) + 60;
        while (\GateQueue::isHeld($this->state('queue') . '/turn.lock')) {
            self::assertLessThan($until, microtime(true), 'The landing goes on.');
            usleep(20_000);
        }
        $this->branch('next', ['src/A.php' => "<?php // next
"]);
        self::assertSame(0, $this->land('next', '--no-verify')['exit']);
        self::assertSame($head, trim($this->git('rev-parse', 'develop^1')));
        self::assertSame(['ended', 'landed'], array_column(\GateFile::tail($this->state('history.jsonl'), 5), 'result'));
    }

    public function testABranchIsRefusedWhenTheNewGateTakesNoLandingOver(): void
    {
        $this->commitTheGate();
        $this->branch('next', ['src/A.php' => "<?php // next\n"]);
        $holder = \GateQueue::join($this->state('queue'), ['branch' => 'holder']);
        $holder->wait();
        $next = $this->startCommand('next', $this->installed('land', 'next', '--message=Merge next', '--no-verify'));
        $this->waitForTickets('queue', 2);
        $this->commit(['tools/gate/commands.php' => str_replace("'turn' => self::turn(", "'other' => self::turn(", $this->code('commands.php'))], 'an older gate');
        $head = $this->head();
        $holder->leave();

        self::assertSame(3, proc_close($next), $this->said('next'));
        self::assertStringContainsString('Submit the branch again', $this->said('next'));
        self::assertSame(['failed'], array_column(\GateFile::tail($this->state('history.jsonl'), 5), 'result'));
        self::assertSame($head, $this->head());
        self::assertSame([], \GateQueue::live($this->state('queue')));
    }

    /** Gives develop the gate of this checkout, which a command then runs unpacked. */
    private function commitTheGate(): void
    {
        $gate = dirname(__DIR__, 3) . '/tools/gate';
        $files = ['tools/gate.php' => (string) file_get_contents($gate . '.php')];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($gate, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = str_replace('\\', '/', $file instanceof \SplFileInfo ? $file->getPathname() : '');
            $files['tools/gate' . substr($path, strlen($gate))] = (string) file_get_contents($path);
        }
        $this->commit($files, 'the gate');
    }

    private function code(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/tools/gate/' . $name);
    }

    private function marked(string $name, string $before): string
    {
        $code = $this->code($name);
        self::assertSame(1, substr_count($code, $before), $name);

        return str_replace($before, self::MARK . $before, $code);
    }

    /** @return list<string> */
    private function installed(string ...$args): array
    {
        return [PHP_BINARY, '-d', 'xdebug.mode=off', $this->root . '/repo/tools/gate.php', '--repo=' . $this->root . '/repo', ...array_values($args)];
    }

    private function said(string $name): string
    {
        return file_get_contents($this->root . '/' . $name . '.out') . "\n" . file_get_contents($this->root . '/' . $name . '.err');
    }
}
