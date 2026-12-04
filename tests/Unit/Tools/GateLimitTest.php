<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use Tests\Support\Gate\LandsInARepository;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/** What meets a limit: a test that is slow once, one that hangs, and one that hangs on develop. */
final class GateLimitTest extends TestCase
{
    use LandsInARepository;

    public function testATestThatMeetsTheLimitRunsAgainAloneWhateverElseFailed(): void
    {
        $this->endQuietTestsAfter(5);
        $this->commit(['tests/Unit/OneTest.php' => "<?php // FAILS\n", 'tests/Unit/ThreeTest.php' => "<?php // FAILS\n", 'tests/Unit/FourTest.php' => "<?php // FAILS\n"], 'develop is red');
        // On record, so none of them ends the run in the middle.
        \GateFile::write($this->state('red.json'), array_fill_keys(
            ['Tests\Unit\OneTest::testIt', 'Tests\Unit\ThreeTest::testIt', 'Tests\Unit\FourTest::testIt'],
            ['since' => 'then', 'times' => 1],
        ));
        $this->branch('a', ['tests/Unit/TwoTest.php' => "<?php // HANGS 1\n"]);

        $result = $this->land('a', '--no-verify');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringContainsString('did not end beside the other work and passed alone', $result['out']);
        $flaky = \GateFile::tail($this->state('flaky.jsonl'), 5);
        self::assertCount(1, $flaky);
        self::assertIsString($flaky[0]['message']);
        self::assertStringContainsString('no test started or ended for 5.0 s', $flaky[0]['message']);
        self::assertStringContainsString('It was in Tests\Unit\TwoTest::testIt', $flaky[0]['message']);
    }

    public function testAHangEndsTheLandingWithoutAWordAboutTheBranch(): void
    {
        $this->endQuietTestsAfter(5);
        $head = $this->head();
        $this->branch('hang', ['tests/Unit/TwoTest.php' => "<?php // HANGS\n"]);
        $this->branch('next', ['src/A.php' => "<?php // next\n"]);

        $result = $this->land('hang', '--no-verify');

        self::assertSame(3, $result['exit'], $result['out']);
        self::assertStringContainsString('could not finish Tests\Unit\TwoTest::testIt', $result['out']);
        self::assertSame($head, $this->head());
        self::assertSame(0, $this->land('next', '--no-verify')['exit']);
        self::assertSame(['failed', 'landed'], array_column(\GateFile::tail($this->state('history.jsonl'), 5), 'result'));
    }

    public function testAHangMasterHasRejectsNobody(): void
    {
        $this->endQuietTestsAfter(5);
        $this->commit(['tests/Unit/OneTest.php' => "<?php // HANGS\n"], 'develop hangs');
        $this->branch('a', ['src/A.php' => "<?php // new\n"]);

        $result = $this->land('a', '--no-verify');

        self::assertSame(0, $result['exit'], $result['out']);
        self::assertStringContainsString('develop fails these too', $result['out']);
    }

    public function testTheClockCountsATurnOfTheLoopForLittle(): void
    {
        $clock = new \GateClock();
        usleep(400_000);
        self::assertLessThanOrEqual(0.101, $clock->tick());
        usleep(20_000);
        $counted = $clock->tick();
        self::assertGreaterThan(0.1, $counted);
        self::assertLessThanOrEqual(0.201, $counted);
    }
}
