<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

use App\Core\Utils\Cast;
use App\Tasks\TrackEdit\Recipe\TrackCondition;
use App\Tasks\TrackEdit\Recipe\TrackConditionGroup;
use App\Tasks\TrackEdit\Recipe\V2\CustomRuleTiming;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;

/**
 * Evaluates a custom rule's condition tree against a track.
 *
 * A Before rule reads source values, so it never sees an edit. An After rule reads the
 * language, title and flags the standard rules left. A language is compared as an ISO
 * 639-1 code and a format by every name the settings read, so a rule and a setting agree on
 * which tracks are English or TrueHD. A track language with a region or a script in the rule
 * is compared as a whole tag.
 */
final class TrackConditionEvaluator
{
    /** The fields whose values are languages. */
    private const array LANGUAGE_FIELDS = ['language', 'file_original_language'];

    /** The fields an After rule reads as the standard rules left them, and the rest from the source. */
    private const array CURRENT_FIELDS = ['language', 'title', 'default', 'forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'];

    /** The operators that match when no name of a format matches. */
    private const array NEGATED_OPERATORS = ['not_equals', 'not_contains', 'not_matches_regex', 'not_one_of'];

    public function __construct(private readonly TrackLanguageNormalizer $languageNormalizer) {}

    /**
     * `$leavesUnknownOriginal` makes a condition that holds only because the title has no
     * original language unknown. A rule that keeps its tracks passes false, because leaving a
     * track to the settings can remove it.
     *
     * @param array<string, int> $kindCounts
     */
    public function evaluate(
        TrackConditionGroup $group,
        TrackCompiledStream $track,
        string $originalLanguage,
        array $kindCounts,
        CustomRuleTiming $timing = CustomRuleTiming::Before,
        bool $leavesUnknownOriginal = true,
        bool $inverted = false,
    ): TrackConditionMatch {
        $inverted = $inverted !== $group->negated;
        $childResults = [];
        foreach ($group->children as $child) {
            if ($child instanceof TrackConditionGroup) {
                $childResults[] = $this->evaluate($child, $track, $originalLanguage, $kindCounts, $timing, $leavesUnknownOriginal, $inverted);
                continue;
            }
            $childResults[] = $leavesUnknownOriginal && $this->saysNotTheUnknownOriginal($child, $originalLanguage, $inverted)
                ? TrackConditionMatch::Unknown
                : $this->evaluateCondition($child, $track, $originalLanguage, $kindCounts, $timing, $inverted);
        }

        $result = $group->combinator === 'all'
            ? $this->evaluateAll($childResults)
            : $this->evaluateAny($childResults);
        if (!$group->negated || $result === TrackConditionMatch::Unknown) {
            return $result;
        }
        return $result === TrackConditionMatch::Match ? TrackConditionMatch::NoMatch : TrackConditionMatch::Match;
    }

    /**
     * Whether a condition holds only because the title has no original language on record, such
     * as a language that is not the original. Every track would match it, so it is unknown.
     */
    private function saysNotTheUnknownOriginal(TrackCondition $condition, string $originalLanguage, bool $inverted): bool
    {
        if (!$this->languageNormalizer->isMissing($originalLanguage)) {
            return false;
        }
        $readsOriginal = in_array($condition->operator, ['equals_field', 'not_equals_field'], true)
            ? $condition->value === 'file_original_language'
            : $condition->field === 'file_original_language' && !in_array($condition->operator, ['is_blank', 'is_not_blank'], true) && !$this->namesNoLanguage($condition->value);

        return $readsOriginal && str_starts_with($condition->operator, 'not_') !== $inverted;
    }

    /** Whether a condition's value asks for a title with no language. */
    private function namesNoLanguage(mixed $value): bool
    {
        return array_any(
            is_array($value) ? $value : [$value],
            fn(mixed $item): bool => $this->languageNormalizer->isMissing($this->asString($item)),
        );
    }

    /**
     * @param list<TrackConditionMatch> $results
     */
    private function evaluateAll(array $results): TrackConditionMatch
    {
        if (in_array(TrackConditionMatch::NoMatch, $results, true)) {
            return TrackConditionMatch::NoMatch;
        }
        if (in_array(TrackConditionMatch::Unknown, $results, true)) {
            return TrackConditionMatch::Unknown;
        }
        return TrackConditionMatch::Match;
    }

    /**
     * @param list<TrackConditionMatch> $results
     */
    private function evaluateAny(array $results): TrackConditionMatch
    {
        if (in_array(TrackConditionMatch::Match, $results, true)) {
            return TrackConditionMatch::Match;
        }
        if (in_array(TrackConditionMatch::Unknown, $results, true)) {
            return TrackConditionMatch::Unknown;
        }
        return TrackConditionMatch::NoMatch;
    }

    /**
     * @param array<string, int> $kindCounts
     */
    private function evaluateCondition(
        TrackCondition $condition,
        TrackCompiledStream $track,
        string $originalLanguage,
        array $kindCounts,
        CustomRuleTiming $timing,
        bool $inverted,
    ): TrackConditionMatch {
        $value = $this->fieldValue($condition->field, $track, $originalLanguage, $kindCounts, $timing);
        $operator = $condition->operator;
        if ($value === null && in_array($operator, ['is_unknown', 'is_known'], true)) {
            return $operator === 'is_unknown' ? TrackConditionMatch::Match : TrackConditionMatch::NoMatch;
        }
        if ($value === null) {
            return TrackConditionMatch::Unknown;
        }
        if (in_array($operator, ['is_known', 'is_unknown'], true)) {
            return $operator === 'is_known' ? TrackConditionMatch::Match : TrackConditionMatch::NoMatch;
        }
        if (in_array($operator, ['is_true', 'is_false'], true)) {
            return (($operator === 'is_true') === (bool) $value) ? TrackConditionMatch::Match : TrackConditionMatch::NoMatch;
        }
        if (in_array($operator, ['is_blank', 'is_not_blank'], true)) {
            $stringValue = trim($this->asString($value));
            $blank = $stringValue === ''
                || (in_array($condition->field, ['language', 'file_original_language'], true)
                    && $this->fold($stringValue) === 'und');
            return (($operator === 'is_blank') === $blank) ? TrackConditionMatch::Match : TrackConditionMatch::NoMatch;
        }
        if ($operator === 'equals_field' || $operator === 'not_equals_field') {
            $right = $condition->value === 'file_original_language' ? $originalLanguage : null;
            if ($right === null) {
                return TrackConditionMatch::Unknown;
            }
            if ($operator === 'equals_field' && $this->languageNormalizer->isMissing($right)) {
                return TrackConditionMatch::NoMatch;
            }
            $same = $this->isOriginal($this->asString($value), $right);
            return (($operator === 'equals_field') === $same) ? TrackConditionMatch::Match : TrackConditionMatch::NoMatch;
        }
        if ($condition->field === 'format') {
            return $this->evaluateFormat($condition, $track);
        }
        if (in_array($operator, ['greater_than', 'greater_or_equal', 'less_than', 'less_or_equal'], true)) {
            if (!is_int($value) || !is_int($condition->value)) {
                return TrackConditionMatch::NoMatch;
            }
            $comparison = $value <=> $condition->value;
            $matched = $operator === 'greater_than' ? $comparison > 0
                : ($operator === 'greater_or_equal' ? $comparison >= 0
                : ($operator === 'less_than' ? $comparison < 0 : $comparison <= 0));
            return $matched ? TrackConditionMatch::Match : TrackConditionMatch::NoMatch;
        }
        if ($operator === 'matches_regex' || $operator === 'not_matches_regex') {
            $pattern = '~' . str_replace('~', '\\~', $this->asString($condition->value)) . '~u';
            $found = @preg_match($pattern, $this->asString($value));
            if ($found === false) {
                return TrackConditionMatch::Unknown;
            }
            $matched = $found === 1;
            return (($operator === 'matches_regex') === $matched) ? TrackConditionMatch::Match : TrackConditionMatch::NoMatch;
        }
        if (in_array($operator, ['contains', 'not_contains'], true)) {
            $matched = str_contains($this->fold($this->asString($value)), $this->fold($this->asString($condition->value)));
            return (($operator === 'contains') === $matched) ? TrackConditionMatch::Match : TrackConditionMatch::NoMatch;
        }
        $isLanguage = in_array($condition->field, self::LANGUAGE_FIELDS, true);
        $isList = in_array($operator, ['one_of', 'not_one_of'], true);
        $negated = in_array($operator, self::NEGATED_OPERATORS, true);
        $wanted = $isList ? (is_array($condition->value) ? $condition->value : []) : [$condition->value];
        $readsTag = $condition->field === 'language';
        $tag = $timing === CustomRuleTiming::After ? $track->languageTag() : $track->source->languageTag();
        $same = $readsTag
            ? $this->namesLanguage($this->asString($value), $tag, $wanted)
            : $this->equalsAny($value, $wanted, $isLanguage);
        if ($readsTag && !$same && $negated !== $inverted && $this->couldBeNamed($tag, $wanted)) {
            return TrackConditionMatch::Unknown;
        }
        return $same !== $negated ? TrackConditionMatch::Match : TrackConditionMatch::NoMatch;
    }

    /**
     * Whether a track's language is one a rule names. A tag with a region or a script names
     * itself alone, and a language names every region of it.
     *
     * @param array<array-key, mixed> $wanted
     */
    private function namesLanguage(string $language, string $tag, array $wanted): bool
    {
        $whole = $this->languageNormalizer->wholeTag($tag);

        return array_any($wanted, function (mixed $named) use ($language, $whole): bool {
            $regional = $this->languageNormalizer->regionalTag($this->asString($named));

            return $regional === null ? $this->equal($language, $named, true) : $whole === $regional;
        });
    }

    /**
     * Whether a track's tag says more or less than a regional tag of a rule without contradicting
     * it, as `pt` does of `pt-BR`. A rule about every other track leaves such a track alone.
     *
     * @param array<array-key, mixed> $wanted
     */
    private function couldBeNamed(string $tag, array $wanted): bool
    {
        $whole = $this->languageNormalizer->wholeTag($tag);

        return $whole !== null && array_any($wanted, function (mixed $named) use ($whole): bool {
            $regional = $this->languageNormalizer->regionalTag($this->asString($named));
            if ($regional === null) {
                return false;
            }
            [$short, $long] = strlen($whole) < strlen($regional) ? [$whole, $regional] : [$regional, $whole];

            return str_starts_with($long . '-', $short . '-');
        });
    }

    /**
     * A format test against the MediaInfo format, the commercial name and the codec a title
     * shows, ignoring case. A positive operator matches when any name does, and a negated
     * one when no name matches its positive form.
     */
    private function evaluateFormat(TrackCondition $condition, TrackCompiledStream $track): TrackConditionMatch
    {
        $operator = $condition->operator;
        $negated = in_array($operator, self::NEGATED_OPERATORS, true);
        $positive = $negated ? substr($operator, 4) : $operator;
        $matched = false;
        foreach (TrackCompileContext::formatNames($track->source) as $name) {
            $matched = match ($positive) {
                'contains' => str_contains($this->fold($name), $this->fold($this->asString($condition->value))),
                'matches_regex' => preg_match('~' . str_replace('~', '\\~', $this->asString($condition->value)) . '~u', $name) === 1,
                'one_of' => $this->equalsAny($name, $condition->value, false),
                default => $this->equal($name, $condition->value, false),
            };
            if ($matched) {
                break;
            }
        }

        return $matched !== $negated ? TrackConditionMatch::Match : TrackConditionMatch::NoMatch;
    }

    private function equalsAny(mixed $value, mixed $candidates, bool $isLanguage): bool
    {
        foreach (is_array($candidates) ? $candidates : [] as $candidate) {
            if ($this->equal($value, $candidate, $isLanguage)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, int> $kindCounts
     */
    private function fieldValue(string $field, TrackCompiledStream $track, string $originalLanguage, array $kindCounts, CustomRuleTiming $timing): mixed
    {
        if ($timing === CustomRuleTiming::After && in_array($field, self::CURRENT_FIELDS, true)) {
            return match ($field) {
                'language' => $track->language,
                'title' => $track->title,
                default => $track->projectedFlag($field),
            };
        }

        return match ($field) {
            'stream_kind' => $track->source->streamKind->value,
            'stream_order' => $track->source->streamOrder,
            'stream_kind_order' => $track->source->streamKindOrder,
            'language' => $track->source->language,
            'title' => $track->source->title,
            'format' => $track->source->format,
            'channels' => $track->source->channels,
            'channel_layout' => $track->source->channelLayout,
            'service_kind' => $track->source->serviceKind,
            'file_original_language' => $originalLanguage,
            'stream_kind_count' => $kindCounts[$track->source->streamKind->value] ?? 0,
            'default', 'forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'
                => $track->source->flag($field)->value(),
            default => null,
        };
    }

    /**
     * Whether two values are equal, ignoring case. Two languages that both name a known
     * language compare as ISO 639-1 codes, so `jpn`, `ja` and `Japanese` are equal, and the
     * right one names its written forms.
     */
    private function equal(mixed $left, mixed $right, bool $isLanguage): bool
    {
        if ($isLanguage && is_string($left) && is_string($right)) {
            $leftCode = $this->languageNormalizer->normalize($left);
            $rightCode = $this->languageNormalizer->normalize($right);
            if ($leftCode !== null && $rightCode !== null) {
                return $this->languageNormalizer->isNamedBy($leftCode, $rightCode);
            }
        }
        if (is_string($left) || is_string($right)) {
            return $this->fold($this->asString($left)) === $this->fold($this->asString($right));
        }
        return $left === $right;
    }

    /** Whether a track's language is the title's original one. */
    private function isOriginal(string $language, string $original): bool
    {
        $code = $this->languageNormalizer->normalize($language);
        $wanted = $this->languageNormalizer->normalize($original);

        return $code !== null && $wanted !== null
            ? $this->languageNormalizer->isOriginal($code, $wanted)
            : $this->fold($language) === $this->fold($original);
    }

    private function asString(mixed $value): string
    {
        return Cast::toString($value);
    }

    private function fold(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
    }
}
