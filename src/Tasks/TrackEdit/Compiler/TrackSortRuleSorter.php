<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\Recipe\V2\SortCriterion;
use App\Tasks\TrackEdit\Recipe\V2\SortDirection;
use App\Tasks\TrackEdit\Recipe\V2\SortRule;

/**
 * Sorts the tracks of one type by the sort rules of Order, top rule first.
 *
 * A rule decides only between tracks every rule above it ties on, and tracks still tied keep
 * their source order. A ranked list puts a track that matches no item after every listed
 * one. A missing channel count or bitrate sorts last in either direction.
 */
final class TrackSortRuleSorter
{
    /**
     * @param list<TrackCompiledStream> $tracks
     * @param list<SortRule> $rules
     * @return list<TrackCompiledStream>
     */
    public function sort(array $tracks, array $rules, TrackCompileContext $context): array
    {
        $keys = [];
        foreach ($tracks as $index => $track) {
            $key = [];
            foreach ($rules as $rule) {
                array_push($key, ...$this->key($track, $rule, $context));
            }
            $key[] = $track->source->streamOrder;
            $keys[$index] = $key;
        }
        $indexes = array_keys($tracks);
        usort($indexes, static fn(int $left, int $right): int => $keys[$left] <=> $keys[$right]);

        return array_map(static fn(int $index): TrackCompiledStream => $tracks[$index], $indexes);
    }

    /**
     * The values one rule compares, smallest first. A ranked list gives the index of the
     * first matching item, and a number gives a missing marker before the signed value.
     *
     * @return list<int>
     */
    private function key(TrackCompiledStream $track, SortRule $rule, TrackCompileContext $context): array
    {
        return match ($rule->by) {
            SortCriterion::Language => [$this->rank($rule->values, static fn(string $item): bool => $context->matchesLanguage($track, $item))],
            SortCriterion::Format => [$this->rank($rule->values, static fn(string $item): bool => $context->matchesFormat($track, $item))],
            SortCriterion::Channels => $this->number($track->source->channels, $rule->direction),
            SortCriterion::Bitrate => $this->number($track->source->bitRate, $rule->direction),
            SortCriterion::Commentary => [$this->role($context->isCommentary($track), $rule->direction)],
            SortCriterion::AudioDescription => [$this->role($context->isAudioDescription($track), $rule->direction)],
            SortCriterion::Forced => [$this->role($context->isForced($track), $rule->direction)],
            SortCriterion::Sdh => [$this->role($context->isSdh($track), $rule->direction)],
        };
    }

    /**
     * @param list<string> $values
     * @param callable(string): bool $matches
     */
    private function rank(array $values, callable $matches): int
    {
        foreach ($values as $index => $value) {
            if ($matches($value)) {
                return $index;
            }
        }

        return count($values);
    }

    /** @return list<int> */
    private function number(?int $value, ?SortDirection $direction): array
    {
        if ($value === null || $value <= 0) {
            return [1, 0];
        }

        return [0, $direction === SortDirection::Ascending ? $value : -$value];
    }

    private function role(bool $hasRole, ?SortDirection $direction): int
    {
        return $hasRole === ($direction !== SortDirection::Last) ? 0 : 1;
    }
}
