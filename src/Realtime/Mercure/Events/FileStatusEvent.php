<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Events;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;

/**
 * Batched status update for many file ids.
 *
 * A scan publishes it to the media-rows topic on a fixed interval, and a task publishes it per
 * flush. A scan chunks the payload at 5000 file_ids per publish to bound the request size.
 *
 * Each names the run it belongs to, and the browser draws no status for an event that names
 * none. A task's run is `task_job_id`, which the task monitor filters by. A scan's run is
 * `scan_job_id`, so an open monitor of that scan is not asked to refresh its file list by it.
 *
 * A scan says what it did once for all the files, as `reason`. A task's files each have their own
 * reason, keyed by file id in `reasons`, so a batch stays one event.
 *
 * @phpstan-type FileIdList list<int>
 */
final readonly class FileStatusEvent implements MercureEvent
{
    private const int VERSION = 1;

    /**
     * @param list<int> $fileIds
     * @param array<int, string> $reasons
     */
    private function __construct(
        private string $status,
        private array  $fileIds,
        private ?int   $taskJobId = null,
        private string $lane = 'unchanged',
        private string $reason = '',
        private ?string $scanJobId = null,
        private array  $reasons = [],
    ) {}

    /**
     * @param list<int> $fileIds
     * @param array<int, string> $reasons Why the run left each file, by its id.
     */
    public static function forTask(string $status, array $fileIds, int $taskJobId, string $lane = 'unchanged', array $reasons = []): self
    {
        return new self($status, $fileIds, $taskJobId, $lane, reasons: $reasons);
    }

    /**
     * @param list<int> $fileIds
     * @param string $reason What the scan did to each of the files.
     */
    public static function forScan(string $status, array $fileIds, string $scanJobId, string $reason = ''): self
    {
        return new self($status, $fileIds, null, $status, $reason, $scanJobId);
    }

    public function eventType(): string
    {
        return MercureEvents::FILE_STATUS;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $payload = [
            'version'    => self::VERSION,
            'event_type' => MercureEvents::FILE_STATUS,
            'status'     => $this->status,
            'lane'       => $this->lane,
            'reason'     => $this->reason,
            'file_ids'   => $this->fileIds,
            'timestamp'  => date(DATE_ATOM),
        ];
        if ($this->reasons !== []) {
            $payload['reasons'] = $this->reasons;
        }
        if ($this->taskJobId !== null) {
            $payload['task_job_id'] = $this->taskJobId;
        }
        if ($this->scanJobId !== null) {
            $payload['scan_job_id'] = $this->scanJobId;
        }

        return $payload;
    }
}
