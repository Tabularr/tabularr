<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Progress;

use App\Core\Progress\SimpleStageReporter;
use App\Core\Progress\Stage;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;
use App\Core\Utils\MonotonicClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How long each step of a checklist took, and how that reads.
 *
 * The monitor's stage body is a short list of "label. One word", and with nothing on the
 * right of the row it rendered as a column of text down the left of a dialog several
 * hundred pixels wide. A duration is the honest thing to put there: it is true, it is
 * different on every row, and it answers the question a reader actually opens a finished
 * scan for, which step took the time.
 *
 * Timing lives on the value object and its two producers, so both the server's first
 * paint and the live patches read the same figure. The JS mirror of the formatter is
 * covered in tests/js/task-stage-monitor.test.js.
 */
final class StageDurationTest extends TestCase
{
    //  The label

    /**
     * A checklist is scanned, not measured from: the unit changes with the magnitude so
     * every row is legible at a glance rather than uniformly precise.
     *
     * @return array<string, array{0: ?int, 1: string}>
     */
    public static function labelCases(): array
    {
        return [
            'never timed'      => [null, ''],
            'sub-second'       => [400, '<1s'],
            'exactly a second' => [1000, '1s'],
            'seconds'          => [42_000, '42s'],
            'a minute exactly' => [60_000, '1m 0s'],
            'minutes'          => [192_000, '3m 12s'],
            'an hour exactly'  => [3_600_000, '1h 00m'],
            'hours'            => [3_840_000, '1h 04m'],
            'many hours'       => [19_020_000, '5h 17m'],
        ];
    }

    #[DataProvider('labelCases')]
    public function testTheLabelSaysTheDurationTheWayAReaderWantsIt(?int $elapsedMs, string $expected): void
    {
        self::assertSame($expected, $this->stage(StageState::Done, $elapsedMs)->elapsedLabel());
    }

    /**
     *  `0s` is reserved for nothing: a step that ran and finished inside one tick says
     * `<1s`, and a step nobody timed says nothing at all. Reusing `0s` for either would
     * make the two indistinguishable, and they are opposite claims.
     */
    public function testAnUntimedStepAndAnInstantOneDoNotLookAlike(): void
    {
        self::assertSame('', $this->stage(StageState::Skipped, null)->elapsedLabel());
        self::assertSame('<1s', $this->stage(StageState::Done, 0)->elapsedLabel());
    }

    /** Padded minutes past the hour, because at this length the rows are compared. */
    public function testMinutesPastTheHourAreZeroPadded(): void
    {
        self::assertSame('2h 05m', $this->stage(StageState::Done, 7_500_000)->elapsedLabel());
    }

    //  Round-tripping through the stored snapshot

    /**
     * The checklist is stored as JSON in `jobs.progress_stages_json` and re-read to render a
     * historical job, so a duration that did not survive the trip would be visible only
     * while the run was live, which is the case it is least needed in.
     */
    public function testTheDurationSurvivesTheStoredSnapshot(): void
    {
        $before = new StageSnapshot([$this->stage(StageState::Done, 91_000)], metrics: [['label' => 'Scanned', 'value' => 1200]]);

        $after = StageSnapshot::fromJson((string) json_encode($before->toArray()), $jsonProblem);
        self::assertSame($before->metrics, $after->metrics);

        self::assertSame(91_000, $after->stages[0]->elapsedMs);
    }

    /**
     *  Every checklist written before stages were timed has no such key. Null is the
     * honest reading of that, and the view renders nothing. The alternative, a zero, would
     * caption every row of every pre-existing job with a duration it never measured.
     */
    public function testAChecklistWrittenBeforeStagesWereTimedReadsAsUntimed(): void
    {
        $snapshot = StageSnapshot::fromJson(
            '{"stages":[{"key":"reconcile","label":"Reconcile","state":"done"}],"tail":""}',
            $jsonProblem,
        );

        self::assertNull($snapshot->stages[0]->elapsedMs);
        self::assertSame('', $snapshot->stages[0]->elapsedLabel());
    }

    //  SimpleStageReporter, the other producer

    public function testASimpleReporterTimesEachStepItCompletes(): void
    {
        // activate, complete, activate, complete. One reading each. Then snapshot().
        $clock = new ScriptedClock([0.0, 30.0, 30.0, 95.0, 95.0]);
        $stages = SimpleStageReporter::declare([
            ['id' => 'movies', 'label' => 'Movies'],
            ['id' => 'shows', 'label' => 'TV Shows'],
        ], $clock);

        $stages->activate('movies');
        $stages->complete('movies');
        $stages->activate('shows');
        $stages->complete('shows');

        $byKey = $this->byKey($stages->snapshot());
        self::assertSame('30s', $byKey['movies']->elapsedLabel());
        self::assertSame('1m 5s', $byKey['shows']->elapsedLabel());
    }

    public function testASimpleReporterKeepsTheFinalCounter(): void
    {
        $stages = SimpleStageReporter::declare([['id' => 'files', 'label' => 'Files']]);
        $stages->advance('files', 8, 10);
        $stages->complete('files');

        $stage = $this->byKey($stages->snapshot())['files'];
        self::assertSame(8, $stage->done);
        self::assertSame(10, $stage->total);
    }

    public function testASimpleReporterKeepsACompletedStageNote(): void
    {
        $stages = SimpleStageReporter::declare([['id' => 'connection', 'label' => 'Read connected tags']]);
        $stages->activate('connection');
        $stages->complete('connection', 'Plex Main');

        $stage = $this->byKey($stages->snapshot())['connection'];
        self::assertSame(StageState::Done, $stage->state);
        self::assertSame('Plex Main', $stage->note);
    }

    /** The step in progress reports time so far, recomputed on every snapshot. */
    public function testASimpleReporterTicksTheRunningStep(): void
    {
        $clock = new ScriptedClock([100.0, 112.0, 145.0]);
        $stages = SimpleStageReporter::declare([['id' => 'movies', 'label' => 'Movies']], $clock);

        $stages->activate('movies');

        self::assertSame(12_000, $this->byKey($stages->snapshot())['movies']->elapsedMs);
        self::assertSame(45_000, $this->byKey($stages->snapshot())['movies']->elapsedMs);
    }

    /**
     * "Reached it, nothing to do" is the normal shape for a skip, and such a step is
     * never activated. So there is no start to measure from and nothing to say.
     */
    public function testASkipThatWasNeverStartedHasNoDuration(): void
    {
        $stages = SimpleStageReporter::declare([['id' => 'music', 'label' => 'Music']], new ScriptedClock([5.0]));

        $stages->skip('music', 'no music libraries');

        self::assertNull($this->byKey($stages->snapshot())['music']->elapsedMs);
    }

    /**
     *  A step handed back and forth started when it FIRST started. Re-activating must
     * not restart the clock, or a second pass over the same step would report only its
     * own share and the row would appear to go backwards.
     */
    public function testReactivatingAStepDoesNotRestartItsClock(): void
    {
        $clock = new ScriptedClock([0.0, 20.0, 50.0]);
        $stages = SimpleStageReporter::declare([['id' => 'movies', 'label' => 'Movies']], $clock);

        $stages->activate('movies');
        $stages->activate('movies', 'second pass');

        self::assertSame(50_000, $this->byKey($stages->snapshot())['movies']->elapsedMs);
    }

    /** A step nobody has reached yet is not timed, and must not claim to be. */
    public function testAPendingStepHasNoDuration(): void
    {
        $stages = SimpleStageReporter::declare([['id' => 'movies', 'label' => 'Movies']], new ScriptedClock([7.0]));

        self::assertNull($this->byKey($stages->snapshot())['movies']->elapsedMs);
    }

    private function stage(StageState $state, ?int $elapsedMs): Stage
    {
        return new Stage('reconcile', 'Reconcile', $state, null, null, '', $elapsedMs);
    }

    /** @return array<string, Stage> */
    private function byKey(StageSnapshot $snapshot): array
    {
        $byKey = [];
        foreach ($snapshot->stages as $stage) {
            $byKey[$stage->key] = $stage;
        }

        return $byKey;
    }
}

/**
 * A clock that hands out a scripted list of readings and then repeats its last.
 *
 * Scripted rather than incrementing so a test states the boundaries it cares about; the
 * repeat at the end keeps a stray internal call from walking the clock somewhere the test
 * did not choose.
 */
final class ScriptedClock implements MonotonicClock
{
    private int $index = 0;

    /** @param list<float> $readings */
    public function __construct(private readonly array $readings) {}

    public function now(): float
    {
        $value = $this->readings[$this->index] ?? $this->readings[count($this->readings) - 1];
        $this->index++;

        return $value;
    }
}
