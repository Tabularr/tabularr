<?php

declare(strict_types=1);

namespace App\Web\Presenters\Fixture;

/** Flagged: each choice picks a noun by a count of 1 by hand. */
final class HandCountedNouns
{
    public function plain(int $n): string
    {
        return $n === 1 ? 'file' : 'files';
    }

    public function suffix(int $n): string
    {
        return 'tag' . ($n !== 1 ? 's' : '');
    }

    public function withCount(int $n): string
    {
        return $n === 1 ? '1 entry' : $n . ' entries';
    }

    /** @param list<string> $names */
    public function beforeAList(array $names): string
    {
        return (count($names) === 1 ? 'The subtitle file ' : 'The subtitle files ') . implode(', ', $names);
    }

    public function greater(int $n): string
    {
        return $n > 1 ? 'Countries' : 'Country';
    }

    public function callerForms(int $count, string $one, string $many): string
    {
        return $count === 1 ? $one : $many;
    }

    public function reversed(int $n): string
    {
        return 1 === $n ? 'match' : 'matches';
    }

    public function sentence(int $n): string
    {
        return $n === 1 ? 'Copied 1 row as text.' : 'Copied ' . $n . ' rows as text.';
    }

    public function variableNoun(int $n, string $noun): string
    {
        return $n === 1 ? $noun : $noun . 's';
    }

    public function atLeastTwo(int $n): string
    {
        return $n >= 2 ? 'files' : 'file';
    }

    public function underTwo(int $n): string
    {
        return 2 > $n ? 'file' : 'files';
    }
}
