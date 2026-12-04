<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Config\SettingsRegistry;
use App\Core\Utils\PathNormalizer;

/**
 * The per-folder trailing debounce for watch-triggered scans. A burst of events on one title
 * folder, from a multi-file copy or an extraction, collapses to a single scan fired once the
 * folder has been quiet for {@see $debounceSeconds}.
 *
 * The clock is injected, because the caller passes `now` as fractional monotonic seconds, so this holds no
 * timer and never sleeps and the {@see WatchDuty} loop drives time. Every path is therefore
 * unit-testable with a fake clock.
 *
 * The pending map makes it stateful per watcher run, so the runner constructs one with `new`
 * rather than sharing a DI singleton.
 */
final class WatchDebouncer
{
    /** @var array<string, float> The folder maps to its monotonic due time. */
    private array $pending = [];

    public function __construct(
        private int $debounceSeconds = SettingsRegistry::WATCH_DEBOUNCE_SECONDS,
    ) {}

    /**
     * Replaces the quiet period used by subsequent {@see touch()} calls. An already-pending
     * folder keeps the due time it was armed with.
     */
    public function setDebounceSeconds(int $seconds): void
    {
        $this->debounceSeconds = max(1, $seconds);
    }

    /** Arms the debounce window for a folder, so it becomes due $debounceSeconds from now. */
    public function touch(string $folder, float $now): void
    {
        $this->pending[$folder] = $now + $this->debounceSeconds;
    }

    /**
     * The folders whose debounce window has elapsed, removed from the pending set as they are
     * returned, so each fires once per quiet period.
     *
     * @return list<string>
     */
    public function due(float $now): array
    {
        $due = [];
        foreach ($this->pending as $folder => $dueAt) {
            if ($dueAt <= $now) {
                $due[] = $folder;
            }
        }
        foreach ($due as $folder) {
            unset($this->pending[$folder]);
        }
        return $due;
    }

    /**
     * The pending folders that are $root itself or sit beneath it, for the runner's
     * storm-coalescing check.
     *
     * @return list<string>
     */
    public function pendingUnder(string $root): array
    {
        $matches = [];
        foreach (array_keys($this->pending) as $folder) {
            if (PathNormalizer::isDescendantOrSelf($folder, $root)) {
                $matches[] = $folder;
            }
        }
        return $matches;
    }

    /**
     * Drops specific folders from the pending set without firing them, which is what coalescing
     * a storm of sub-folders into one parent scan needs.
     *
     * @param list<string> $folders
     */
    public function forget(array $folders): void
    {
        foreach ($folders as $folder) {
            unset($this->pending[$folder]);
        }
    }
}
