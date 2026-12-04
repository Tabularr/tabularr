<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaTable\Fields\TaskResultFields;
use App\Tasks\Jobs\TaskJob;

/**
 * How a run's results read: the task's result profile, its words, its results view layout and
 * whether that view lists the run's removed files.
 *
 * A launch stores the task's snapshot in `jobs.result_snapshot_json`, so a later change to the
 * task's `#[Task]` attribute leaves an older run reading as it ran.
 */
final readonly class TaskResultSnapshot
{
    /** The keys of the stored `words` object beside the `TaskResultWording::WORD_*` keys. */
    private const string WORD_PROCESSED = 'processed';
    private const string WORD_CHANGED = 'changed';

    /** The key of the stored flag that the results view lists removed files. */
    private const string LISTS_REMOVED_FILES = 'lists_removed_files';

    /** @param list<array{column?: string, result?: string, sort?: 'asc'|'desc'}> $layout */
    public function __construct(
        public TaskResultProfile $profile,
        public TaskResultWording $wording,
        public array             $layout = [],
        public bool              $listsRemovedFiles = false,
    ) {}

    /** The defaults of a profile, with no layout. */
    public static function forProfile(TaskResultProfile $profile): self
    {
        return new self($profile, TaskResultWording::forProfile($profile));
    }

    /**
     * The snapshot a run reads with. A run launched before the snapshot existed reads its
     * task's current one, and a run of a task no longer registered reads the Mutation defaults.
     */
    public static function ofJob(TaskJob $job, ?self $current): self
    {
        return $job->resultSnapshot ?? $current ?? self::forProfile(TaskResultProfile::Mutation);
    }

    /**
     * The sort a results view opens with when the reader chose none: the first layout entry
     * that names a result column and a direction, as `['task_result.priority', 'asc']`.
     *
     * @return array{0: string, 1: 'asc'|'desc'}|null
     */
    public function defaultSort(): ?array
    {
        foreach ($this->layout as $entry) {
            if (isset($entry['result'], $entry['sort'])) {
                return [TaskResultFields::SOURCE . '.' . $entry['result'], $entry['sort']];
            }
        }

        return null;
    }

    /** The words of a finder run, which add the Result column, or null for any other run. */
    public function finderWording(): ?TaskResultWording
    {
        return $this->profile === TaskResultProfile::Finder ? $this->wording : null;
    }

    /**
     * The task monitor's definition array with this run's profile, words and layout in place
     * of the task's current ones.
     *
     * @param array<array-key, mixed> $definition
     * @return array<array-key, mixed>
     */
    public function overDefinitionArray(array $definition): array
    {
        $definition['result_profile'] = $this->profile->value;
        $definition['change_verb'] = $this->wording->changed;
        $definition['processed_verb'] = $this->wording->processed;
        $definition['result_words'] = $this->wording->declaredWords();
        $definition['result_layout'] = $this->layout;

        return $definition;
    }

    /**
     * The stored shape. The words are resolved, so a reader never applies today's defaults.
     *
     * @return array{profile: string, words: array<string, string>, layout: list<array{column?: string, result?: string, sort?: 'asc'|'desc'}>, lists_removed_files?: true}
     */
    public function toArray(): array
    {
        $stored = [
            'profile' => $this->profile->value,
            'words'   => [
                self::WORD_PROCESSED => $this->wording->processed,
                self::WORD_CHANGED   => $this->wording->changed,
            ] + $this->wording->declaredWords(),
            'layout'  => $this->layout,
        ];
        if ($this->listsRemovedFiles) {
            $stored[self::LISTS_REMOVED_FILES] = true;
        }

        return $stored;
    }

    /**
     * Decodes `jobs.result_snapshot_json`. A missing value is null, and a malformed one is
     * null with `$problem` saying why. The words resolve as the task's did, so a blank word
     * reads its profile's default and a finder's change verb is its match word.
     */
    public static function fromStored(mixed $value, ?string &$problem): ?self
    {
        $problem = null;
        $s = is_scalar($value) ? (string) $value : '';
        if (trim($s) === '') {
            return null;
        }
        $decoded = Json::decodeValue($s, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $problem = $jsonError ?? 'Expected an object.';
            return null;
        }
        $profile = TaskResultProfile::tryFrom(Cast::toString($decoded['profile'] ?? ''));
        if ($profile === null) {
            $problem = 'Unknown result profile.';
            return null;
        }

        $words = is_array($decoded['words'] ?? null) ? $decoded['words'] : [];
        $resultWords = [];
        foreach (TaskResultWording::DECLARED_KEYS as $key) {
            $resultWords[$key] = Cast::toString($words[$key] ?? '');
        }
        $wording = TaskResultWording::forProfile(
            $profile,
            Cast::toString($words[self::WORD_CHANGED] ?? ''),
            Cast::toString($words[self::WORD_PROCESSED] ?? ''),
            $resultWords,
        );

        $layout = [];
        foreach (is_array($decoded['layout'] ?? null) ? $decoded['layout'] : [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $item = [];
            foreach (['column', 'result'] as $key) {
                $name = trim(Cast::toString($entry[$key] ?? ''));
                if ($name !== '') {
                    $item[$key] = $name;
                }
            }
            $sort = Cast::toString($entry['sort'] ?? '');
            if ($item !== [] && ($sort === 'asc' || $sort === 'desc')) {
                $item['sort'] = $sort;
            }
            if ($item !== []) {
                $layout[] = $item;
            }
        }

        return new self($profile, $wording, $layout, ($decoded[self::LISTS_REMOVED_FILES] ?? false) === true);
    }
}
