<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Gate\LandsInARepository;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/** What a landing says of how long it still takes, and when it says that it may be stuck. */
final class GateProgressTest extends TestCase
{
    use LandsInARepository;

    private const float NOW = 1_800_000_000.0;

    /** @return iterable<string, array{string, array<string,float>, int, string, float|null}> phase, seconds of the steps before, seconds of the phase, what it says, and what is left */
    public static function moments(): iterable
    {
        yield 'every step is ahead' => ['preparing', [], 0, 'about 16 min left', 960.0];
        yield 'the preparing took longer than usual, which is no longer ahead' => ['checks', ['preparing' => 90.0], 0, 'about 15 min left', 900.0];
        yield 'the middle of the checks' => ['checks', ['preparing' => 60.0], 540, 'about 6 min left', 360.0];
        yield 'the checks went on after a failure ran again' => ['checks', ['preparing' => 60.0, 'checks' => 300.0, 'failures' => 40.0], 300, 'about 5 min left', 300.0];
        yield 'the last seconds' => ['moving develop', ['preparing' => 60.0, 'checks' => 100.0], 0, 'less than a minute left', 0.0];
        yield 'the checks take longer than usual' => ['checks', ['preparing' => 60.0], 1080, 'less than a minute left, and this step has run 3 min 0 s longer than it usually does', 0.0];
        yield 'twice the longest and five minutes more' => ['checks', ['preparing' => 60.0], 2401, 'this step has run for 40 min 1 s, and the longest on record took 20 min 0 s, so the landing may be stuck', null];
        yield 'twice the longest of a short step is not long yet' => ['preparing', [], 200, 'about 15 min left, and this step has run 2 min 20 s longer than it usually does', 900.0];
    }

    /** @param array<string,float> $before */
    #[DataProvider('moments')]
    public function testTheTimeLeftIsThatOfTheStepsAhead(string $phase, array $before, int $in, string $says, ?float $left): void
    {
        $history = [
            self::landed(60, 900),
            self::landed(50, 1200),
            self::landed(70, 800),
            // One that a person stopped may have been stuck, so its hours say nothing.
            ['result' => 'stopped', 'seconds' => 9000, 'steps' => ['preparing' => 60.0, 'checks' => 8940.0]],
        ];
        $run = ['started_at' => self::NOW - 5000, 'phase' => $phase, 'phase_at' => self::NOW - $in, 'steps' => $before];

        $progress = \GateProgress::of($run, $history, self::NOW);

        self::assertSame($says, $progress['says']);
        self::assertSame($left, $progress['left']);
        self::assertSame($left === null, $progress['stuck']);
    }

    /** The landings of an older gate kept no steps, so only the whole of a landing is known. */
    public function testWithoutStepsOnRecordTheLandingAsAWholeSaysHowLongIsLeft(): void
    {
        $history = [['result' => 'landed', 'seconds' => 900], ['result' => 'rejected', 'seconds' => 100]];
        $after = static fn(int $seconds): string => \GateProgress::of(['started_at' => self::NOW - $seconds, 'phase' => 'checks', 'phase_at' => self::NOW], $history, self::NOW)['says'];

        self::assertSame('about 10 min left', $after(300));
        self::assertSame('this landing has run for 45 min 0 s, and the longest on record took 15 min 0 s, so the landing may be stuck', $after(2700));
        self::assertSame(['left' => null, 'says' => '', 'stuck' => false], \GateProgress::of(['started_at' => self::NOW, 'phase' => 'checks', 'phase_at' => self::NOW], [], self::NOW));
    }

    /** What the merge is checked out for once the checks have begun is a failure that runs again. */
    public function testAPhaseBelongsToItsStep(): void
    {
        self::assertSame('preparing', \GateProgress::stepOf('checking out the merge', []));
        self::assertSame('failures', \GateProgress::stepOf('checking out the merge', ['preparing' => 60.0, 'checks' => 100.0]));
        self::assertSame('failures', \GateProgress::stepOf('running again alone: a test', ['preparing' => 60.0]));
        self::assertSame('moving', \GateProgress::stepOf('moving master', ['checks' => 100.0]));
    }

    public function testStatusAndTheLandingsOwnLogSayHowLongIsLeftAndWhenEachTurnComes(): void
    {
        \GateFile::append($this->state('history.jsonl'), ['at' => '2026-12-01T00:00:00+00:00', 'branch' => 'earlier', 'text' => ''] + self::landed(60, 900));
        $this->branch('slow', ['tests/Unit/TwoTest.php' => "<?php // SLEEPS\n"]);
        $this->branch('second', ['src/B.php' => "<?php\n"]);
        $this->branch('third', ['src/C.php' => "<?php\n"]);
        $slow = $this->start('slow', '--no-verify');
        $this->waitFor($this->root . '/asleep');
        $second = $this->start('second', '--no-verify');
        $this->waitForTickets('queue', 2);
        $third = $this->start('third', '--no-verify');
        $this->waitForTickets('queue', 3);
        $until = microtime(true) + 60;
        do {
            $status = str_replace("\r", '', $this->gate('status')['out']);
        } while (!str_contains($status, 'parts done') && microtime(true) < $until);
        touch($this->root . '/wake');

        self::assertSame([0, 0, 0], [proc_close($slow), proc_close($second), proc_close($third)]);
        self::assertMatchesRegularExpression('/^Landing  slow, for .*: checks, .*\n         about 1[0-5] min left\n         \d+ of \d+ parts done, [1-9]\d* running\n/m', $status);
        self::assertMatchesRegularExpression('/^  1\. second, .*, its turn in about 1[0-5] min\n  2\. third, .*, its turn in about (2\d|3[01]) min\n/m', $status);
        $log = str_replace("\r", '', (string) file_get_contents($this->root . '/slow.out'));
        self::assertMatchesRegularExpression('/^gate: preparing, about 16 min left\.\n(.*\n)*gate: checks, about 15 min left\.\n(.*\n)*gate: moving develop, less than a minute left\.\n/m', $log);
        $kept = \GateFile::tail($this->state('history.jsonl'), 3)[0]['steps'] ?? null;
        self::assertIsArray($kept);
        self::assertSame(['preparing', 'checks', 'moving'], array_keys($kept));
    }

    /** @return array{result: string, seconds: float, steps: array<string,float>} */
    private static function landed(float $preparing, float $checks): array
    {
        return ['result' => 'landed', 'seconds' => $preparing + $checks, 'steps' => ['preparing' => $preparing, 'checks' => $checks, 'moving' => 0.0]];
    }
}
