<?php

declare(strict_types=1);

namespace Tests\Integration\Nfo;

use App\Core\Files\NfoWriteGate;
use App\Core\Utils\ResultHandler;
use App\Nfo\Storage\NfoFileRepository;
use App\Scheduling\ScheduleRepository;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Metadata\WriteNfoFiles;
use App\Web\Services\NfoScheduleOffer;
use Tests\Support\Clock\ZonedScheduleClock;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\NfoWriteGates;
use Tests\Support\NfoWriterDatabaseTest;

/** The schedule that keeps written files current is offered once there are some, and runs only once a person adds it. */
final class NfoScheduleOfferTest extends NfoWriterDatabaseTest
{
    private function offer(): NfoScheduleOffer
    {
        $handler = new ResultHandler($this->logger);
        $tasks = new TaskRegistry();

        return new NfoScheduleOffer(
            new NfoFileRepository($this->main, $this->logger, $this->factory),
            FixedLibraryRegistry::of($this->libraries()),
            new ScheduleRepository($this->main, $this->factory, $this->logger, resultHandler: $handler),
            new TaskPresetRepository($this->main, $this->factory, $this->logger, $handler, $tasks),
            $tasks,
            ZonedScheduleClock::in('UTC', '2026-11-25 12:00:00'),
            $handler,
            $this->nfoWriting ? NfoWriteGates::on() : NfoWriteGates::off(),
        );
    }

    /**
     * While Allow Tabularr to Write NFO Files is off, Run Task does not offer the schedule, because the task
     * it would run is refused, and a request to add it adds nothing.
     */
    public function testItIsNotOfferedWhileTheSwitchIsOff(): void
    {
        $this->sonarr();
        $this->write($this->planSeries());
        $this->nfoWriting = false;

        self::assertFalse($this->offer()->isOffered());
        $added = $this->offer()->add();
        self::assertTrue($added->isFailure());
        self::assertSame(NfoWriteGate::taskRefusal('Write NFO Files'), $added->getMessage());
        self::assertSame([], $this->rows('SELECT id FROM schedules WHERE kind = \'user\''));
        self::assertSame([], $this->rows('SELECT id FROM task_presets'));
    }

    public function testItIsOfferedOnceTabularrWroteAFileAndAddsOnlyWhenAsked(): void
    {
        self::assertFalse($this->offer()->isOffered(), 'Nothing is written yet.');
        $this->sonarr();
        $this->write($this->planSeries());
        self::assertTrue($this->offer()->isOffered());
        self::assertSame([], $this->rows('SELECT id FROM schedules WHERE kind = \'user\''), 'Looking adds nothing.');

        $added = $this->offer()->add();
        self::assertTrue($added->isSuccess(), $added->getMessage());
        $schedule = $this->rows('SELECT schedule_name, task_key, target_paths_json, interval_value, interval_unit, anchor_time, run_days, enabled, next_due_at FROM schedules WHERE id = ' . $added->getValue())[0];
        $root = dirname($this->show);
        self::assertSame([
            'schedule_name'     => 'Keep NFO Files Current',
            'task_key'          => (new TaskRegistry())->keyFor(WriteNfoFiles::class),
            'target_paths_json' => json_encode([$root], JSON_UNESCAPED_SLASHES),
            'interval_value'    => 1,
            'interval_unit'     => 'months',
            'anchor_time'       => '03:00',
            'run_days'          => '15',
            'enabled'           => 1,
            'next_due_at'       => '2026-12-15 03:00:00',
        ], $schedule, 'The libraries that hold a file Tabularr wrote, and no other.');
        $preset = $this->rows('SELECT p.preset_name, p.options_json FROM task_presets p JOIN schedule_task_presets sp ON sp.preset_id = p.id WHERE sp.schedule_id = ' . $added->getValue());
        self::assertSame([['preset_name' => 'Rewrite Own Files', 'options_json' => '{"rewrite_own_files_only":true,"refresh_media_servers":true}']], $preset);
        self::assertFalse($this->offer()->isOffered(), 'A schedule of the task is there.');
    }
}
