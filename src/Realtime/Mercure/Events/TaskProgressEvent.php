<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Core\Logging\LogText;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Task progress and life-cycle event.
 *
 * Published to /tasks and /tasks/{jobId} by every task execution path. It names the task by
 * key and by label. {@see \App\Realtime\Mercure\MercurePublisher} fills an empty label.
 */
final readonly class TaskProgressEvent implements MercureEvent
{
    private const int VERSION = 1;

    /** The field of an event whose run's start moved later, which app/task-activity-refresh and app/widgets read. */
    public const string START_MOVED = 'start_moved';

    /**
     * The field of an event that carries the run's counts so far, as `['done' => 4, 'whole' => 10,
     * 'evaluated' => 3, 'failed' => 1, 'skipped' => 2, 'changed' => 1, 'matched' => 0,
     * 'would_change' => 0]`, where done is the evaluated and the failed items together. From it
     * app/task-activity-refresh writes a running card's results and its bar, and app/task-monitor
     * the monitor's count.
     */
    public const string RESULT_COUNTS = 'result_counts';

    /**
     * @param array<string, mixed> $extra
     */
    private function __construct(
        private int     $jobId,
        private string  $status,
        private int     $percent,
        private string  $message,
        private ?string $currentFile,
        private string  $taskKey,
        private array   $extra,
        private ?int    $mediaFileId,
        private string  $taskLabel,
        private string  $taskIcon = '',
    ) {}

    /**
     * @param array<string, mixed> $extra
     */
    public static function make(
        int     $jobId,
        string  $status,
        int     $percent,
        string  $message,
        ?string $currentFile,
        string  $taskKey,
        array   $extra = [],
        ?int    $mediaFileId = null,
        string  $taskLabel = '',
    ): self {
        // The message names files and folders, and a toast and a desktop notification show it,
        // so a direction override in a name goes out as its escape.
        return new self($jobId, $status, $percent, LogText::directionSafe($message), $currentFile, $taskKey, $extra, $mediaFileId, $taskLabel);
    }

    /**
     * Minimal progress event for job-queued notifications, and for a cancel, which carries
     * the percent the run reached and the last line it wrote, so the Task Monitor keeps saying
     * how far it got. A null message says the status.
     */
    public static function queued(int $jobId, string $taskKey, string $status, int $percent = 0, ?string $message = null): self
    {
        return new self($jobId, $status, max(0, min(100, $percent)), $message ?? 'Job ' . $status . '.', null, $taskKey, [], null, '');
    }

    /**
     * The event of a run that waits in the queue whose start moved later. It carries
     * {@see START_MOVED}, so a page reads its regions again rather than change the run's card in
     * place, because the run may now wait for its start time, which no card and no chip shows.
     */
    public static function startMoved(int $jobId, string $taskKey): self
    {
        return new self($jobId, 'queued', 0, 'Job queued.', null, $taskKey, [self::START_MOVED => true], null, '');
    }

    /** The task's key, which may be empty for an operation that is not a task run. */
    public function taskKey(): string
    {
        return $this->taskKey;
    }

    /** The task's label, or an empty string until the publisher fills it. */
    public function taskLabel(): string
    {
        return $this->taskLabel;
    }

    /** The same event with the task's label and its Font Awesome icon. */
    public function withTask(string $taskLabel, string $taskIcon): self
    {
        return new self($this->jobId, $this->status, $this->percent, $this->message, $this->currentFile, $this->taskKey, $this->extra, $this->mediaFileId, $taskLabel, $taskIcon);
    }

    public function eventType(): string
    {
        return MercureEvents::TASK_PROGRESS;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $base = [
            'version'      => self::VERSION,
            'event_type'   => MercureEvents::TASK_PROGRESS,
            'task_job_id'  => $this->jobId,
            'status'       => $this->status,
            'percent'      => max(0, min(100, $this->percent)),
            'message'      => $this->message,
            'current_file' => $this->currentFile,
            'task_key'     => $this->taskKey,
            'task_label'   => $this->taskLabel,
            'timestamp'    => date(DATE_ATOM),
        ];
        if ($this->taskIcon !== '') {
            $base['task_icon'] = $this->taskIcon;
        }
        if ($this->mediaFileId !== null && $this->mediaFileId > 0) {
            $base['media_file_id'] = $this->mediaFileId;
        }
        return array_merge($base, $this->extra);
    }
}
