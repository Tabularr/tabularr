<?php

declare(strict_types=1);

namespace App\Tasks\Execution\History;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;

/**
 * How many things ended in each task monitor tab, with those still waiting or in flight apart.
 *
 * A unit row keeps one for its files in `runtime.job_data_groups.counts_json`, which its text
 * reads as "19 renamed, 1 failed", and a run that reports by season or title keeps one for its
 * units in `jobs.unit_counts_json`, which its chips, headline and history read. Each resolved
 * thing counts in exactly one tab, so the tabs add up to the total less the pending ones.
 */
final readonly class OutcomeTally
{
    /** The key of the things still queued or in flight. */
    public const string PENDING = 'pending';

    /** @param array<string, int> $counts by TaskMonitorTab value, never All, and {@see PENDING} */
    public function __construct(public array $counts = []) {}

    /** The tally with `$count` more in `$tab`, or pending for null. */
    public function plus(?TaskMonitorTab $tab, int $count = 1): self
    {
        $key = $tab === null || $tab === TaskMonitorTab::All ? self::PENDING : $tab->value;
        $counts = $this->counts;
        $counts[$key] = ($counts[$key] ?? 0) + $count;

        return new self($counts);
    }

    /** How many ended in `$tab`, or every one for All. */
    public function of(TaskMonitorTab $tab): int
    {
        return $tab === TaskMonitorTab::All ? $this->total() : max(0, $this->counts[$tab->value] ?? 0);
    }

    /** How many are still queued or in flight. */
    public function pending(): int
    {
        return max(0, $this->counts[self::PENDING] ?? 0);
    }

    /** How many there are, pending ones included. */
    public function total(): int
    {
        return array_sum(array_map(static fn(int $count): int => max(0, $count), $this->counts));
    }

    /** How many have ended. */
    public function resolved(): int
    {
        return $this->total() - $this->pending();
    }

    /**
     * The count behind each tab, as the task monitor's chips read them.
     *
     * @return array<string, int> keyed by TaskMonitorTab value, every tab present
     */
    public function tabCounts(): array
    {
        $tabs = [];
        foreach (TaskMonitorTab::cases() as $tab) {
            $tabs[$tab->value] = $this->of($tab);
        }

        return $tabs;
    }

    /**
     * The mix in a person's words, the worst first, as "19 renamed, 1 failed". `$label` words each
     * tab in the task's own words, and a tab it words as null is left out.
     *
     * @param callable(TaskMonitorTab): ?string $label
     */
    public function mix(callable $label): string
    {
        $parts = [];
        foreach (ReportUnitState::WORST_FIRST as $tab) {
            $count = $this->of($tab);
            $word = $count > 0 ? $label($tab) : null;
            if ($word !== null && $word !== '') {
                $parts[] = CountFormatter::format($count) . ' ' . $word;
            }
        }
        if ($this->pending() > 0) {
            $parts[] = CountFormatter::format($this->pending()) . ' waiting';
        }

        return implode(', ', $parts);
    }

    /** The stored shape, which leaves out every tab with none. */
    public function toJson(): string
    {
        return Json::encodeStored(array_filter($this->counts, static fn(int $count): bool => $count > 0)) ?? '{}';
    }

    /** Decodes a stored tally. A missing or malformed value is an empty tally. */
    public static function fromStored(mixed $value): self
    {
        $text = is_string($value) ? $value : '';
        if (trim($text) === '') {
            return new self();
        }
        $decoded = Json::decodeValue($text, $error);
        if ($error !== null || !is_array($decoded)) {
            return new self();
        }
        $counts = [];
        $known = [...array_map(static fn(TaskMonitorTab $tab): string => $tab->value, TaskMonitorTab::cases()), self::PENDING];
        foreach ($decoded as $key => $count) {
            if (is_string($key) && $key !== TaskMonitorTab::All->value && in_array($key, $known, true)) {
                $counts[$key] = max(0, Cast::toInt($count));
            }
        }

        return new self($counts);
    }
}
