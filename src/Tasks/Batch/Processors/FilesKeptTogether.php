<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

/**
 * The groups of files a run works in one batch, see
 * {@see \App\Tasks\Batch\Contracts\KeepsFilesTogetherInterface}.
 *
 * A group's files can be in batches of their own, as in a run of one file a batch, or as videos directly
 * in a library's own folder are, each a title of its own, and on two pages of a run that reads its list
 * a page at a time. The first page that holds one of them takes them all, and a later one leaves them out.
 */
final class FilesKeptTogether
{
    /** @var array<string, int> The group of each file, by path. */
    private readonly array $groupOf;

    /** @var array<string, true> The files an earlier page took ahead of their own. */
    private array $takenAhead = [];

    /** @param list<list<string>> $groups */
    public function __construct(private readonly array $groups)
    {
        $groupOf = [];
        foreach ($groups as $group => $paths) {
            $groupOf += array_fill_keys($paths, $group);
        }
        $this->groupOf = $groupOf;
    }

    /**
     * Whether this page works on the file, which it does not when an earlier page took it ahead.
     */
    public function isLeft(string $path): bool
    {
        return !isset($this->takenAhead[$path]);
    }

    /**
     * The files of the groups the page holds a file of that are not on it, which the page takes ahead.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function takeAhead(array $paths): array
    {
        $missing = [];
        foreach ($this->groupOf === [] ? [] : $paths as $path) {
            foreach (isset($this->groupOf[$path]) ? $this->groups[$this->groupOf[$path]] : [] as $other) {
                $missing[$other] = true;
            }
        }
        $missing = array_diff_key($missing, array_fill_keys($paths, true));
        $this->takenAhead += $missing;

        return array_map(strval(...), array_keys($missing));
    }

    /**
     * The batches, with each group's files in the batch that holds the first of them.
     *
     * @param iterable<int, array{paths: array<int, string>, mode: string, label: string, meta: array<string, string|null>}> $batches
     * @return iterable<int, array{paths: array<int, string>, mode: string, label: string, meta: array<string, string|null>}>
     */
    public function merged(iterable $batches): iterable
    {
        if ($this->groupOf === []) {
            yield from $batches;

            return;
        }
        $merged = [];
        $batchOf = [];
        foreach ($batches as $batch) {
            $groups = [];
            foreach ($batch['paths'] as $path) {
                if (isset($this->groupOf[$path])) {
                    $groups[$this->groupOf[$path]] = true;
                }
            }
            $into = count($merged);
            foreach (array_keys($groups) as $group) {
                $into = min($into, $batchOf[$group] ?? $into);
            }
            if (isset($merged[$into])) {
                $merged[$into]['paths'] = [...$merged[$into]['paths'], ...$batch['paths']];
            } else {
                $merged[$into] = $batch;
            }
            $batchOf += array_fill_keys(array_keys($groups), $into);
        }

        yield from $merged;
    }
}
