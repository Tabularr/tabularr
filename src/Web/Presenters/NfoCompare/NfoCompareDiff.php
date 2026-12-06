<?php

declare(strict_types=1);

namespace App\Web\Presenters\NfoCompare;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Nfo\Writing\NfoComparedTag;
use App\Nfo\Writing\NfoFieldName;
use App\Nfo\Writing\NfoPlan;
use App\Nfo\Writing\NfoTagChange;
use App\Tasks\User\Metadata\WriteNfoFiles;
use App\Web\Config\Icon;
use App\Web\Presenters\Diff\DiffKind;
use App\Web\Presenters\Diff\DiffTone;
use App\Web\Presenters\FileNameDiff;

/**
 * One NFO file as it is and as a run would write it, as the compare dialog's diff: a row per tag, with
 * where its new value comes from on the side that value stands.
 */
final readonly class NfoCompareDiff
{
    /** A pair of values longer than this shows without the words that differ, because marking them costs the product of the two. */
    private const int MARKED_CHARACTERS = 2000;

    /** @var list<DiffKind> */
    public array $kinds;

    public string $sameLabel;

    public int $sameCount;

    /** @param list<NfoCompareRow> $rows */
    private function __construct(
        public array $rows,
        public int $beforeTags,
        public int $afterTags,
    ) {
        $this->kinds = [
            new DiffKind(NfoTagChange::Changed->value, 'Changed', DiffTone::Warning, Icon::EditItem->html(), 'Tags that would say something else'),
            new DiffKind(NfoTagChange::Added->value, 'Added', DiffTone::Success, Icon::AddedItem->html(), 'Tags the file does not have'),
            new DiffKind(NfoTagChange::Removed->value, 'Removed', DiffTone::Danger, Icon::DeleteItem->html(), 'Tags that would leave the file'),
            new DiffKind(NfoTagChange::Kept->value, 'Kept', DiffTone::Info, Icon::Pin->html(), 'Tags that stay although no source gives them now'),
        ];
        $this->sameLabel = 'Unchanged';
        $this->sameCount = $this->count(NfoTagChange::Same->value);
    }

    /** @param callable(string): string $sourceName the name of a source, as a person reads it */
    public static function of(NfoPlan $plan, callable $sourceName): self
    {
        $several = count($plan->blocks) > 1;
        $rows = [];
        foreach (NfoComparedTag::listOf($plan) as $tag) {
            $rows[] = new NfoCompareRow(
                $tag->change,
                ($several ? strtoupper($tag->key) . ' ' : '') . NfoFieldName::label($tag->name),
                self::segments($tag, FileNameDiff::REMOVED),
                self::segments($tag, FileNameDiff::ADDED),
                match (true) {
                    $tag->change !== NfoTagChange::Removed => '',
                    // A tag of somebody else's file never had a source here.
                    $plan->byTabularr                      => 'No source gives it anymore',
                    default                                => 'No source gives it',
                },
                match (true) {
                    $tag->after === null || $tag->source === '' => $tag->change === NfoTagChange::Kept ? 'Kept' : '',
                    $tag->change === NfoTagChange::Kept         => 'Kept, from ' . $sourceName($tag->source),
                    default                                     => 'From ' . $sourceName($tag->source),
                },
            );
        }

        return new self(
            $rows,
            count(array_filter($rows, static fn(NfoCompareRow $row): bool => $row->before !== null)),
            count(array_filter($rows, static fn(NfoCompareRow $row): bool => $row->after !== null)),
        );
    }

    /** The sources of the new file in one line, the one of the most tags first. */
    public static function sources(NfoPlan $plan): string
    {
        return ListWords::joined(array_map(WriteNfoFiles::sourceLabel(...), $plan->sources));
    }

    public function count(string $kind): int
    {
        return count(array_filter($this->rows, static fn(NfoCompareRow $row): bool => $row->change->value === $kind));
    }

    public function head(string $side, int $tags): string
    {
        return $side . ' (' . CountFormatter::withNoun($tags, 'tag', 'tags') . ')';
    }

    /**
     * One side's value in runs, the words only this side has marked.
     *
     * @return list<array{text: string, changed: bool}>|null Null where the side has no value.
     */
    private static function segments(NfoComparedTag $tag, string $own): ?array
    {
        $value = $own === FileNameDiff::REMOVED ? $tag->before : $tag->after;
        if ($value === null) {
            return null;
        }
        $before = $tag->before ?? '';
        $after = $tag->after ?? '';
        if ($tag->change !== NfoTagChange::Changed || mb_strlen($before) + mb_strlen($after) > self::MARKED_CHARACTERS) {
            return [['text' => $value, 'changed' => false]];
        }
        $runs = [];
        foreach (FileNameDiff::segments($before, $after) as $segment) {
            if ($segment['kind'] === FileNameDiff::SAME || $segment['kind'] === $own) {
                $runs[] = ['text' => $segment['text'], 'changed' => $segment['kind'] === $own];
            }
        }

        return $runs;
    }
}
