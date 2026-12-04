<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/** How long the gate takes a test class to run, whatever else the machine does. */
final class GateTimesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string CLASS_FILE = 'tests/Unit/ATest.php';

    private string $tree = '';

    protected function setUp(): void
    {
        $this->tree = str_replace('\\', '/', $this->createTemporaryDirectory('gate-times'));
        mkdir($this->tree . '/state');
    }

    /** @return iterable<string, array{float|array{float,float}|null, float, float|array{float,float}, bool}> */
    public static function runs(): iterable
    {
        yield 'a longer run changes nothing' => [0.5, 60.0, 0.5, false];
        yield 'a shorter run is kept' => [0.5, 0.25, 0.25, false];
        yield 'a slow class that runs in less than a second is fast' => [1.5, 0.75, 0.75, false];
        yield 'a changed class that fits its time keeps it' => [8.0, 24.0, 8.0, true];
        yield 'a changed class that takes less comes down' => [8.0, 6.0, 6.0, true];
        yield 'a changed class that takes longer than load explains is measured once more' => [0.5, 64.0, [8.0, 64.0], true];
        yield 'a slow class that changed and takes longer stays slow' => [8.0, 240.0, 30.0, true];
        yield 'a changed class that load may explain is measured on' => [0.5, 4.0, [0.5, 4.0], true];
        yield 'a changed class that was hardly slow is measured as a fast one' => [1.5, 4.0, [0.5, 4.0], true];
        yield 'a changed class that runs in less than a second is fast' => [1.5, 0.75, 0.75, true];
        yield 'a new class that load may explain is measured on' => [null, 6.0, [0.75, 6.0], false];
        yield 'a new class that runs in less than a second is fast' => [null, 0.75, 0.75, false];
        yield 'a new class that takes longer than load explains is measured once more' => [null, 64.0, [8.0, 64.0], false];
        yield 'a run that says no more is measured on' => [[0.75, 4.0], 4.0, [0.5, 4.0], false];
        yield 'a shorter run ends the measuring' => [[0.5, 4.0], 0.75, 0.5, false];
        yield 'a run that load cannot explain is the first of two' => [[0.5, 16.0], 24.0, [3.0, 16.0], false];
        yield 'two runs after another that load cannot explain make it slow' => [[3.0, 16.0], 32.0, 3.0, false];
        yield 'one that load may explain ends the count' => [[3.0, 16.0], 4.0, [0.5, 4.0], false];
        yield 'another change ends the count too' => [[8.0, 64.0], 64.0, [8.0, 64.0], true];
        yield 'another change starts the measuring anew' => [[0.75, 2.0], 4.0, [0.5, 4.0], true];
    }

    /**
     * @param float|array{float,float}|null $known
     * @param float|array{float,float} $kept
     */
    #[DataProvider('runs')]
    public function testLoadMakesNoClassSlow(float|array|null $known, float $took, float|array $kept, bool $changed): void
    {
        $this->times($known);

        $this->keep($this->unit(8.0, $took), $changed);

        $after = \GateFile::read($this->tree . '/state/quiet-times.json');
        self::assertEqualsWithDelta($kept, $after[self::CLASS_FILE], 0.001);
        self::assertEqualsWithDelta(0.25, $after['tests/Unit/F7Test.php'], 0.001, 'the others keep theirs');
        self::assertSame(is_array($kept) || $kept < 1.0, $this->seconds() < \GateTests::SLOW_SECONDS);
    }

    /** @return iterable<string, array{float|array{float,float}|null, float, float|array{float,float}, bool}> */
    public static function runsThatSkip(): iterable
    {
        yield 'a known class keeps its time' => [8.0, 0.1, 8.0, false];
        yield 'a changed slow class keeps its time' => [30.0, 0.1, 30.0, true];
        yield 'a changed fast class is measured on' => [0.5, 0.1, [0.0125, 1.0], true];
        yield 'a new class is measured on' => [null, 0.1, [0.0125, 1.0], false];
        yield 'one that is measured is measured on' => [[0.5, 4.0], 0.1, [0.0125, 4.0], false];
        yield 'what a class takes at least it takes all the same' => [[3.0, 32.0], 64.0, 3.0, false];
    }

    /**
     * @param float|array{float,float}|null $known
     * @param float|array{float,float} $kept
     */
    #[DataProvider('runsThatSkip')]
    public function testAClassThatSkippedATestIsNotFastForIt(float|array|null $known, float $took, float|array $kept, bool $changed): void
    {
        $this->times($known);
        $unit = $this->unit(8.0, $took);
        $unit->skips['Tests\Unit\ATest::testIt'] = true;

        $this->keep($unit, $changed);

        self::assertEqualsWithDelta($kept, \GateFile::read($this->tree . '/state/quiet-times.json')[self::CLASS_FILE], 0.001);

        // A whole run, and then another, find out that it is slow.
        $this->keep($this->unit(8.0, 400.0));
        $this->keep($this->unit(8.0, 400.0));
        self::assertGreaterThanOrEqual(\GateTests::SLOW_SECONDS, $this->seconds());
    }

    public function testAClassOfItsOwnProcessIsNotSlowForLoadingTheSource(): void
    {
        $this->times(null);
        $alone = new \GateUnit('ATest', [], $this->tree . '/work', [self::CLASS_FILE]);
        $alone->finished = true;
        $alone->exit = 0;
        $alone->classes = [$this->tree . '/' . self::CLASS_FILE => 20.0];

        new \GateTests($this->tree, $this->tree . '/work', $this->tree . '/state')->keepTimes([$this->unit(8.0), $alone]);

        self::assertEqualsWithDelta([0.5, 20.0], \GateFile::read($this->tree . '/state/quiet-times.json')[self::CLASS_FILE], 0.001);
        self::assertLessThan(\GateTests::SLOW_SECONDS, $this->seconds());
    }

    /** @return iterable<string, array{\Closure(\GateUnit): void}> */
    public static function runsThatSayNothing(): iterable
    {
        yield 'a failure' => [static function (\GateUnit $unit): void {
            $unit->exit = 1;
            $unit->defects[] = ['id' => 'Tests\Unit\ATest::testIt', 'kind' => 'failed', 'message' => ''];
        }];
        yield 'a class that failed' => [static function (\GateUnit $unit): void {
            $unit->exit = 1;
            $unit->defects[] = ['id' => 'Tests\Unit\ATest', 'kind' => 'failed', 'message' => ''];
        }];
        yield 'a failure with no name' => [static function (\GateUnit $unit): void {
            $unit->exit = 1;
        }];
        yield 'a process that did not end' => [static function (\GateUnit $unit): void {
            $unit->finished = false;
        }];
    }

    /** @param \Closure(\GateUnit): void $end */
    #[DataProvider('runsThatSayNothing')]
    public function testARunThatDidNotPassLowersNoTime(\Closure $end): void
    {
        $this->times(8.0);
        $unit = $this->unit(1.0, 0.1);
        $end($unit);

        $this->keep($unit);

        self::assertSame(8.0, $this->seconds());
    }

    public function testTheTimesOfTheGateBeforeAreTakenOver(): void
    {
        \GateFile::write($this->tree . '/state/class-times.json', [self::CLASS_FILE => 4.5]);

        self::assertSame(4.5, $this->seconds());
    }

    private function seconds(): ?float
    {
        return new \GateTests($this->tree, $this->tree . '/work', $this->tree . '/state')->seconds(self::CLASS_FILE);
    }

    /** @param float|array{float,float}|null $known */
    private function times(float|array|null $known): void
    {
        $times = [];
        for ($i = 0; $i < 40; $i++) {
            $times["tests/Unit/F{$i}Test.php"] = 0.25;
        }
        \GateFile::write($this->tree . '/state/quiet-times.json', $times + ($known === null ? [] : [self::CLASS_FILE => $known]));
    }

    /** A group whose other classes took their time a number of times over. */
    private function unit(float $slowness, ?float $took = null): \GateUnit
    {
        $files = array_map(static fn(int $i): string => "tests/Unit/F{$i}Test.php", range(0, 39));
        $unit = new \GateUnit('a', [], $this->tree . '/work', [...($took === null ? [] : [self::CLASS_FILE]), ...$files]);
        $unit->finished = true;
        $unit->exit = 0;
        foreach ($files as $file) {
            $unit->classes[$this->tree . '/' . $file] = 0.25 * $slowness;
        }
        if ($took !== null) {
            $unit->classes[$this->tree . '/' . self::CLASS_FILE] = $took;
        }

        return $unit;
    }

    private function keep(\GateUnit $unit, bool $changed = false): void
    {
        new \GateTests($this->tree, $this->tree . '/work', $this->tree . '/state')->keepTimes([$unit], $changed ? [self::CLASS_FILE => 'M'] : []);
    }
}
