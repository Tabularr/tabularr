<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Config\SettingsRegistry;
use App\Tasks\Execution\BackgroundTaskTurns;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Which tasks wait for memory and since when, as two processes read it from one file. */
final class BackgroundTaskTurnsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path;
    private int $now = 1_800_000_000;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('turns') . '/runtime/' . BackgroundTaskTurns::FILE_NAME;
    }

    public function testAnotherProcessReadsWhoWaitsTheLongestFirst(): void
    {
        $runner = $this->turns();
        self::assertSame(0, $runner->wait('posters', false));
        $this->now += 60;
        $runner->wait('speech', true);
        self::assertSame(60, $runner->wait('posters', false));

        self::assertSame([
            'posters' => ['waited' => 60, 'forAPerson' => false],
            'speech' => ['waited' => 0, 'forAPerson' => true],
        ], $this->turns()->waiting());
    }

    /** The work a task waited to do can be gone since, so a wait nobody asks for again ends by itself. */
    public function testAWaitThatIsNotAskedForAgainEnds(): void
    {
        $this->turns()->wait('posters', false);
        $this->now += SettingsRegistry::BACKGROUND_TASK_WAIT_FRESH_SECONDS + 1;

        self::assertSame([], $this->turns()->waiting());
    }

    public function testATaskThatAsksAgainAfterARestartKeepsItsPlace(): void
    {
        $this->turns()->wait('posters', false);
        $this->now += SettingsRegistry::BACKGROUND_TASK_WAIT_KEPT_SECONDS;
        self::assertSame(SettingsRegistry::BACKGROUND_TASK_WAIT_KEPT_SECONDS, $this->turns()->wait('posters', false));

        $this->now += SettingsRegistry::BACKGROUND_TASK_WAIT_KEPT_SECONDS + 1;
        self::assertSame(0, $this->turns()->wait('posters', false), 'A wait given up long ago begins anew.');
    }

    public function testAStartEndsTheWaitAndAWaitEndsTheStart(): void
    {
        $turns = $this->turns();
        $turns->wait('posters', false);
        $turns->start('posters', true, false);
        $this->now += 5;
        self::assertSame([], $turns->waiting());
        self::assertSame(['posters' => ['ago' => 5, 'aTurn' => true, 'forAPerson' => false]], $turns->starts());

        $turns->wait('posters', false);
        self::assertSame([], $turns->starts());
    }

    public function testAnOrdinaryStartWithNoTaskWaitingWritesNothing(): void
    {
        $this->turns()->start('posters', false, false);

        self::assertFileDoesNotExist($this->path);
    }

    public function testAClockThatWasSetBackCountsNoTimeFromTheFuture(): void
    {
        $this->turns()->wait('posters', false);
        $this->now -= 3_600;

        self::assertSame(['posters' => ['waited' => 0, 'forAPerson' => false]], $this->turns()->waiting());
    }

    public function testAFileThatCannotBeReadLeavesNoTaskWaiting(): void
    {
        mkdir(dirname($this->path));
        file_put_contents($this->path, '{"waiting": [');

        self::assertSame([], $this->turns()->waiting());
        self::assertSame(0, $this->turns()->wait('posters', false));
        self::assertSame(['posters'], array_keys($this->turns()->waiting()));
    }

    private function turns(): BackgroundTaskTurns
    {
        return new BackgroundTaskTurns($this->path, fn(): int => $this->now);
    }
}
