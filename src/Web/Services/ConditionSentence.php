<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ListWords;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\TrackPosition;
use App\MediaTable\Presets\PresetNote;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Query\FilterRuleReader;
use App\Web\Query\FilterValueConditions;

/**
 * A rule's conditions as a person says them, such as "it has a video track whose Width is 3840 or
 * more and whose Format is not PNG, V_MJPEG, or JPEG" or "it has no subtitle track in English that
 * is not forced", which an Auto Tagging rule's sentence ends with after "A title matches when any
 * of its files matches:".
 *
 * The conditions of one track on a video, audio, or subtitle source read as one track: the Same
 * track conditions of one AND run as "a video track", and the No track conditions as "no subtitle
 * track", because the matcher asks one track to hold all of them, as
 * `FilterConditionBuilder::splitTrackGroups()` groups them. A condition on any track reads as a
 * track of its own, a position as "its second audio track", and a field of the file or of a
 * service by its name, as "Container Video Count is 1 or more". A language reads as "in English",
 * a Yes or No field as "that is forced", and every other field as "whose Width is 3840 or more".
 * An Or ends a run, so a comma comes before it.
 *
 * {@see FilterRuleText} words the same conditions for a chip and a note, where the builder's
 * symbols are what a person compares with the builder.
 */
final class ConditionSentence
{
    /** The most values a condition shows, as {@see FilterRuleText} shows them. */
    private const int SHOWN_VALUES = 3;

    /** The words of each position up to ten, and a number after that. */
    private const array ORDINALS = [1 => 'first', 2 => 'second', 3 => 'third', 4 => 'fourth', 5 => 'fifth', 6 => 'sixth', 7 => 'seventh', 8 => 'eighth', 9 => 'ninth', 10 => 'tenth'];

    /** The field types whose values are numbers, sizes, times, or dates, which a sentence does not quote. */
    private const array MEASURED = ['integer', 'decimal', 'bytes', 'bitrate', 'seconds', 'fps', 'ratio', 'resolution', 'unix_timestamp'];

    /** The fields whose value is a language code, which read as "in English". */
    private const array LANGUAGE_FIELDS = ['language_normalized'];

    private function __construct() {}

    /**
     * The conditions that are on, as one sentence without its period, or '' when none says anything.
     *
     * @param list<array<string, mixed>> $conditions
     */
    public static function of(array $conditions, LibraryVocabulary $vocabulary): string
    {
        $runs = [];
        foreach (self::runs($conditions) as $run) {
            $clauses = self::clauses($run, $vocabulary);
            if ($clauses !== []) {
                $runs[] = implode(count($clauses) > 1 && array_any($clauses, static fn(string $clause): bool => str_contains($clause, ',')) ? ', and ' : ' and ', $clauses);
            }
        }

        return implode(', or ', $runs);
    }

    /**
     * The AND runs of the conditions that are on. An Or ends its run, whether the condition that
     * holds it is on or off, as the filter's own reading of them splits them.
     *
     * @param list<array<string, mixed>> $conditions
     * @return list<list<array<string, mixed>>>
     */
    private static function runs(array $conditions): array
    {
        $runs = [[]];
        foreach ($conditions as $condition) {
            if (($condition['enabled'] ?? true) !== false) {
                $runs[count($runs) - 1][] = $condition;
            }
            if (strtolower(Cast::toString($condition['connector'] ?? 'and')) === 'or') {
                $runs[] = [];
            }
        }

        return array_values(array_filter($runs, static fn(array $run): bool => $run !== []));
    }

    /**
     * The clauses of one AND run, in the order of their first condition, with the conditions of
     * one track joined.
     *
     * @param list<array<string, mixed>> $run
     * @return list<string>
     */
    private static function clauses(array $run, LibraryVocabulary $vocabulary): array
    {
        /** @var array<string, array{source: string, position: int|string|null, phrases: list<array{modifier: bool, text: string}>}> $tracks */
        $tracks = [];
        /** @var list<string|array{track: string}> $order */
        $order = [];
        foreach ($run as $index => $condition) {
            $source = Cast::toString($condition['source'] ?? '');
            $position = TrackPosition::ofRule($condition);
            if (!MediaTableMetadata::isMultiTrackSource($source)) {
                $clause = self::fieldClause($condition, $vocabulary);
                if ($clause !== '') {
                    $order[] = $clause;
                }
                continue;
            }
            $phrase = self::trackPhrase($condition, $vocabulary);
            if ($phrase === null) {
                continue;
            }
            // Same and No track conditions on one source share their track, a position shares it
            // with the other conditions on it, and a condition on any track has one of its own.
            $key = $position === null ? $source . '#' . $index : $source . '#' . $position;
            if (!isset($tracks[$key])) {
                $tracks[$key] = ['source' => $source, 'position' => $position, 'phrases' => []];
                $order[] = ['track' => $key];
            }
            $tracks[$key]['phrases'][] = $phrase;
        }

        return array_map(static fn(string|array $item): string => is_string($item) ? $item : self::trackClause($tracks[$item['track']], $vocabulary), $order);
    }

    /**
     * One track and what it is, as "it has a video track whose Width is 3840 or more" or "its
     * second audio track is one in English".
     *
     * @param array{source: string, position: int|string|null, phrases: list<array{modifier: bool, text: string}>} $track
     */
    private static function trackClause(array $track, LibraryVocabulary $vocabulary): string
    {
        $noun = mb_strtolower(self::sourceName($track['source'], $vocabulary)) . ' track';
        $modifiers = array_column(array_filter($track['phrases'], static fn(array $phrase): bool => $phrase['modifier']), 'text');
        $relatives = array_column(array_filter($track['phrases'], static fn(array $phrase): bool => !$phrase['modifier']), 'text');
        $what = trim(implode(' ', $modifiers) . ' ' . implode(' and ', $relatives));
        $position = $track['position'];

        return match (true) {
            $position === TrackPosition::NONE => 'it has no ' . $noun . ' ' . $what,
            $position === null, $position === TrackPosition::SAME => 'it has ' . self::article($noun) . ' ' . $noun . ' ' . $what,
            $position === TrackPosition::LAST => 'its last ' . $noun . ' is one ' . $what,
            is_int($position) && isset(self::ORDINALS[$position]) => 'its ' . self::ORDINALS[$position] . ' ' . $noun . ' is one ' . $what,
            default => 'its ' . $noun . ' ' . Cast::toString($position) . ' is one ' . $what,
        };
    }

    /**
     * What one condition says of a track: a modifier that follows the noun, as "in English", or a
     * relative clause, as "whose Width is 3840 or more" or "that is not forced", or null for a
     * condition that names no field.
     *
     * @param array<string, mixed> $condition
     * @return array{modifier: bool, text: string}|null
     */
    private static function trackPhrase(array $condition, LibraryVocabulary $vocabulary): ?array
    {
        $field = Cast::toString($condition['field'] ?? '');
        $label = self::fieldLabel(Cast::toString($condition['source'] ?? ''), $field, $vocabulary);
        if ($label === '') {
            return null;
        }
        $operator = self::operator($condition);
        $values = self::values($condition, $vocabulary);
        $meta = FilterValueConditions::resolveFilterFieldMeta(Cast::toString($condition['source'] ?? ''), $field);
        $comparing = Cast::toStringKeyedArray($condition['compare_to'] ?? null) !== [];
        if (!$comparing && in_array($field, self::LANGUAGE_FIELDS, true) && in_array($operator, ['eq', 'neq'], true) && $values !== []) {
            return ['modifier' => true, 'text' => ($operator === 'neq' ? 'not in ' : 'in ') . self::listed(array_map(self::languageName(...), $values), 'or')];
        }
        if (!$comparing && ($meta['value_type'] ?? '') === 'bool_select' && in_array($operator, ['eq', 'neq'], true) && count($values) === 1) {
            $yes = ($values[0] === 'Yes') === ($operator === 'eq');

            return ['modifier' => false, 'text' => self::flag($label, $yes)];
        }

        return ['modifier' => false, 'text' => 'whose ' . $label . ' ' . self::predicate($condition, $vocabulary)];
    }

    /**
     * A Yes or No field as a relative clause, "that is forced" or "that is not forced", and a
     * field named for what a track has, "that has replay gain" or "that does not have replay gain".
     */
    private static function flag(string $label, bool $yes): string
    {
        $words = mb_strtolower($label);
        if (str_starts_with($words, 'has ')) {
            return ($yes ? 'that has ' : 'that does not have ') . substr($words, 4);
        }

        return ($yes ? 'that is ' : 'that is not ') . $words;
    }

    /**
     * A condition on a field of the file, its title, or a service, by the field's name, as
     * "Container Video Count is 1 or more", or '' for one that names no field.
     *
     * @param array<string, mixed> $condition
     */
    private static function fieldClause(array $condition, LibraryVocabulary $vocabulary): string
    {
        $name = FilterRuleText::parts($condition, $vocabulary)['field'];

        return $name === '' ? '' : $name . ' ' . self::predicate($condition, $vocabulary);
    }

    /**
     * What a condition says of its field, as "is 3840 or more", "is not PNG, V_MJPEG, or JPEG",
     * "contains “Dolby Vision”", or "is at least 50% above Calc: Title Average File Size".
     *
     * @param array<string, mixed> $condition
     */
    private static function predicate(array $condition, LibraryVocabulary $vocabulary): string
    {
        $operator = self::operator($condition);
        if (Cast::toStringKeyedArray($condition['compare_to'] ?? null) !== []) {
            return self::comparison($operator, FilterRuleText::parts($condition, $vocabulary)['operator']);
        }
        $meta = FilterValueConditions::resolveFilterFieldMeta(Cast::toString($condition['source'] ?? ''), Cast::toString($condition['field'] ?? ''));
        $date = ($meta['type'] ?? '') === 'unix_timestamp';
        // A typed text, such as part of a file name, is quoted, so its words stand apart from the sentence's.
        $quoted = ($meta['value_type'] ?? '') === 'free' && !in_array($meta['type'] ?? '', self::MEASURED, true);
        $values = array_map(static fn(string $value): string => $quoted ? PresetNote::quote($value) : $value, self::values($condition, $vocabulary));
        $or = self::listed($values, 'or');
        $and = self::listed($values, 'and');
        $one = $values[0] ?? '';

        $words = match ($operator) {
            'eq'           => ($date ? 'is on ' : 'is ') . $or,
            'neq'          => ($date ? 'is not on ' : 'is not ') . $or,
            'contains'     => 'contains ' . $or,
            'not_contains' => 'does not contain ' . $or,
            'starts_with'  => 'starts with ' . $or,
            'ends_with'    => 'ends with ' . $or,
            'gt'           => ($date ? 'is newer than ' : 'is more than ') . $one,
            'gte'          => $one . ($date ? ' or newer' : ' or more'),
            'lt'           => ($date ? 'is older than ' : 'is less than ') . $one,
            'lte'          => $one . ($date ? ' or older' : ' or less'),
            'is_null'      => 'is empty',
            'is_not_null'  => 'is not empty',
            'has_any'      => 'has any of ' . $or,
            'has_all'      => 'has all of ' . $and,
            'has_none'     => 'has none of ' . $or,
            'has_exactly'  => 'has exactly ' . $and,
            'is_untagged'  => 'is untagged',
            'is_tagged'    => 'is tagged',
            default        => 'is ' . ($operator === '' ? '' : PresetNote::quote($operator) . ' ') . $or,
        };

        // "3840 or more" and "2026-01-01 or older" stand after "is", which the other words carry already.
        return trim(in_array($operator, ['gte', 'lte'], true) ? 'is ' . $words : $words);
    }

    /**
     * The words of a comparison with another field, from {@see FilterRuleText}'s words, which end
     * with that field's name: "at least 50% above X" reads "is at least 50% above X", and "> X"
     * reads "is more than X".
     */
    private static function comparison(string $operator, string $words): string
    {
        $symbols = ['=' => 'is', '≠' => 'is not', '>' => 'is more than', '≥' => 'is at least', '<' => 'is less than', '≤' => 'is at most'];
        $first = explode(' ', $words, 2);
        if (isset($symbols[$first[0]])) {
            return trim($symbols[$first[0]] . ' ' . ($first[1] ?? ''));
        }

        return str_starts_with($operator, 'percent_difference') ? $words : 'is ' . $words;
    }

    /**
     * The values a condition shows, by the names the builder gives them, the first few and how
     * many more.
     *
     * @param array<string, mixed> $condition
     * @return list<string>
     */
    private static function values(array $condition, LibraryVocabulary $vocabulary): array
    {
        $values = FilterRuleText::parts($condition, $vocabulary)['values'];
        $more = count($values) - self::SHOWN_VALUES;

        return $more > 0 ? [...array_slice($values, 0, self::SHOWN_VALUES), CountFormatter::format($more) . ' more'] : $values;
    }

    /** @param array<string, mixed> $condition */
    private static function operator(array $condition): string
    {
        return Cast::toString($condition[FilterRuleReader::WRITTEN_OPERATOR] ?? $condition['operator'] ?? '');
    }

    /** @param list<string> $items */
    private static function listed(array $items, string $conjunction): string
    {
        return ListWords::joined($items, $conjunction);
    }

    /** A field's name in its group, as the Column list shows it, such as "Width", or ''. */
    private static function fieldLabel(string $source, string $field, LibraryVocabulary $vocabulary): string
    {
        foreach (MediaTableMetadata::conditionLabels() as $group) {
            if ($group['group'] !== $source) {
                continue;
            }
            foreach ($group['fields'] as $candidate) {
                if ($candidate['field'] === $field) {
                    return $vocabulary->label($candidate['label']);
                }
            }
        }

        return '';
    }

    /** A source's name, as the Column list shows it, such as "Subtitle". */
    private static function sourceName(string $source, LibraryVocabulary $vocabulary): string
    {
        foreach (MediaTableMetadata::conditionLabels() as $group) {
            if ($group['group'] === $source) {
                return $vocabulary->label($group['label']);
            }
        }

        return $source;
    }

    private static function languageName(string $code): string
    {
        return new LanguageUtils()->getNameFromIso2($code) ?? $code;
    }

    private static function article(string $noun): string
    {
        return preg_match('/^[aeiou]/i', $noun) === 1 ? 'an' : 'a';
    }
}
