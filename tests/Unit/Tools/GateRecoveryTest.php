<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Gate\LandsInARepository;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/** What a landing leaves when it is stopped, killed, or meets files in its way. */
final class GateRecoveryTest extends TestCase
{
    use LandsInARepository;

    public function testAStrayFileOrEditInTheCheckoutNeitherBlocksNorIsLost(): void
    {
        $this->branch('a', ['src/New.php' => "<?php // landed\n", 'src/A.php' => "<?php // landed\n"]);
        $repo = $this->root . '/repo';
        file_put_contents($repo . '/src/New.php', 'a stray draft');
        file_put_contents($repo . '/src/A.php', 'an edit');
        file_put_contents($repo . '/elsewhere.txt', 'untouched');

        $result = $this->land('a', '--no-verify');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertSame("<?php // landed\n", file_get_contents($repo . '/src/New.php'));
        self::assertSame("<?php // landed\n", file_get_contents($repo . '/src/A.php'));
        self::assertSame('untouched', file_get_contents($repo . '/elsewhere.txt'));
        self::assertSame('?? elsewhere.txt', trim($this->git('status', '--porcelain')));
        $stray = \GateFile::tail($this->state('stray.jsonl'), 1)[0];
        self::assertIsString($stray['folder']);
        self::assertSame('a stray draft', file_get_contents($stray['folder'] . '/src/New.php'));
        self::assertSame('an edit', file_get_contents($stray['folder'] . '/src/A.php'));
    }

    /**
     * The checkout is looked for when the landing moves the branch, so one that held another
     * branch when the landing started, and the target again when it landed, is brought along.
     */
    public function testACheckoutThatTookTheTargetBackDuringTheLandingIsBroughtAlong(): void
    {
        $this->branch('a', ['src/New.php' => "<?php // landed\n"]);
        $this->git('branch', 'master');
        $this->git('checkout', '-q', 'master');
        $repository = \GateRepository::of($this->root . '/repo');
        $this->git('checkout', '-q', 'develop');
        $from = $this->head();

        \GateLanding::move($repository, $from, trim($this->git('rev-parse', 'a')), 'test');

        self::assertSame("<?php // landed\n", @file_get_contents($this->root . '/repo/src/New.php'));
        self::assertSame('', trim($this->git('status', '--porcelain')));
    }

    public function testAStoppedLandingLeavesNothingAndTheNextOneLands(): void
    {
        $head = $this->head();
        $this->branch('slow', ['tests/Unit/TwoTest.php' => "<?php // SLEEPS\n"]);
        $this->branch('next', ['src/A.php' => "<?php // next\n"]);
        $slow = $this->start('slow', '--no-verify');
        $this->waitFor($this->root . '/asleep');
        $next = $this->start('next', '--no-verify');
        $until = microtime(true) + 300;
        while (count(\GateQueue::live($this->state('queue'))) < 2 && microtime(true) < $until) {
            usleep(20_000);
        }

        $status = $this->gate('status')['out'];
        self::assertStringContainsString('Landing  slow', $status);
        $before = $this->written();
        $at = \GateFile::read($this->state(\GateLanding::RUN))['phase_at'] ?? null;
        $until = microtime(true) + 300;
        while ((\GateFile::read($this->state(\GateLanding::RUN))['phase_at'] ?? $at) === $at) {
            self::assertLessThan($until, microtime(true), 'the landing says nothing of itself');
            usleep(20_000);
        }
        self::assertSame($before, $this->written(), 'a landing at work writes nothing into the folder a watcher of the Git directory sees');
        self::assertStringContainsString('1. next', $status);
        self::assertStringContainsString('Stopped the landing of slow', $this->gateIn('slow', 'stop')['out']);
        self::assertSame(0, proc_close($next), (string) file_get_contents($this->root . '/next.out'));
        self::assertNotSame(0, proc_close($slow));

        self::assertSame($head, trim($this->git('rev-parse', 'develop^1')));
        self::assertSame([], \GateQueue::live($this->state('queue')));
        self::assertSame(['stopped', 'landed'], array_column(\GateFile::tail($this->state('history.jsonl'), 5), 'result'));
    }

    /** @return array<string,int|false> when each file of the gate's folder was written */
    private function written(): array
    {
        clearstatcache();
        $written = [];
        foreach (glob(dirname($this->state('run.json')) . '/*.*') ?: [] as $path) {
            $written[basename($path)] = filemtime($path);
        }

        return $written;
    }

    public function testAStopLeavesWhatTheNextLandingDoesAlone(): void
    {
        $next = ['branch' => 'next', 'pid' => 0, 'started_at' => time(), 'phase' => 'preparing', 'tip' => ''];
        $landing = ['from' => $this->head(), 'to' => $this->head()];
        $process = $this->startCommand('stopped', [PHP_BINARY, '-n', '-r', 'sleep(600);']);
        \GateFile::write($this->state(\GateLanding::RUN), ['pid' => proc_get_status($process)['pid']] + $next);
        \GateFile::write($this->state('landing.json'), $landing);
        $turn = fopen($this->state('queue') . '/turn.lock', 'ce');
        self::assertIsResource($turn);
        flock($turn, LOCK_EX);

        $result = $this->gate('stop', 'next');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertNotSame(0, proc_close($process));
        self::assertSame($landing, \GateFile::read($this->state('landing.json')));
        self::assertSame('next', \GateFile::read($this->state(\GateLanding::RUN))['branch'] ?? null);
        self::assertStringContainsString('Landing  none', $this->gate('status')['out']);
        self::assertStringContainsString('Nothing is landing', $this->gate('stop')['out']);
        self::assertSame(['stopped'], array_column(\GateFile::tail($this->state('history.jsonl'), 5), 'result'));
        flock($turn, LOCK_UN);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function othersStops(): iterable
    {
        yield 'the worktree of a branch that waits' => ['next', ['`php tools/gate.php stop next` takes it out of the line']];
        yield 'a worktree with no landing' => ['idle', []];
        yield 'the checkout of develop' => ['repo', []];
        yield 'a worktree on no branch' => ['detached', []];
    }

    /** @param list<string> $also */
    #[DataProvider('othersStops')]
    public function testAStopWithoutABranchLeavesAnotherWorktreesLandingAtWork(string $from, array $also): void
    {
        $this->branch('slow', ['tests/Unit/TwoTest.php' => "<?php // SLEEPS\n"]);
        $this->branch('next', ['src/A.php' => "<?php // next\n"]);
        $this->branch('idle', ['src/B.php' => "<?php\n"]);
        $this->git('worktree', 'add', '-q', '--detach', $this->root . '/detached', 'slow');
        $slow = $this->start('slow', '--no-verify');
        $this->waitFor($this->root . '/asleep');
        $next = $this->start('next', '--no-verify');
        $this->waitForTickets('queue', 2);

        $result = $this->gateIn($from, 'stop');

        self::assertSame(2, $result['exit'], $result['out']);
        foreach (["the landing at work is slow's", $this->root . '/slow', '`php tools/gate.php stop slow` ends it', ...$also] as $text) {
            self::assertStringContainsString($text, $result['out']);
        }
        self::assertSame($also !== [], str_contains($result['out'], 'takes it out of the line'));
        self::assertCount(2, \GateQueue::live($this->state('queue')));
        touch($this->root . '/wake');
        self::assertSame(0, proc_close($slow), (string) file_get_contents($this->root . '/slow.out'));
        self::assertSame(0, proc_close($next), (string) file_get_contents($this->root . '/next.out'));
        self::assertSame(['landed', 'landed'], array_column(\GateFile::tail($this->state('history.jsonl'), 5), 'result'));
    }

    public function testAStopThatNamesABranchEndsTheLandingOfAnotherWorktree(): void
    {
        $head = $this->head();
        $this->branch('slow', ['tests/Unit/TwoTest.php' => "<?php // SLEEPS\n"]);
        $this->branch('next', ['src/A.php' => "<?php // next\n"]);
        $slow = $this->start('slow', '--no-verify');
        $this->waitFor($this->root . '/asleep');
        $next = $this->start('next', '--no-verify');
        $this->waitForTickets('queue', 2);

        self::assertStringContainsString('Took next out of the line', $this->gateIn('slow', 'stop', 'next')['out']);
        self::assertStringContainsString('Stopped the landing of slow', $this->gateIn('next', 'stop', 'slow')['out']);

        self::assertNotSame(0, proc_close($next));
        self::assertNotSame(0, proc_close($slow));
        self::assertSame($head, $this->head());
        self::assertSame(['stopped'], array_column(\GateFile::tail($this->state('history.jsonl'), 5), 'result'));
    }

    public function testALandingKilledAfterItMovedMasterIsFinishedByTheNext(): void
    {
        $head = $this->head();
        $this->branch('a', ['src/New.php' => "<?php\n", 'src/A.php' => "<?php // a\n"]);
        $repository = \GateRepository::of($this->root . '/repo');
        $merge = \GateLanding::merge($repository, $head, trim($this->git('rev-parse', 'a')), 'Merge a', false)['commit'];
        $this->git('update-ref', 'refs/heads/develop', $merge);
        \GateFile::write($this->state('landing.json'), ['from' => $head, 'to' => $merge]);
        touch($this->root . '/repo/.git/refs/heads/develop.lock');

        $this->branch('b', ['src/B.php' => "<?php\n"], $merge);
        $result = $this->land('b', '--no-verify');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertFileExists($this->root . '/repo/src/New.php');
        self::assertFileExists($this->root . '/repo/src/B.php');
        self::assertSame('', trim($this->git('status', '--porcelain')));
    }
}
