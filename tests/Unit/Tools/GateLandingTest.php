<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Gate\LandsInARepository;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/** Landings in a real repository, with the real command and stand-ins for PHPUnit and PHPStan. */
final class GateLandingTest extends TestCase
{
    use LandsInARepository;

    public function testALandingSaysWhatItUsedAndWhoseGateRanIt(): void
    {
        $this->branch('used', ['src/B.php' => "<?php\n", 'tests/Unit/SixTest.php' => "<?php // slow, because it has no time yet\n"]);

        $result = $this->land('used', '--no-verify');

        self::assertSame(0, $result['exit'], $result['out']);
        $own = str_replace('\\', '/', dirname(__DIR__, 3));
        self::assertMatchesRegularExpression('~this landing runs the gate of ' . preg_quote($own, '~') . ' at [0-9a-f]{9}.*, and not the one of develop~', $result['out']);
        // Only a Windows job object counts what a landing used. Elsewhere the landing says nothing of it.
        $measured = PHP_OS_FAMILY === 'Windows';
        self::assertMatchesRegularExpression($measured ? '/, and \d+\.\d of \d+ processors where the whole machine used \d+\.\d\./' : '/^develop is now (?!.* processors)/m', $result['out']);
        $status = $this->gate('status')['out'];
        self::assertMatchesRegularExpression('/landed .*  used' . ($measured ? ', \d+\.\d of \d+ processors where the whole machine used \d+\.\d' : '') . '\n            by the gate of /', $status);
        $work = glob($this->state('work') . '/*/outcome.json') ?: [];
        self::assertCount(1, $work);
        $used = \GateFile::read($work[0])['processors'] ?? null;
        self::assertSame($measured, is_array($used));
        self::assertSame($measured, is_array($used) && ($used['job'] ?? 0.0) > 0.0);
    }

    public function testABranchLandedAgainWhileItWaitsKeepsItsPlaceAndTheFirstCommandLandsTheNewTip(): void
    {
        $this->branch('slow', ['tests/Unit/TwoTest.php' => "<?php // SLEEPS\n"]);
        $this->branch('a', ['src/B.php' => "<?php\n"]);
        $this->branch('after', ['src/C.php' => "<?php\n"]);
        $slow = $this->start('slow', '--no-verify');
        $this->waitFor($this->root . '/asleep');
        $first = $this->start('a', '--no-verify');
        $this->waitForTickets('queue', 2);
        $after = $this->start('after', '--no-verify');
        $this->waitForTickets('queue', 3);
        $place = \GateQueue::live($this->state('queue'))[1]['id'];
        file_put_contents($this->root . '/a/src/B.php', "<?php // renumbered\n");
        $this->gitIn($this->root . '/a', 'commit', '-q', '-am', 'renumbered');
        $tip = trim($this->gitIn($this->root . '/a', 'rev-parse', 'HEAD'));

        $result = $this->land('a', '--no-verify');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringContainsString('gate: the place of a in the line now lands ' . substr($tip, 0, 9) . '.', $result['out']);
        $line = \GateQueue::live($this->state('queue'));
        self::assertSame(['slow', 'a', 'after'], array_column($line, 'branch'));
        $request = $line[1]['request'] ?? null;
        self::assertIsArray($request);
        self::assertSame([$place, $tip, $tip], [$line[1]['id'], $line[1]['tip'], $request['tip'] ?? null]);
        touch($this->root . '/wake');
        self::assertSame(0, proc_close($slow), (string) file_get_contents($this->root . '/slow.out'));
        self::assertSame(0, proc_close($first), (string) file_get_contents($this->root . '/a.out'));
        self::assertSame(0, proc_close($after), (string) file_get_contents($this->root . '/after.out'));
        self::assertStringContainsString('gate: a was submitted again while it waited, so this place lands ' . substr($tip, 0, 9) . '.', (string) file_get_contents($this->root . '/a.out'));
        $this->git('merge-base', '--is-ancestor', $tip, 'develop');
        self::assertSame(['landed', 'landed', 'landed'], array_column(\GateFile::tail($this->state('history.jsonl'), 5), 'result'));
    }

    public function testABranchThatMovedWhileItWaitedWithoutBeingSubmittedAgainIsNotLanded(): void
    {
        $head = $this->head();
        $this->branch('slow', ['tests/Unit/TwoTest.php' => "<?php // SLEEPS\n"]);
        $this->branch('a', ['src/B.php' => "<?php\n"]);
        $slow = $this->start('slow', '--no-verify');
        $this->waitFor($this->root . '/asleep');
        $first = $this->start('a', '--no-verify');
        $this->waitForTickets('queue', 2);
        file_put_contents($this->root . '/a/src/B.php', "<?php // moved\n");
        $this->gitIn($this->root . '/a', 'commit', '-q', '-am', 'moved');

        touch($this->root . '/wake');

        self::assertSame(0, proc_close($slow), (string) file_get_contents($this->root . '/slow.out'));
        self::assertSame(3, proc_close($first), (string) file_get_contents($this->root . '/a.out'));
        self::assertStringContainsString('the branch moved while it waited. Submit it again.', (string) file_get_contents($this->root . '/a.err') . file_get_contents($this->root . '/a.out'));
        self::assertNotSame($head, $this->head());
        self::assertSame(1, \GateGit::run($this->root . '/repo', ['merge-base', '--is-ancestor', 'a', 'develop'])['exit']);
    }

    public function testALandingRewritesNoFileOfTheGatesFolderMoreThanAFewTimes(): void
    {
        $this->branch('long', ['tests/Unit/TwoTest.php' => "<?php // SLEEPS\n"]);
        $landing = $this->start('long', '--no-verify');
        $this->waitFor($this->root . '/asleep');
        $folder = dirname($this->state(\GateLanding::STOPPED));
        $seen = [];
        for ($until = microtime(true) + 7; microtime(true) < $until; usleep(50_000)) {
            foreach (glob($folder . '/*.*') ?: [] as $path) {
                $text = is_file($path) ? (string) @file_get_contents($path) : '';
                $seen[(string) preg_replace('/\d+/', '', basename($path))][sha1($text)] = true;
            }
        }
        touch($this->root . '/wake');

        self::assertSame(0, proc_close($landing), (string) file_get_contents($this->root . '/long.err'));
        foreach ($seen as $name => $texts) {
            self::assertLessThanOrEqual(3, count($texts), $name . ' is written again and again, and a program that watches the Git directory answers each write.');
        }
        self::assertNotSame([], $seen);
    }

    public function testStatusNamesWhatFailedBesideOtherWorkWithHowOftenAndSinceWhen(): void
    {
        foreach (['2026-11-24T15:00:00+00:00' => 'Old', '2026-11-24T16:00:00+00:00' => 'Twice', '2026-11-24T17:00:00+00:00' => 'Once', '2026-11-24T18:00:00+00:00' => 'Twice'] as $at => $name) {
            \GateFile::append($this->state('flaky.jsonl'), ['at' => $at, 'name' => $name]);
        }

        $status = $this->gate('status')['out'];

        self::assertStringContainsString(
            "passed alone\n  Twice, 2 times since 2026-11-24T16:00:00+00:00\n  Once, 1 time, at 2026-11-24T17:00:00+00:00\n",
            str_replace("\r", '', $status),
        );
        self::assertStringNotContainsString('Old', $status);
    }

    public function testAPassingBranchLandsAndItsCheckoutFollows(): void
    {
        $head = $this->head();
        $this->branch('a', ['src/A.php' => "<?php // new\n", 'src/New.php' => "<?php\n", 'CHANGELOG.md' => "# Changelog\n- a\n"]);

        self::assertSame(0, $this->land('a')['exit']);
        self::assertSame([$head, trim($this->git('rev-parse', 'a'))], explode(' ', trim($this->git('show', '-s', '--format=%P', 'develop'))));
        self::assertSame("<?php // new\n", file_get_contents($this->root . '/repo/src/A.php'));
        self::assertFileExists($this->root . '/repo/src/New.php');
        self::assertSame('', trim($this->git('status', '--porcelain')));
        self::assertSame([], \GateQueue::live($this->state('queue')));
        self::assertFileDoesNotExist($this->state(\GateLanding::RUN));
    }

    /** A fix that cannot wait for a release lands on master, and develop stays where it was. */
    public function testIntoMasterMovesMasterAndLeavesDevelopAsItWas(): void
    {
        $base = $this->head();
        $this->git('branch', 'master', $base);
        $this->branch('ahead', ['src/Ahead.php' => "<?php\n"]);
        self::assertSame(0, $this->land('ahead', '--no-verify')['exit']);
        $develop = $this->head();
        $this->branch('fix', ['src/A.php' => "<?php // fixed\n"], 'master');

        $result = $this->land('fix', '--no-verify', '--into=master');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringContainsString('into master', $result['out']);
        self::assertSame([$base, trim($this->git('rev-parse', 'fix'))], explode(' ', trim($this->git('show', '-s', '--format=%P', 'master'))));
        self::assertSame($develop, $this->head(), 'a landing on master leaves develop alone');
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function refusedTrunks(): iterable
    {
        yield 'a trunk that does not exist' => [['a', '--into=main'], '--into takes develop or master, and not main'];
        yield 'develop itself as the branch' => [['develop'], 'develop is what branches land on'];
        yield 'master itself as the branch' => [['master', '--into=master'], 'master is what branches land on'];
    }

    /** @param list<string> $args */
    #[DataProvider('refusedTrunks')]
    public function testALandingThatNamesATrunkWronglyIsRefusedBeforeItQueues(array $args, string $said): void
    {
        $this->git('branch', 'master');
        $this->branch('a', ['src/A.php' => "<?php // new\n"]);

        $result = $this->land(...$args);

        self::assertSame(2, $result['exit'], $result['out']);
        self::assertStringContainsString($said, $result['out']);
        self::assertSame([], \GateQueue::live($this->state('queue')));
    }

    /** @return iterable<string, array{array<string,string>, list<string>, string}> */
    public static function refused(): iterable
    {
        $log = ['CHANGELOG.md' => "# Changelog\n- x\n"];
        yield 'a failing test' => [$log + ['tests/Unit/TwoTest.php' => "<?php // FAILS\n"], [], 'Tests\Unit\TwoTest::testIt'];
        yield 'a crash' => [$log + ['tests/Unit/TwoTest.php' => "<?php // CRASHES\n"], [], 'before every test ran'];
        yield 'a PHPStan error' => [$log + ['src/A.php' => "<?php // WRONG\n"], [], 'src/A.php: It is wrong. [x]'];
        yield 'a PHPStan that breaks' => [$log + ['src/A.php' => "<?php // BREAKS\n"], [], 'PHPStan ended with exit code 255'];
        yield 'no changelog entry' => [['src/A.php' => "<?php // new\n"], [], 'does not change CHANGELOG.md'];
        yield 'a lost test' => [$log + ['tests/Unit/TwoTest.php' => ''], [], 'is 1 fewer'];
        yield 'a wrong count of lost tests' => [$log + ['tests/Unit/TwoTest.php' => ''], ['--fewer-tests=2'], 'declared 2'];
    }

    /**
     * @param array<string,string> $files
     * @param list<string> $options
     */
    #[DataProvider('refused')]
    public function testARefusedBranchLeavesMasterWhereItWas(array $files, array $options, string $why): void
    {
        $head = $this->head();
        $this->branch('bad', $files);

        $result = $this->land('bad', ...$options);

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString($why, $result['out']);
        self::assertSame($head, $this->head());
        self::assertSame([], \GateQueue::live($this->state('queue')));
    }

    public function testAConflictIsNamedBeforeTheLine(): void
    {
        $this->branch('a', ['src/A.php' => "<?php // a\n"]);
        $this->branch('b', ['src/A.php' => "<?php // b\n"]);
        self::assertSame(0, $this->land('a', '--no-verify')['exit']);

        $result = $this->land('b', '--no-verify');
        self::assertSame(1, $result['exit']);
        self::assertStringContainsString("conflicts with develop", $result['out']);
        self::assertStringContainsString('src/A.php', $result['out']);
    }

    public function testTheWorktreesStandWhereTheirSettingSays(): void
    {
        $this->git('config', 'gate.worktrees', $this->root . '/elsewhere');
        mkdir($this->root . '/elsewhere');
        $this->branch('a', ['src/A.php' => "<?php // new\n"]);

        self::assertSame(0, $this->land('a', '--no-verify')['exit']);
        self::assertFileExists($this->root . '/elsewhere/repo-gate/src/A.php');
        self::assertDirectoryDoesNotExist($this->root . '/repo-gate');

        $this->git('config', 'gate.worktrees', 'elsewhere');
        $result = $this->gate('status');
        self::assertSame(3, $result['exit']);
        self::assertStringContainsString('no absolute path', $result['out']);
    }

    public function testAListThatFailsOnceIsAskedAgainAndStillCounts(): void
    {
        $this->branch('a', ['list-fails-once' => 'yes', 'tests/Unit/TwoTest.php' => '']);

        $result = $this->land('a', '--no-verify');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString('is 1 fewer', $result['out']);
    }
}
