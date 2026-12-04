<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;

/**
 * The part of an Apply that one task carries out: the sources of one kind, the plan built
 * from them or the paths the task takes, and, once launched, the task's job or the reason
 * the launch failed.
 *
 * `targetCount` counts what the task processes and what step 2 names in its footer: videos
 * for embedded sources and files for external ones, unless `countsVideos` says otherwise.
 * A route with no plan launches on `targetPaths`.
 */
final readonly class SubtitleApplyRoute
{
    /**
     * @param list<string> $sourceKeys
     * @param array<string, mixed> $plan
     * @param array<int|string, mixed>|null $job
     * @param list<string> $targetPaths
     */
    public function __construct(
        public SubtitleOrigin $kind,
        public string         $taskKey,
        public string         $taskLabel,
        public array          $sourceKeys,
        public int            $targetCount,
        public array          $plan,
        public ?array         $job = null,
        public string         $error = '',
        public array          $targetPaths = [],
        public ?bool          $countsVideos = null,
    ) {}

    /** @param array<int|string, mixed> $job */
    public function launched(array $job): self
    {
        return new self($this->kind, $this->taskKey, $this->taskLabel, $this->sourceKeys, $this->targetCount, $this->plan, $job, '', $this->targetPaths, $this->countsVideos);
    }

    public function failed(string $error): self
    {
        return new self($this->kind, $this->taskKey, $this->taskLabel, $this->sourceKeys, $this->targetCount, $this->plan, null, $error, $this->targetPaths, $this->countsVideos);
    }

    /** Whether `targetCount` counts videos rather than subtitle files. */
    public function targetsVideos(): bool
    {
        return $this->countsVideos ?? $this->kind === SubtitleOrigin::Embedded;
    }

    /** @return list<string> */
    private function laneTargetPaths(): array
    {
        if ($this->plan === []) {
            return $this->targetPaths;
        }
        $entries = $this->plan['entries'] ?? [];
        if (!is_array($entries)) {
            return [];
        }
        $paths = [];
        foreach ($entries as $entry) {
            if (is_array($entry) && is_string($entry['path'] ?? null) && $entry['path'] !== '') {
                $paths[] = $entry['path'];
            }
        }
        return $paths;
    }

    /** @return array{kind: string, task_key: string, task_label: string, sources: list<string>, target_count: int, job: array<int|string, mixed>|null, error: string, target_paths: list<string>} */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'task_key' => $this->taskKey,
            'task_label' => $this->taskLabel,
            'sources' => $this->sourceKeys,
            'target_count' => $this->targetCount,
            'job' => $this->job,
            'error' => $this->error,
            'target_paths' => $this->laneTargetPaths(),
        ];
    }
}
