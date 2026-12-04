<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Process\ProcessProbeTime;
use PHPUnit\Framework\TestCase;

/**
 * The questions of one check share its time: a question answered in time gives its answer, one
 * that finds no time left or is cut short gives null, and a host that answers without a program
 * spends nothing. A clock that the probes move stands in for programs that take seconds.
 */
final class ProcessProbeTimeTest extends TestCase
{
    private float $now = 0.0;

    /** @var list<string> */
    private array $asked = [];

    public function testAQuestionAnsweredInTimeGivesItsAnswer(): void
    {
        $time = $this->probeTime(5.0, listingTakes: 0.5, listingSays: true, markTakes: 0.8, markSays: 'windows:7');

        self::assertSame(ProcessPresence::Running, $time->presence(new ProcessIdentity(7, 'windows:7'), true));
        self::assertSame(ProcessPresence::Gone, $time->presence(new ProcessIdentity(7, 'windows:6'), true));
        self::assertSame(['tasklist 7', 'powershell 7', 'powershell 7'], $this->asked, 'The answer of tasklist is kept for the rest of the check.');
    }

    public function testAProcessThatTasklistDoesNotListIsGoneWithoutAskingForItsMark(): void
    {
        $time = $this->probeTime(5.0, listingTakes: 0.5, listingSays: false, markTakes: 0.8, markSays: null);

        self::assertSame(ProcessPresence::Gone, $time->presence(new ProcessIdentity(7, 'windows:7'), true));
        self::assertSame(['tasklist 7'], $this->asked);
    }

    public function testAQuestionCutShortByTheSharedTimeGivesNull(): void
    {
        $time = $this->probeTime(5.0, listingTakes: 2.8, listingSays: true, markTakes: 5.2, markSays: null);

        self::assertNull($time->presence(new ProcessIdentity(7, 'windows:7'), true));
        self::assertEqualsWithDelta(5.0, $this->now, 0.001);
        self::assertNull($time->presence(new ProcessIdentity(8, 'windows:8'), false), 'No time is left, so nothing is asked.');
        self::assertSame(['tasklist 7', 'powershell 7'], $this->asked);
    }

    public function testAQuestionThatRunsOutItsOwnLimitAnswersAsItsProgramReadsNoAnswer(): void
    {
        $time = $this->probeTime(60.0, listingTakes: 0.1, listingSays: true, markTakes: 9.0, markSays: null);

        self::assertSame(ProcessPresence::Unconfirmed, $time->presence(new ProcessIdentity(7, 'windows:7'), true));
    }

    public function testAHostThatAnswersWithoutAProgramSpendsNothing(): void
    {
        $time = new ProcessProbeTime(
            0.0,
            static fn(int $pid): bool => true,
            fn(int $pid, float $limit): bool => self::fail('tasklist was started'),
            static fn(int $pid): string => 'windows:' . $pid,
            fn(int $pid, float $limit): ?string => self::fail('PowerShell was started'),
            fn(): float => $this->now,
        );

        self::assertSame(ProcessPresence::Running, $time->presence(new ProcessIdentity(7, 'windows:7'), true));
    }

    private function probeTime(float $seconds, float $listingTakes, bool $listingSays, float $markTakes, ?string $markSays): ProcessProbeTime
    {
        return new ProcessProbeTime(
            $seconds,
            static fn(int $pid): ?bool => null,
            function (int $pid, float $limit) use ($listingTakes, $listingSays): bool {
                $this->asked[] = 'tasklist ' . $pid;
                $this->now += min($listingTakes, $limit);

                return $listingSays;
            },
            static fn(int $pid): ?string => null,
            function (int $pid, float $limit) use ($markTakes, $markSays): ?string {
                $this->asked[] = 'powershell ' . $pid;
                $this->now += min($markTakes, $limit);

                return $markTakes > $limit ? null : $markSays;
            },
            fn(): float => $this->now,
        );
    }
}
