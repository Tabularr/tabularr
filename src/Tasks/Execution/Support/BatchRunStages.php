<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Core\Progress\SimpleStageReporter;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;

/**
 * Reports file processing and the optional updates between title batches.
 */
final class BatchRunStages
{
    public const string FIND = 'find';
    public const string MATCH = 'match';
    public const string PROCESS = 'process';
    public const string CONNECTIONS = 'connections';
    public const string FINISH = 'finish';

    private readonly SimpleStageReporter $stages;

    /** Discovery is announced once per batch, and only the first announcement moves the list. */
    private bool $discovered = false;

    /** How many files the run had worked through, and of how many, when it last said so. */
    private int $progressedDone = 0;

    private int $progressedTotal = 0;

    /** The run's line once every file was worked through, while its results are written. */
    public const string FINALIZING_LINE = 'Task processing is complete. Finalizing the task.';

    public function __construct(bool $askConnections = false)
    {
        $definitions = [
            ['id' => self::FIND, 'label' => 'Find files'],
            ['id' => self::MATCH, 'label' => 'Match input rules'],
            ['id' => self::PROCESS, 'label' => 'Process files'],
        ];
        if ($askConnections) {
            $definitions[] = ['id' => self::CONNECTIONS, 'label' => 'Ask Connections to Rescan'];
        }
        $definitions[] = ['id' => self::FINISH, 'label' => 'Finish'];
        $this->stages = SimpleStageReporter::declare($definitions);
        $this->stages->activate(self::FIND);
    }

    /**
     * Whether a stored stage list is a batch run's that had not finished finding its files: its
     * Find Files stage did not end. The run writes its list of files while that stage is still on,
     * so the Task Monitor shows none of the list then, and a run that ended there keeps none of it.
     * A stage list of another kind of run, or none, answers false.
     */
    public static function stillFindingFiles(StageSnapshot $snapshot): bool
    {
        foreach ($snapshot->stages as $stage) {
            if ($stage->key === self::FIND) {
                return $stage->state !== StageState::Done && $stage->state !== StageState::Skipped;
            }
        }

        return false;
    }

    /** Discovery has found the files and applied the input rules. */
    public function discovered(): void
    {
        if ($this->discovered) {
            return;
        }
        $this->discovered = true;
        $this->stages->complete(self::FIND);
        $this->stages->activate(self::MATCH);
        $this->stages->complete(self::MATCH);
        $this->stages->activate(self::PROCESS);
    }

    /** One more file of the run has been worked through. */
    public function progressed(int $current, int $total): void
    {
        $this->progressedDone = $current;
        $this->progressedTotal = $total;
        $this->stages->advance(self::PROCESS, $current, $total);
    }

    /** The row can run again after the next title finishes processing. */
    public function updateStarted(string $titlePath): void
    {
        $this->stages->activate(self::CONNECTIONS, basename($titlePath));
    }

    /**
     * The end of the run waits for a server to list the moved titles before their metadata
     * refreshes, so the step names no title folder, and the run's line says what it waits for.
     */
    public function updateWaits(): void
    {
        $this->stages->activate(self::CONNECTIONS);
    }

    public function updateFinished(): void
    {
        $this->stages->complete(self::CONNECTIONS);
    }

    /**
     * Every file has been worked through, and the run's results are being written. A run where
     * `$failed` files failed ends Process Files with errors, with its count saying how many of the
     * files it worked through held, because a check mark says every file was worked through
     * without a problem.
     */
    public function processed(int $failed): void
    {
        if ($failed > 0) {
            if ($this->progressedTotal > 0) {
                $this->stages->advance(self::PROCESS, max(0, $this->progressedDone - $failed), $this->progressedTotal);
            }
            $this->stages->completeWithErrors(self::PROCESS, '');
        } else {
            $this->stages->complete(self::PROCESS);
        }
        foreach ($this->stages->snapshot()->stages as $stage) {
            if ($stage->key === self::CONNECTIONS && $stage->state === StageState::Pending) {
                $this->stages->skip(self::CONNECTIONS);
            }
        }
        $this->stages->activate(self::FINISH);
    }

    /** The run's results are written. */
    public function finished(): void
    {
        $this->stages->complete(self::FINISH);
    }

    public function snapshot(): StageSnapshot
    {
        $snapshot = $this->stages->snapshot();
        $rows = [];
        foreach ($snapshot->stages as $stage) {
            $rows[] = $stage->key === self::CONNECTIONS ? $stage->withElapsedMs(null) : $stage;
        }
        return new StageSnapshot($rows, $snapshot->tail);
    }
}
