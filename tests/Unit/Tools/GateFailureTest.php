<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Gate\LandsInARepository;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/** Whose a failure of a landing is: one that comes and goes, one develop has too, and one that ends its process. */
final class GateFailureTest extends TestCase
{
    use LandsInARepository;

    public function testAFailureThatPassesAloneIsRecordedAndRejectsNobody(): void
    {
        $this->branch('a', ['tests/Unit/TwoTest.php' => "<?php // LOAD\n"]);

        $result = $this->land('a', '--no-verify');

        self::assertSame(0, $result['exit'], $result['out']);
        $flaky = \GateFile::tail($this->state('flaky.jsonl'), 5);
        self::assertSame(['Tests\Unit\TwoTest::testIt'], array_column($flaky, 'name'));
        self::assertSame(['it fails'], array_column($flaky, 'message'));
    }

    public function testATestThatPassesOnlyOnASecondRunAloneRejectsNobody(): void
    {
        $this->branch('a', ['tests/Unit/TwoTest.php' => "<?php // FAILS 2\n"]);

        $result = $this->land('a', '--no-verify');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertSame(['Tests\Unit\TwoTest::testIt'], array_column(\GateFile::tail($this->state('flaky.jsonl'), 5), 'name'));
    }

    public function testAFailureMasterHasRejectsNobody(): void
    {
        $this->commit(['tests/Unit/OneTest.php' => "<?php // FAILS\n"], 'develop is red');
        $this->branch('a', ['src/A.php' => "<?php // new\n"]);

        $result = $this->land('a', '--no-verify');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringContainsString('develop fails these too', $result['out']);
        self::assertSame(['Tests\Unit\OneTest::testIt'], array_column(\GateFile::tail($this->state('red.jsonl'), 5), 'name'));
        $named = '/Tests\\\\Unit\\\\OneTest::testIt, 1 time since \d{4}-/';
        self::assertMatchesRegularExpression($named, $result['out']);
        self::assertMatchesRegularExpression($named, $this->gate('status')['out']);

        $this->branch('b', ['src/B.php' => "<?php\n"]);
        self::assertMatchesRegularExpression('/OneTest::testIt, 2 times since \d{4}-/', $this->land('b', '--no-verify')['out']);

        $this->branch('c', ['tests/Unit/OneTest.php' => "<?php // passes\n"]);
        $result = $this->land('c', '--no-verify');
        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringNotContainsString('still fails', $result['out']);
        self::assertStringNotContainsString('rejects nobody', $this->gate('status')['out']);
    }

    public function testALandingRunsEverySlowClassWhateverItChanges(): void
    {
        $this->commit(['tests/Unit/SlowTest.php' => "<?php // passes\n"], 'a slow class');
        foreach (['a', 'b'] as $name) {
            // It is fast once it ran, because the stand-in takes no time.
            \GateFile::write($this->state('quiet-times.json'), ['tests/Unit/SlowTest.php' => 5.0] + \GateFile::read($this->state('quiet-times.json')));
            $this->branch($name, ["docs/{$name}.txt" => "text\n"]);
            $result = $this->land($name, '--no-verify');
            self::assertSame(0, $result['exit'], $result['out']);
            self::assertStringContainsString(', 1 slow classes', $result['out']);
        }
        self::assertSame('..', file_get_contents($this->root . '/runs-SlowTest.php'));
    }

    public function testFailuresMasterHasDoNotHideTheBranchs(): void
    {
        $red = [];
        foreach (['One', 'Two', 'Three', 'Four'] as $name) {
            $red['tests/Unit/' . $name . 'Test.php'] = "<?php // FAILS\n";
        }
        $this->commit($red, 'develop is red');
        $this->branch('a', ['tests/Unit/FiveTest.php' => "<?php // FAILS\n"]);
        $this->branch('b', ['src/A.php' => "<?php // new\n"]);

        $result = $this->land('a', '--no-verify');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString("1 failure the target branch does not have:\n\nTests\Unit\FiveTest::testIt", $result['out']);
        self::assertSame(0, $this->land('b', '--no-verify')['exit']);
    }

    public function testATestThatAlwaysEndsItsProcessHidesNoOtherOfItsFile(): void
    {
        $this->commit(['tests/Unit/TwoTest.php' => "<?php // TWO CRASHES\n"], 'develop crashes');
        $this->branch('a', ['src/B.php' => "<?php\n"]);
        $this->branch('b', ['tests/Unit/TwoTest.php' => "<?php // TWO CRASHES ALSO\n"]);

        $result = $this->land('a', '--no-verify');
        self::assertSame(0, $result['exit'], $result['out']);

        $result = $this->land('b', '--no-verify');
        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString("1 failure the target branch does not have:\n\nTests\Unit\TwoTest::testAlso", $result['out']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function endings(): iterable
    {
        yield 'in its test' => ['CRASHES', 'Tests\Unit\F20Test::testIt'];
        yield 'before its test' => ['ENDS', 'Tests\Unit\F20Test'];
    }

    #[DataProvider('endings')]
    public function testAFileThatAlwaysEndsItsProcessKeepsNoOtherFromRunning(string $how, string $named): void
    {
        // Past 40 groups, so a process runs several files.
        $files = [];
        $times = [];
        for ($i = 10; $i < 90; $i++) {
            $files['tests/Unit/F' . $i . 'Test.php'] = "<?php // passes\n";
            $times['tests/Unit/F' . $i . 'Test.php'] = 0.5;
        }
        \GateFile::write($this->state('quiet-times.json'), $times + \GateFile::read($this->state('quiet-times.json')));
        $files['tests/Unit/F20Test.php'] = "<?php // {$how}\n";
        $this->commit($files, 'develop crashes');
        $mate = null;
        foreach (new \GateTests($this->root . '/repo', $this->root . '/groups', dirname($this->state('quiet-times.json')))->groups(array_keys($times)) as $unit) {
            $at = array_search('tests/Unit/F20Test.php', $unit->files, true);
            $mate = $at === false ? $mate : $unit->files[$at + 1] ?? null;
        }
        self::assertIsString($mate, 'F20Test runs before no other file.');
        $this->branch('a', ['src/B.php' => "<?php\n"]);
        $this->branch('b', [$mate => "<?php // FAILS\n"]);

        $result = $this->land('a', '--no-verify');
        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringContainsString($named, $result['out']);

        $result = $this->land('b', '--no-verify');
        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString("1 failure the target branch does not have:\n\nTests\\Unit\\" . basename($mate, '.php') . '::testIt', $result['out']);
    }

    public function testWhatAToolFoundOfMasterIsLookedUp(): void
    {
        $this->branch('first', ['src/B.php' => "<?php\n"]);
        $this->branch('bad', ['src/A.php' => "<?php // WRONG\n"]);
        $this->branch('odd', ['src/A.php' => "<?php // ODD\n"]);
        self::assertSame(0, $this->land('first', '--no-verify')['exit']);
        $this->phpstanRuns();

        $result = $this->land('bad', '--no-verify');
        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString("1 failure the target branch does not have:\n\nPHPStan: 1 problem\nsrc/A.php: It is wrong. [x]", $result['out']);
        self::assertCount(1, $this->phpstanRuns(), 'PHPStan is asked once, on the merge');
        $moves = array_filter(explode("\n", (string) file_get_contents($this->root . '/repo/.git/worktrees/repo-gate/logs/HEAD')));
        self::assertStringContainsString("\tcheckout: moving from ", (string) end($moves));
        $checkedOut = explode(' ', (string) end($moves))[1];
        self::assertSame($this->head(), trim($this->git('rev-parse', $checkedOut . '^1')), 'the last commit checked out is the merge');

        // A problem in no file may be the machine's, so PHPStan is asked again alone.
        $result = $this->land('odd', '--no-verify');
        self::assertSame(0, $result['exit'], $result['out']);
        self::assertCount(2, $this->phpstanRuns());
        self::assertSame(['PHPStan: 1 problem'], array_column(\GateFile::tail($this->state('flaky.jsonl'), 5), 'name'));
    }

    public function testAProblemMasterHasIsLookedUpAndRejectsNobody(): void
    {
        $this->commit(['src/A.php' => "<?php // WRONG\n"], 'develop is wrong');
        $this->branch('first', ['src/B.php' => "<?php\n"]);
        $this->branch('second', ['src/C.php' => "<?php\n"]);
        $this->branch('more', ['src/A.php' => "<?php // WRONG WRONG\n"]);
        $result = $this->land('first', '--no-verify');
        self::assertSame(0, $result['exit'], $result['out']);
        self::assertGreaterThan(2, count($this->phpstanRuns()), 'no landing says what develop has, so it is asked');

        $result = $this->land('second', '--no-verify');
        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringContainsString('develop fails these too, so they are not this branch\'s: PHPStan: 1 problem', $result['out']);
        self::assertCount(1, $this->phpstanRuns());

        $result = $this->land('more', '--no-verify');
        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString('src/A.php: It is wrong. [x] (2 times)', $result['out']);
        self::assertCount(1, $this->phpstanRuns());
    }

    public function testALandingStartsFromTheResultCacheOfTheLastOneThatLanded(): void
    {
        $this->branch('first', ['phpstan.neon' => "parameters:\n"]);
        self::assertSame(0, $this->land('first', '--no-verify')['exit']);
        $this->branch('configures', ['phpstan.neon' => "parameters:\n    level: 1\n", 'src/A.php' => "<?php // WRONG\n"]);
        $this->branch('next', ['src/B.php' => "<?php\n"]);
        $this->phpstanRuns();

        self::assertSame(1, $this->land('configures', '--no-verify')['exit']);
        $result = $this->land('next', '--no-verify');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertSame(['cold', 'warm'], $this->phpstanRuns());
    }

    /** @return list<string> the runs of PHPStan since they were last asked for */
    private function phpstanRuns(): array
    {
        $runs = (string) @file_get_contents($this->root . '/phpstan-runs');
        @unlink($this->root . '/phpstan-runs');

        return array_values(array_filter(explode("\n", $runs)));
    }

    /** @return iterable<string, array{string}> */
    public static function starvation(): iterable
    {
        yield 'PHPStan itself' => ['STARVES'];
        yield 'a worker of it' => ['WORKER'];
    }

    #[DataProvider('starvation')]
    public function testAnAnalyzerWithoutMemorySaysThatSubmittingAgainDoesNotHelp(string $how): void
    {
        $this->commit(['src/A.php' => "<?php // {$how}\n"], 'PHPStan needs more');
        $this->branch('a', ['src/B.php' => "<?php\n"]);

        $result = $this->land('a', '--no-verify');

        self::assertSame(3, $result['exit'], $result['out']);
        self::assertStringContainsString('PHPStan ran out of memory on the merge, and said nothing of develop, so nothing is known about the branch. Submitting it or another branch again will not help.', $result['out']);
        self::assertStringNotContainsString('Submit it again', $result['out']);
    }

    public function testAnAnalyzerThatBreaksEverywhereSaysNothingAboutTheBranch(): void
    {
        $this->commit(['src/A.php' => "<?php // BREAKS\n"], 'PHPStan breaks');
        $this->branch('a', ['src/B.php' => "<?php\n"]);

        $result = $this->land('a', '--no-verify');

        self::assertSame(3, $result['exit'], $result['out']);
        self::assertStringContainsString('could not finish PHPStan', $result['out']);
    }
}
