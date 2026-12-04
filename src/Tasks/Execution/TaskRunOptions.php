<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\ScriptTaskApi;

/**
 * Per-run holder for a job's merged task options: the task attribute defaults, the preset
 * options and the per-job overrides. The batch adapter seeds it once per job, and a task's
 * `processItem()` reads the options it needs.
 *
 * It is the channel for a task-specific option that is not a CliOptions or
 * OptionSpecRegistry key, such as embed-subtitles' `subtitle_extensions`, which
 * {@see \App\Config\Cli\RunOptions::setScriptDefaults()} drops. Those options are per-run,
 * so they do not belong on {@see \App\Config\Config}, a process-wide singleton a chained
 * worker reuses across jobs. This is their home, on the same shape as
 * {@see \App\Tasks\Plans\TaskPlanRegistry}.
 *
 * It is a DI singleton, so read it live at use time and never latch a value in a
 * constructor. A task is memoized through the container and one worker drains many jobs,
 * because TaskWorkerService::runJob loops on claimNextEligible, so a constructor read
 * freezes the first job's value for every job after it. Injecting this object is fine, and
 * the reads through it are what must stay live.
 *
 * {@see initialize()} replaces prior state fully, so a reused worker cannot leak one job's
 * options into the next.
 */
#[ScriptTaskApi('The only way a task reads its own options.')]
final class TaskRunOptions
{
    /** @var array<string, mixed> */
    private array $options = [];

    /**
     * Seed the options for one run. Fully replaces any prior state.
     *
     * @param array<string, mixed> $options The run's merged options.
     */
    public function initialize(array $options): void
    {
        $this->options = $options;
    }

    /**
     * All of this run's merged options. It is empty when nothing was seeded, and every
     * caller then falls back to its own defaults.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->options;
    }

    /**
     * Read one option, falling back to $default when the run did not carry the key.
     *
     * The per-read $default matters, because absent and false are different. The
     * Task Picker posts an explicit boolean for every checkbox, while a webhook, the API and
     * a preset omit keys entirely, and for an option that defaults to true, reading a
     * missing key as false would turn the feature off.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->options[$key] ?? $default;
    }

    /**
     * Read a `tag-input` option as a clean, lowercased list, the shape every language,
     * extension and format filter wants.
     *
     * The lowercasing is not cosmetic. These lists are compared against track languages and
     * file extensions that are already lowercase, so a user typing "SRT" or "EN" would
     * otherwise match nothing and the run would look clean while doing nothing.
     *
     * An empty result falls back to $default. A filter list is a narrowing, and narrowing to
     * nothing is not what clearing a field says. For
     * {@see \App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles} it would mean keeping no subtitle
     * track at all, which is a data-loss reading of an empty text box. A task that wants no
     * filter reads the raw value with {@see get()} instead.
     *
     * @param list<string> $default
     * @return list<string>
     */
    public function getStringList(string $key, array $default): array
    {
        $raw = $this->options[$key] ?? null;
        if (!is_array($raw)) {
            return $default;
        }

        $values = [];
        foreach ($raw as $item) {
            if (is_scalar($item)) {
                $value = strtolower(trim((string) $item));
                if ($value !== '') {
                    $values[] = $value;
                }
            }
        }

        return $values === [] ? $default : $values;
    }

    /**
     * Read a `tag-input` option whose empty list is a real answer, such as "any level".
     *
     * $default applies only when the run carries no such key. A comma-separated string is
     * split, blanks are dropped, and $lowercase false keeps the case for a value compared
     * case-sensitively, such as a MediaInfo channel layout.
     *
     * @param list<string> $default
     * @return list<string>
     */
    public function getList(string $key, array $default, bool $lowercase = true): array
    {
        if (!array_key_exists($key, $this->options)) {
            return $default;
        }

        $raw = $this->options[$key];
        $items = is_array($raw) ? $raw : explode(',', is_scalar($raw) ? (string) $raw : '');
        $values = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $value = trim((string) $item);
            if ($value !== '') {
                $values[] = $lowercase ? strtolower($value) : $value;
            }
        }

        return $values;
    }
}
