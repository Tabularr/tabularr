<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Gate\LandsInARepository;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/** A run that ends at its first confirmed failure, with a class asleep that would hold it up. */
final class GateEarlyTest extends TestCase
{
    use LandsInARepository;

    public function testABranchsOwnTestThatFailsOnlyBesideOthersRejectsIt(): void
    {
        $this->commit(['tests/Unit/OneTest.php' => "<?php // SLEEPS\n"], 'a neighbor');
        $this->branch('adds', ['tests/Unit/SixTest.php' => "<?php // BESIDE\n"]);
        $this->branch('once', ['tests/Unit/FourTest.php' => "<?php // BESIDE 1\n"]);

        $result = $this->land('adds', '--no-verify');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString("Tests\Unit\SixTest::testIt\nIt failed 3 times beside the other tests and passed alone. The branch adds or edits its file.\nit fails", $result['out']);
        self::assertSame([], \GateFile::tail($this->state('flaky.jsonl'), 5));

        // One failure beside others decides nothing.
        @unlink($this->root . '/wake');
        @unlink($this->root . '/asleep');
        $result = $this->land('once', '--no-verify');
        self::assertSame(0, $result['exit'], $result['out']);
        self::assertSame(['Tests\Unit\FourTest::testIt'], array_column(\GateFile::tail($this->state('flaky.jsonl'), 5), 'name'));
    }

    public function testATestThatFailsOnlyBesideOthersRejectsNoBranchThatDoesNotTouchIt(): void
    {
        $this->commit(['tests/Unit/OneTest.php' => "<?php // SLEEPS\n", 'tests/Unit/SixTest.php' => "<?php // BESIDE\n"], 'develop has one');
        $this->branch('other', ['src/B.php' => "<?php\n"]);
        $this->branch('edits', ['tests/Unit/SixTest.php' => "<?php // BESIDE, as before\n"]);

        $result = $this->land('other', '--no-verify');
        self::assertSame(0, $result['exit'], $result['out']);
        self::assertSame(['Tests\Unit\SixTest::testIt'], array_column(\GateFile::tail($this->state('flaky.jsonl'), 5), 'name'));

        // On record from another branch, so it was there before this one.
        @unlink($this->root . '/wake');
        @unlink($this->root . '/asleep');
        $result = $this->land('edits', '--no-verify');
        self::assertSame(0, $result['exit'], $result['out']);
    }

    /** Vitest as far as the gate knows it: a test file that holds `FAILS` fails. */
    private const string VITEST = <<<'JS'
        import fs from 'node:fs';
        const files = process.argv.filter((arg) => arg.endsWith('.test.js'));
        const results = files.map((file) => {
            const failed = fs.readFileSync(file, 'utf8').includes('FAILS');
            return {
                name: process.cwd().replaceAll('\\', '/') + '/' + file,
                status: failed ? 'failed' : 'passed',
                assertionResults: [{fullName: 'it', status: failed ? 'failed' : 'passed', failureMessages: failed ? ['it fails'] : []}],
            };
        });
        const out = process.argv.find((arg) => arg.startsWith('--outputFile=')).slice('--outputFile='.length);
        fs.writeFileSync(out, JSON.stringify({testResults: results}));
        process.exit(results.some((result) => result.status === 'failed') ? 1 : 0);
        JS;

    /** @return iterable<string, array{array<string,string>, string}> */
    public static function failures(): iterable
    {
        yield 'a fast test' => [['tests/Unit/OneTest.php' => "<?php // FAILS\n"], "Tests\Unit\OneTest::testIt\nit fails"];
        yield 'a slow class' => [['tests/Unit/SlowTest.php' => "<?php // FAILS\n"], "Tests\Unit\SlowTest::testIt\nit fails"];
        yield 'PHPStan' => [['src/A.php' => "<?php // WRONG\n"], "PHPStan: 1 problem\nsrc/A.php: It is wrong."];
        yield 'Vitest' => [['tests/js/one.test.js' => "// FAILS\n"], 'tests/js/one.test.js > it'];
    }

    /** @param array<string,string> $files */
    #[DataProvider('failures')]
    public function testALandingIsRejectedAtItsFirstConfirmedFailure(array $files, string $named): void
    {
        // A slow class, so it runs with the rest, which the confirmed failure ends.
        $this->isSlow('tests/Unit/ThreeTest.php');
        $this->commit(['node_modules/vitest/vitest.mjs' => self::VITEST, 'tests/js/one.test.js' => "// passes\n", 'tests/Unit/ThreeTest.php' => "<?php // SLEEPS\n"], 'JavaScript');
        $head = $this->head();
        $this->branch('a', $files);

        $result = $this->land('a', '--no-verify');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString("1 failure the target branch does not have:\n\n" . $named, $result['out']);
        self::assertStringContainsString('These had not run to their end: ', $result['out']);
        self::assertStringContainsString(' slow classes', $result['out']);
        self::assertSame($head, $this->head());
        self::assertFileDoesNotExist($this->root . '/runs-ThreeTest.php');
        // What ran by then says nothing that a later landing may go by.
        self::assertSame([], glob($this->state('records') . '/tests.*.json'));
        self::assertSame(['rejected'], array_column(\GateFile::tail($this->state('history.jsonl'), 5), 'result'));
    }

    public function testARejectedLandingNamesEveryFailureOfItsFirstPhase(): void
    {
        // A slow class, so it runs with the rest, which the landing still ends early.
        $this->isSlow('tests/Unit/ThreeTest.php');
        $this->commit(['tests/Unit/ThreeTest.php' => "<?php // SLEEPS\n"], 'a sleeper');
        // A file that holds glob( walks folders, so both are guards. The second hangs in its first run,
        // so it is still at work when the first is confirmed, and it fails when it starts again.
        $this->branch('a', [
            'tests/Unit/GuardOneTest.php' => "<?php // FAILS glob('*')\n",
            'tests/Unit/GuardTwoTest.php' => "<?php // HANGS 1 FAILS glob('*')\n",
            'tests/Unit/GuardThreeTest.php' => "<?php // HANGS 1 FAILS glob('*')\n",
        ]);
        \GateFile::write($this->state('red.json'), ['Tests\Unit\GuardThreeTest::testIt' => ['since' => 'then', 'times' => 1]]);

        $result = $this->land('a', '--no-verify');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString("1 failure the target branch does not have:\n\nTests\Unit\GuardOneTest::testIt\nit fails", $result['out']);
        self::assertStringContainsString("These also failed in the first phase, which ran to its end, and did not run again alone:\n\n", $result['out']);
        self::assertStringContainsString("Tests\Unit\GuardTwoTest::testIt\ndevelop is not known to fail it.\nit fails", $result['out']);
        self::assertStringContainsString("Tests\Unit\GuardThreeTest::testIt\ndevelop is known to fail it.\nit fails", $result['out']);
        self::assertFileDoesNotExist($this->root . '/runs-ThreeTest.php');
        self::assertSame(['rejected'], array_column(\GateFile::tail($this->state('history.jsonl'), 5), 'result'));
    }

    /** A failure of the quick part waits for no slow class, not even for one that starts early because it rejected a landing. */
    public function testAFailureOfAFastClassEndsTheLandingOnceTheQuickPartIsDone(): void
    {
        $this->isSlow('tests/Unit/ThreeTest.php');
        $this->commit(['tests/Unit/ThreeTest.php' => "<?php // SLEEPS\n"], 'a sleeper');
        \GateFile::append($this->state('history.jsonl'), ['result' => 'rejected', 'text' => "1 failure\n\nTests\\Unit\\ThreeTest::testIt\nit fails"]);
        // The second hangs in its first run, so it is still at work when the first is confirmed.
        $this->branch('a', ['tests/Unit/OneTest.php' => "<?php // FAILS\n", 'tests/Unit/TwoTest.php' => "<?php // HANGS 1 FAILS\n"]);

        $result = $this->land('a', '--no-verify');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString("1 failure the target branch does not have:\n\nTests\Unit\OneTest::testIt\nit fails", $result['out']);
        self::assertStringContainsString("These also failed in the quick part of the first phase, which ran to its end, and did not run again alone:\n\nTests\Unit\TwoTest::testIt\n", $result['out']);
        self::assertStringContainsString('1 of 1 slow classes', $result['out']);
        self::assertFileDoesNotExist($this->root . '/runs-ThreeTest.php');
    }

    public function testAFailureThatPassesOnlyWithNothingBesideItStartsTheRestAgain(): void
    {
        $this->commit(['tests/Unit/OneTest.php' => "<?php // FAILS 3\n"], 'develop has one');
        $this->branch('a', ['tests/Unit/AsleepTest.php' => "<?php // SLEEPS\n"]);
        $landing = $this->start('a', '--no-verify');
        $until = microtime(true) + 300;
        while (!is_file($this->root . '/runs-OneTest.php') || filesize($this->root . '/runs-OneTest.php') < 4) {
            self::assertLessThan($until, microtime(true), (string) file_get_contents($this->root . '/a.out'));
            usleep(20_000);
            clearstatcache();
        }
        self::assertFileDoesNotExist($this->root . '/runs-AsleepTest.php');
        touch($this->root . '/wake');

        self::assertSame(0, proc_close($landing), file_get_contents($this->root . '/a.out') . "\n" . file_get_contents($this->root . '/a.err'));
        self::assertSame(['Tests\Unit\OneTest::testIt'], array_column(\GateFile::tail($this->state('flaky.jsonl'), 5), 'name'));
        self::assertSame(['it fails'], array_column(\GateFile::tail($this->state('flaky.jsonl'), 5), 'message'));
        self::assertFileExists($this->root . '/runs-AsleepTest.php');
        self::assertSame([], glob($this->state('records') . '/tests.*.json'), 'a process that was ended may have left something in the recording');
    }

    public function testEachOfTwoBrokenProcessesOfATool(): void
    {
        $this->commit([
            'node_modules/vitest/vitest.mjs' => 'process.exit(1);',
            'tests/js/one.test.js' => "// passes\n",
            'tests/js/two.test.js' => "// passes\n",
        ], 'JavaScript');
        \GateFile::write($this->state('vitest-own-process.json'), ['tests/js/one.test.js']);
        $check = new \GateCheck($this->root . '/repo', $this->root . '/work', dirname($this->state('history.jsonl')), 4);

        $outcome = $check->run([], ['tests/Unit/OneTest.php']);

        self::assertCount(2, array_filter($outcome->failures, static fn(\GateFailure $failure): bool => $failure->name === 'Vitest'));
    }

    public function testAFailureMasterIsOnRecordForEndsNothing(): void
    {
        $this->commit(['src/A.php' => "<?php // WRONG\n"], 'develop is red');
        $this->branch('a', ['src/B.php' => "<?php\n"]);
        $this->branch('b', ['src/B.php' => "<?php\n"]);
        \GateFile::write($this->state('red.json'), ['PHPStan: 1 problem' => ['since' => 'then', 'times' => 2]]);

        $result = $this->land('a', '--no-verify');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringContainsString('develop fails these too', $result['out']);
        self::assertSame(['develop-3'], array_map(basename(...), glob($this->state('work') . '/*/develop-*') ?: []), 'develop is asked at the end, and not in the middle');

        self::assertStringContainsString('PHPStan: 1 problem, 3 times since then', $result['out']);

        // Off the record, what PHPStan said of the commit that landed answers for develop.
        unlink($this->state('red.json'));
        $result = $this->land('b', '--no-verify');
        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringContainsString('PHPStan: 1 problem, 1 time since ', $result['out']);
    }

    public function testACheckEndsAtItsFirstConfirmedFailureUnlessItKeepsGoing(): void
    {
        file_put_contents($this->root . '/repo/tests/Unit/OneTest.php', "<?php // FAILS\n");
        file_put_contents($this->root . '/repo/tests/Unit/TwoTest.php', "<?php // FAILS 1\n");
        file_put_contents($this->root . '/repo/tests/Unit/AsleepTest.php', "<?php // SLEEPS\n");

        $result = $this->gate('check');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString("Tests\Unit\OneTest::testIt\nit fails\n\nThe check ended there.", $result['out']);
        self::assertStringContainsString('Run it with --keep-going', $result['out']);
        self::assertFileDoesNotExist($this->root . '/runs-AsleepTest.php');

        touch($this->root . '/wake');
        $result = $this->gate('check', '--keep-going');

        self::assertSame(1, $result['exit'], $result['out']);
        self::assertStringContainsString('Tests\Unit\OneTest::testIt', $result['out']);
        self::assertStringNotContainsString('The check ended there.', $result['out']);
        self::assertFileExists($this->root . '/runs-AsleepTest.php');
    }

    /** Gives a class the time of a slow one, as a landing would have measured it. */
    private function isSlow(string $file): void
    {
        \GateFile::write($this->state('quiet-times.json'), [$file => 5.0] + \GateFile::read($this->state('quiet-times.json')));
    }

    public function testTheGuardsStartBeforeTheOtherFastClassesAndPhpstanBeforeTheSlowOnes(): void
    {
        foreach (['tests/Unit/OneTest.php' => "<?php // glob('*')\n", 'tests/Unit/TwoTest.php' => "<?php\n", 'tests/Unit/ThreeTest.php' => "<?php\n"] as $path => $text) {
            file_put_contents($this->root . '/repo/' . $path, $text);
        }
        \GateFile::append($this->state('history.jsonl'), ['result' => 'rejected', 'text' => "1 failure\n\nTests\\Unit\\ThreeTest::testIt\nit fails"]);
        $tests = new \GateTests($this->root . '/repo', $this->root . '/work', dirname($this->state('history.jsonl')));

        $units = $tests->fast(['tests/Unit/OneTest.php', 'tests/Unit/TwoTest.php', 'tests/Unit/ThreeTest.php']);

        $tiers = array_map(static fn(\GateUnit $unit): array => [$unit->tier, $unit->rank, $unit->files], $units);
        self::assertSame([
            [\GateUnit::QUICK, 1, ['tests/Unit/ThreeTest.php']],
            [\GateUnit::QUICK, 1, ['tests/Unit/OneTest.php']],
            [\GateUnit::QUICK, 0, ['tests/Unit/TwoTest.php']],
        ], $tiers);
        self::assertSame(1, $tests->fast(['tests/Unit/TwoTest.php'], ['tests/Unit/TwoTest.php' => 'M'])[0]->rank);
        self::assertSame(\GateUnit::FIRST, new \GateTools($this->root . '/repo', $this->root . '/work', $this->root)->phpstan()->tier);
        self::assertSame(\GateUnit::REST, $tests->slow('tests/Unit/TwoTest.php', [])[0]->tier);
        self::assertSame([0, 1], [$tests->slow('tests/Unit/TwoTest.php', [])[0]->rank, $tests->slow('tests/Unit/ThreeTest.php', [])[0]->rank]);
    }

    public function testAUnitThatWaitsForRoomIsNotPassedByALaterOne(): void
    {
        $unit = fn(string $name, int $slots, int $tier, float $expected = 1.0): \GateUnit => new \GateUnit(
            $name,
            [PHP_BINARY, '-n', '-r', 'file_put_contents("order", "' . $name . ' ", FILE_APPEND); usleep(300_000);'],
            $this->root . '/' . $name,
            expected: $expected,
            slots: $slots,
            tier: $tier,
        );
        $runner = new \GateRunner($this->root, 2);
        $runner->add($unit('rest', 1, \GateUnit::REST), $unit('wide', 2, \GateUnit::FIRST, 1.0), $unit('fast', 1, \GateUnit::FIRST, 2.0));

        $runner->run();

        self::assertSame('fast wide rest ', file_get_contents($this->root . '/order'));
    }
}
