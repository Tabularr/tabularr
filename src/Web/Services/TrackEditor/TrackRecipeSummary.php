<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Utils\ListWords;
use App\Tasks\TrackEdit\Recipe\V2\SortCriterion;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2;

/**
 * A recipe's settings in words, for the preview of a track template.
 *
 * A setting on Leave as Is is left out, and so is a track type with none. The labels are the
 * builder's own, so a reader finds each line again in the form.
 *
 * @phpstan-import-type FormState from TrackPresetFormMapper
 * @phpstan-import-type TypeState from TrackPresetFormMapper
 * @phpstan-import-type RuleState from TrackCustomRuleFormMapper
 * @phpstan-type SummaryRow array{label: string, lines: list<string>}
 * @phpstan-type SummarySection array{kind: string, label: string, rows: list<SummaryRow>}
 */
final class TrackRecipeSummary
{
    /**
     * @param FormState $state
     * @param array<string, string> $languageNames by lowercase code
     * @return list<SummarySection>
     */
    public static function of(array $state, array $languageNames): array
    {
        $sections = [];
        foreach (['video', 'audio', 'text'] as $kind) {
            $rows = self::typeRows($state[$kind], $languageNames);
            if ($rows !== []) {
                $sections[] = ['kind' => $kind, 'label' => TrackPresetLabels::KINDS[$kind], 'rows' => $rows];
            }
        }
        $rules = [];
        foreach ($state['custom_rules'] as $index => $rule) {
            $rules[] = ['label' => 'Rule ' . ($index + 1), 'lines' => self::ruleLines($rule, $languageNames)];
        }
        if ($rules !== []) {
            $sections[] = ['kind' => 'custom', 'label' => 'Custom Rules', 'rows' => $rules];
        }

        return $sections;
    }

    /**
     * @param TypeState $type
     * @param array<string, string> $languageNames
     * @return list<SummaryRow>
     */
    private static function typeRows(array $type, array $languageNames): array
    {
        $rows = [];
        $add = static function (string $setting, string ...$lines) use (&$rows): void {
            $rows[] = ['label' => TrackPresetLabels::SETTINGS[$setting], 'lines' => array_values($lines)];
        };
        if ($type['keep']['mode'] !== 'leave') {
            $add('keep', ...self::keepLines($type['keep'], $languageNames));
        }
        if ($type['order']['mode'] === 'sort') {
            $add('order', ...array_map(static fn(array $rule): string => self::sortLine($rule, $languageNames), $type['order']['rules']));
        }
        if ($type['default']['mode'] !== 'leave') {
            $add('default', match ($type['default']['mode']) {
                'position' => TrackPresetLabels::STARTING_TRACKS['position'] . ' ' . $type['default']['position'],
                'language' => self::languages([$type['default']['language']], $languageNames),
                default => TrackPresetLabels::STARTING_TRACKS[$type['default']['mode']] ?? $type['default']['mode'],
            });
        }
        foreach (['forced', 'sdh'] as $flag) {
            if ($type[$flag]['mode'] !== 'leave') {
                $add($flag, TrackPresetLabels::FLAG_MODES[$type[$flag]['mode']] ?? $type[$flag]['mode']);
            }
        }
        if ($type['missing_language']['mode'] !== 'leave') {
            $add('missing_language', $type['missing_language']['mode'] === 'language'
                ? self::languages([$type['missing_language']['language']], $languageNames)
                : 'Original Language');
        }
        if ($type['names']['mode'] !== 'leave') {
            $lines = [$type['names']['mode'] === 'template' ? $type['names']['template'] : TrackPresetLabels::NAMES_MODES[$type['names']['mode']] ?? ''];
            foreach ($type['names']['mode'] === 'template' ? $type['names']['exceptions'] : [] as $exception) {
                $lines[] = (TrackPresetLabels::NAMES_ROLES[$exception['role']] ?? $exception['role']) . ': ' . $exception['template'];
            }
            $add('names', ...$lines);
        }

        return $rows;
    }

    /**
     * @param array{mode: string, languages: list<string>, if_none_match: string, ...} $keep
     * @param array<string, string> $languageNames
     * @return list<string>
     */
    private static function keepLines(array $keep, array $languageNames): array
    {
        if ($keep['mode'] === 'none') {
            return [TrackPresetLabels::KEEP_MODES['none']];
        }
        $lines = [];
        if ($keep['languages'] !== []) {
            $lines[] = TrackPresetLabels::KEEP_MODES[$keep['mode']] . ': ' . self::languages($keep['languages'], $languageNames);
        }
        foreach (TrackPresetLabels::KEEP_OPTIONS as $option => $label) {
            if (($keep[$option] ?? false) === true) {
                $lines[] = $label;
            }
        }
        $lines[] = 'If None Match: ' . (TrackPresetLabels::IF_NONE_MATCH[$keep['if_none_match']] ?? $keep['if_none_match']);

        return $lines;
    }

    /**
     * @param array{by: string, values: list<string>, direction: string} $rule
     * @param array<string, string> $languageNames
     */
    private static function sortLine(array $rule, array $languageNames): string
    {
        $label = TrackPresetLabels::CRITERIA[$rule['by']] ?? $rule['by'];

        return match (SortCriterion::tryFrom($rule['by'])) {
            SortCriterion::Language => $label . ': ' . self::languages($rule['values'], $languageNames, 'then'),
            SortCriterion::Format => $label . ': ' . implode(', ', $rule['values']),
            default => $label . ': ' . (TrackPresetLabels::directions($rule['by'])[$rule['direction']] ?? $rule['direction']),
        };
    }

    /**
     * @param RuleState $rule
     * @param array<string, string> $languageNames
     * @return list<string>
     */
    private static function ruleLines(array $rule, array $languageNames): array
    {
        if ($rule['kept'] !== null) {
            return ['A rule this form does not show'];
        }
        $if = '';
        foreach ($rule['conditions'] as $index => $condition) {
            $if .= $index === 0 ? 'IF ' : ' ' . strtoupper($condition['join']) . ' ';
            $if .= (TrackPresetLabels::RULE_SOURCES[$condition['source']] ?? $condition['source']) . ', '
                . (TrackPresetLabels::RULE_FIELDS[$condition['field']] ?? $condition['field']) . ' '
                . (TrackPresetLabels::RULE_OPERATORS[$condition['operator']] ?? $condition['operator']);
            if (!TrackCustomRuleFormMapper::isValueless($condition['operator'])) {
                $isLanguage = in_array($condition['field'], ['language', 'file_original_language'], true);
                $if .= ' ' . ($isLanguage ? self::languages([$condition['value']], $languageNames) : $condition['value']);
            }
        }
        $then = [];
        foreach ($rule['actions'] as $action) {
            $label = TrackPresetLabels::RULE_ACTIONS[$action['type']] ?? $action['type'];
            $then[] = match ($action['type']) {
                'language' => $label . ': ' . self::languages([$action['value']], $languageNames),
                'flag' => $label . ': ' . (TrackPresetLabels::FLAGS[$action['flag']] ?? $action['flag']) . ' ' . ($action['state'] === 'off' ? 'Off' : 'On'),
                'replace' => $label . ': ' . $action['pattern'] . ' with ' . $action['replacement'],
                'title', 'title_template', 'append', 'prepend' => $label . ': ' . $action['value'],
                default => $label,
            };
        }
        $lines = [$if === '' ? 'Every track' : $if, 'THEN ' . implode(' AND ', $then)];
        if (!$rule['enabled']) {
            array_unshift($lines, 'Off');
        }

        return $lines;
    }

    /**
     * @param list<string> $codes
     * @param array<string, string> $languageNames
     */
    private static function languages(array $codes, array $languageNames, string $conjunction = 'and'): string
    {
        return ListWords::joined(array_map(static fn(string $code): string => match ($code) {
            TrackRecipeV2::ORIGINAL_LANGUAGE => 'Original Language',
            TrackRecipeV2::NO_LANGUAGE => 'Undetermined',
            default => $languageNames[$code] ?? $code,
        }, $codes), $conjunction);
    }
}
