<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Tasks\TrackEdit\Recipe\V2\DefaultMode;
use App\Tasks\TrackEdit\Recipe\V2\FlagMode;
use App\Tasks\TrackEdit\Recipe\V2\IfNoneMatch;
use App\Tasks\TrackEdit\Recipe\V2\KeepMode;
use App\Tasks\TrackEdit\Recipe\V2\MissingLanguageMode;
use App\Tasks\TrackEdit\Recipe\V2\NamesMode;
use App\Tasks\TrackEdit\Recipe\V2\NamesRole;
use App\Tasks\TrackEdit\Recipe\V2\OrderMode;
use App\Tasks\TrackEdit\Recipe\V2\SortCriterion;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2;
use App\Tasks\TrackEdit\StreamKind;

/**
 * Turns the Tracks Preset Builder's form into a version 2 recipe array, and a recipe back
 * into the form's state.
 *
 * The form's field names mirror the recipe, as `audio[keep][mode]`, so one reader serves a
 * stored recipe and a posted form. The state holds every field of every setting, including
 * the fields of a mode that is not chosen, so switching a mode away and back keeps them.
 * {@see self::toRecipe()} keeps only what the chosen modes read, and the parser validates it.
 *
 * @phpstan-type SortRuleState array{by: string, values: list<string>, direction: string}
 * @phpstan-type NamesExceptionState array{role: string, template: string}
 * @phpstan-type TypeState array{
 *     keep: array{mode: string, languages: list<string>, remove_commentary: bool, remove_sdh: bool, keep_forced: bool, remove_no_language: bool, one_per_language: bool, if_none_match: string},
 *     order: array{mode: string, rules: list<SortRuleState>},
 *     default: array{mode: string, language: string, position: string},
 *     forced: array{mode: string},
 *     sdh: array{mode: string},
 *     missing_language: array{mode: string, language: string},
 *     names: array{mode: string, template: string, exceptions: list<NamesExceptionState>}
 * }
 * @phpstan-import-type RuleState from TrackCustomRuleFormMapper
 * @phpstan-type FormState array{audio: TypeState, text: TypeState, video: TypeState, custom_rules: list<RuleState>}
 */
final class TrackPresetFormMapper
{
    /** The track types in the order the builder lists them. */
    public const array KINDS = ['audio', 'text', 'video'];

    /** The most values a language or format list holds, which matches the parser's own cap. */
    public const int MAX_VALUES = 100;

    /**
     * The complete form state of a stored recipe or a posted form.
     *
     * A mode the track type does not offer reads as Leave as Is. Custom rules are read by
     * {@see TrackCustomRuleFormMapper}.
     *
     * @param array<string, mixed> $input
     * @return FormState
     */
    public static function state(array $input): array
    {
        $state = [];
        foreach (self::KINDS as $kindName) {
            $kind = StreamKind::from($kindName);
            $state[$kindName] = self::typeState(Cast::toStringKeyedArray($input[$kindName] ?? null), $kind);
        }

        return [
            'audio' => $state['audio'],
            'text' => $state['text'],
            'video' => $state['video'],
            'custom_rules' => TrackCustomRuleFormMapper::state($input['custom_rules'] ?? []),
        ];
    }

    /**
     * The recipe a form state describes, holding only the fields its chosen modes read.
     *
     * @param FormState $state
     * @return array<string, mixed>
     */
    public static function toRecipe(array $state): array
    {
        $recipe = ['version' => TrackRecipeV2::VERSION];
        foreach (self::KINDS as $kindName) {
            $recipe[$kindName] = self::typeRecipe($state[$kindName], StreamKind::from($kindName));
        }
        $recipe['custom_rules'] = TrackCustomRuleFormMapper::toRecipe($state['custom_rules']);

        return $recipe;
    }

    /**
     * How many settings of each track type are not on Leave as Is, and how many custom
     * rules the preset has, which the builder's menu badges show.
     *
     * @param FormState $state
     * @return array{audio: int, text: int, video: int, custom: int}
     */
    public static function changedCounts(array $state): array
    {
        $counts = [];
        foreach (self::KINDS as $kindName) {
            $count = 0;
            foreach (self::settingsOf(StreamKind::from($kindName)) as $setting) {
                if ($state[$kindName][$setting]['mode'] !== 'leave') {
                    $count++;
                }
            }
            $counts[$kindName] = $count;
        }

        return [
            'audio' => $counts['audio'],
            'text' => $counts['text'],
            'video' => $counts['video'],
            'custom' => count($state['custom_rules']),
        ];
    }

    /**
     * Applies one structural edit the builder posts, such as adding a sort rule to Order. An
     * edit that names no list this form has changes nothing.
     *
     * `$target` names the sort rules as `audio.order.rules` and the Track Names exceptions as
     * `audio.names.exceptions`. `$index` names the item a removal or a move takes, and `$to`
     * the place a move puts it. `copy` ranks the languages
     * of Tracks to Keep in a Language rule. A target under `custom_rules` goes to
     * {@see TrackCustomRuleFormMapper::applyEdit()}. A language or format list is a token
     * field that posts the whole list, so it takes no edit.
     *
     * @param FormState $state
     * @return FormState
     */
    public static function applyEdit(array $state, string $edit, string $target, int $index, int $to = -1): array
    {
        if (str_starts_with($target, 'custom_rules')) {
            $state['custom_rules'] = TrackCustomRuleFormMapper::applyEdit($state['custom_rules'], $edit, $target, $index, $to);

            return $state;
        }
        $exceptionsKind = self::exceptionsKind($target);
        if ($exceptionsKind !== null) {
            $state[$exceptionsKind]['names']['exceptions'] = self::editedExceptions(
                $state[$exceptionsKind]['names']['exceptions'],
                StreamKind::from($exceptionsKind),
                $edit,
                $index,
                $to,
            );

            return $state;
        }
        $kindName = self::editKind($target);
        if ($kindName === null) {
            return $state;
        }
        $kind = StreamKind::from($kindName);
        $rules = $state[$kindName]['order']['rules'];
        if ($edit === 'add') {
            $rule = self::nextRule($rules, $kind);
            if ($rule !== null) {
                $rules[] = $rule;
            }
        } elseif ($edit === 'remove' && isset($rules[$index])) {
            array_splice($rules, $index, 1);
        } elseif ($edit === 'move') {
            $rules = self::moved($rules, $index, $to);
        } elseif ($edit === 'copy') {
            $rules = self::withKeptLanguages($rules, $state[$kindName]['keep']['languages']);
        }
        $state[$kindName]['order']['rules'] = $rules;

        return $state;
    }

    /**
     * The settings a track type offers, in the builder's order.
     *
     * @return list<'keep'|'order'|'default'|'forced'|'sdh'|'missing_language'|'names'>
     */
    public static function settingsOf(StreamKind $kind): array
    {
        return match ($kind) {
            StreamKind::Video => ['default', 'missing_language', 'names'],
            StreamKind::Audio => ['keep', 'order', 'default', 'missing_language', 'names'],
            StreamKind::Text => ['keep', 'order', 'default', 'forced', 'sdh', 'missing_language', 'names'],
        };
    }

    /**
     * @param array<string, mixed> $raw
     * @return TypeState
     */
    private static function typeState(array $raw, StreamKind $kind): array
    {
        $keep = Cast::toStringKeyedArray($raw['keep'] ?? null);
        $order = Cast::toStringKeyedArray($raw['order'] ?? null);
        $default = Cast::toStringKeyedArray($raw['default'] ?? null);
        $forced = Cast::toStringKeyedArray($raw['forced'] ?? null);
        $sdh = Cast::toStringKeyedArray($raw['sdh'] ?? null);
        $missing = Cast::toStringKeyedArray($raw['missing_language'] ?? null);
        $names = Cast::toStringKeyedArray($raw['names'] ?? null);

        return [
            'keep' => [
                'mode' => self::mode($keep['mode'] ?? null, KeepMode::offeredFor($kind)),
                'languages' => self::stringList($keep['languages'] ?? []),
                'remove_commentary' => Cast::toBool($keep['remove_commentary'] ?? false),
                'remove_sdh' => Cast::toBool($keep['remove_sdh'] ?? false),
                'keep_forced' => Cast::toBool($keep['keep_forced'] ?? false),
                'remove_no_language' => Cast::toBool($keep['remove_no_language'] ?? false),
                'one_per_language' => Cast::toBool($keep['one_per_language'] ?? false),
                'if_none_match' => self::mode($keep['if_none_match'] ?? null, IfNoneMatch::offeredFor($kind), IfNoneMatch::KeepAll->value),
            ],
            'order' => [
                'mode' => self::mode($order['mode'] ?? null, OrderMode::offeredFor($kind)),
                'rules' => self::rules($order['rules'] ?? [], $kind),
            ],
            'default' => [
                'mode' => self::mode($default['mode'] ?? null, DefaultMode::offeredFor($kind)),
                'language' => trim(Cast::toString($default['language'] ?? '')),
                'position' => trim(Cast::toString($default['position'] ?? '1')),
            ],
            'forced' => [
                'mode' => self::mode($forced['mode'] ?? null, FlagMode::offeredFor($kind)),
            ],
            'sdh' => [
                'mode' => self::mode($sdh['mode'] ?? null, FlagMode::offeredFor($kind)),
            ],
            'missing_language' => [
                'mode' => self::mode($missing['mode'] ?? null, MissingLanguageMode::offeredFor($kind)),
                'language' => trim(Cast::toString($missing['language'] ?? '')),
            ],
            'names' => [
                'mode' => self::mode($names['mode'] ?? null, NamesMode::offeredFor($kind)),
                'template' => Cast::toString($names['template'] ?? ''),
                'exceptions' => self::namesExceptions($names['exceptions'] ?? [], $kind),
            ],
        ];
    }

    /**
     * @param TypeState $type
     * @return array<string, mixed>
     */
    private static function typeRecipe(array $type, StreamKind $kind): array
    {
        $out = [];
        foreach (self::settingsOf($kind) as $setting) {
            $out[$setting] = match ($setting) {
                'keep' => self::keepRecipe($type['keep'], $kind),
                'order' => $type['order']['mode'] === 'leave'
                    ? ['mode' => 'leave']
                    : ['mode' => $type['order']['mode'], 'rules' => array_map(self::ruleRecipe(...), $type['order']['rules'])],
                'default' => $type['default']['mode'] === DefaultMode::Position->value
                    ? ['mode' => $type['default']['mode'], 'position' => self::position($type['default']['position'])]
                    : self::withLanguage($type['default']['mode'], $type['default']['language'], DefaultMode::Language->value),
                'forced' => ['mode' => $type['forced']['mode']],
                'sdh' => ['mode' => $type['sdh']['mode']],
                'missing_language' => self::withLanguage($type['missing_language']['mode'], $type['missing_language']['language'], MissingLanguageMode::Language->value),
                'names' => self::namesRecipe($type['names']),
            };
        }

        return $out;
    }

    /**
     * Track Names as stored. Only the Template mode keeps its template and its exceptions.
     *
     * @param array{mode: string, template: string, exceptions: list<NamesExceptionState>} $names
     * @return array<string, mixed>
     */
    private static function namesRecipe(array $names): array
    {
        if ($names['mode'] !== NamesMode::Template->value) {
            return ['mode' => $names['mode']];
        }
        $out = ['mode' => $names['mode'], 'template' => $names['template']];
        if ($names['exceptions'] !== []) {
            $out['exceptions'] = $names['exceptions'];
        }

        return $out;
    }

    /**
     * @param array{mode: string, languages: list<string>, remove_commentary: bool, remove_sdh: bool, keep_forced: bool, remove_no_language: bool, one_per_language: bool, if_none_match: string} $keep
     * @return array<string, mixed>
     */
    private static function keepRecipe(array $keep, StreamKind $kind): array
    {
        if ($keep['mode'] === KeepMode::Leave->value) {
            return ['mode' => $keep['mode']];
        }
        $out = ['mode' => $keep['mode'], 'languages' => $keep['languages']];
        if ($kind === StreamKind::Audio) {
            $out['remove_commentary'] = $keep['remove_commentary'];
        } else {
            $out['keep_forced'] = $keep['keep_forced'];
            $out['remove_sdh'] = $keep['remove_sdh'];
        }
        $out['remove_no_language'] = $keep['remove_no_language'];
        $out['one_per_language'] = $keep['one_per_language'];
        $out['if_none_match'] = $keep['if_none_match'];

        return $out;
    }

    /**
     * @param SortRuleState $rule
     * @return array<string, mixed>
     */
    private static function ruleRecipe(array $rule): array
    {
        $criterion = SortCriterion::from($rule['by']);

        return $criterion->ranksByValues()
            ? ['by' => $rule['by'], 'values' => $rule['values']]
            : ['by' => $rule['by'], 'direction' => $rule['direction']];
    }

    /** @return array<string, string> */
    private static function withLanguage(string $mode, string $language, string $languageMode): array
    {
        return $mode === $languageMode && $language !== ''
            ? ['mode' => $mode, 'language' => $language]
            : ['mode' => $mode];
    }

    /**
     * A typed track number as an integer, or the text as typed, which the parser refuses with
     * its own message.
     */
    private static function position(string $value): int|string
    {
        return preg_match('/^\d{1,3}$/', $value) === 1 ? (int) $value : $value;
    }

    /**
     * The sort rules of a recipe or a form. A criterion the track type does not offer is
     * dropped, and a direction the criterion does not offer reads as its first one.
     *
     * @return list<SortRuleState>
     */
    private static function rules(mixed $raw, StreamKind $kind): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $rules = [];
        foreach ($raw as $rawRule) {
            $rule = Cast::toStringKeyedArray($rawRule);
            $criterion = SortCriterion::tryFrom(Cast::toString($rule['by'] ?? ''));
            if ($criterion === null || !in_array($criterion, SortCriterion::offeredFor($kind), true)) {
                continue;
            }
            $directions = array_map(static fn($direction): string => $direction->value, $criterion->directions());
            $direction = Cast::toString($rule['direction'] ?? '');
            $rules[] = [
                'by' => $criterion->value,
                'values' => self::stringList($rule['values'] ?? []),
                'direction' => in_array($direction, $directions, true) ? $direction : ($directions[0] ?? ''),
            ];
        }

        return $rules;
    }

    /**
     * The rule Add Sort Rule appends: the first criterion no rule uses yet.
     *
     * @param list<SortRuleState> $rules
     * @return SortRuleState|null
     */
    private static function nextRule(array $rules, StreamKind $kind): ?array
    {
        $used = array_column($rules, 'by');
        foreach (SortCriterion::offeredFor($kind) as $criterion) {
            if (!in_array($criterion->value, $used, true)) {
                $directions = $criterion->directions();

                return ['by' => $criterion->value, 'values' => [], 'direction' => $directions === [] ? '' : $directions[0]->value];
            }
        }

        return null;
    }

    /**
     * The list with the item at `$from` taken out and put back at `$to`. A position outside
     * the list changes nothing.
     *
     * @template T
     * @param list<T> $items
     * @return list<T>
     */
    private static function moved(array $items, int $from, int $to): array
    {
        if (!isset($items[$from]) || !isset($items[$to]) || $from === $to) {
            return $items;
        }
        $item = $items[$from];
        array_splice($items, $from, 1);
        array_splice($items, $to, 0, [$item]);

        return $items;
    }

    /**
     * The sort rules with the Language rule ranking the languages of Tracks to Keep, in
     * their order. Without a Language rule, one is appended.
     *
     * @param list<SortRuleState> $rules
     * @param list<string> $languages
     * @return list<SortRuleState>
     */
    private static function withKeptLanguages(array $rules, array $languages): array
    {
        if ($languages === []) {
            return $rules;
        }
        foreach ($rules as $position => $rule) {
            if ($rule['by'] === SortCriterion::Language->value) {
                $rules[$position]['values'] = $languages;

                return $rules;
            }
        }
        $rules[] = ['by' => SortCriterion::Language->value, 'values' => $languages, 'direction' => ''];

        return $rules;
    }

    /**
     * The Track Names exceptions of a recipe or a form. A role the track type does not offer
     * is dropped, and so is a role an earlier exception already uses.
     *
     * @return list<NamesExceptionState>
     */
    private static function namesExceptions(mixed $raw, StreamKind $kind): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $offered = array_map(static fn(NamesRole $role): string => $role->value, NamesRole::offeredFor($kind));
        $exceptions = [];
        foreach ($raw as $rawException) {
            $exception = Cast::toStringKeyedArray($rawException);
            $role = Cast::toString($exception['role'] ?? '');
            if (!in_array($role, $offered, true) || in_array($role, array_column($exceptions, 'role'), true)) {
                continue;
            }
            $exceptions[] = ['role' => $role, 'template' => Cast::toString($exception['template'] ?? '')];
        }

        return $exceptions;
    }

    /**
     * The exceptions after one structural edit. Add appends the first role no exception uses
     * yet, with the word `{properties}` writes for that role as its template.
     *
     * @param list<NamesExceptionState> $exceptions
     * @return list<NamesExceptionState>
     */
    private static function editedExceptions(array $exceptions, StreamKind $kind, string $edit, int $index, int $to): array
    {
        if ($edit === 'add') {
            $used = array_column($exceptions, 'role');
            foreach (NamesRole::offeredFor($kind) as $role) {
                if (!in_array($role->value, $used, true)) {
                    $exceptions[] = ['role' => $role->value, 'template' => SettingsRegistry::TRACK_TITLE_PROPERTY_WORDS[$role->value] ?? ''];
                    break;
                }
            }
        } elseif ($edit === 'remove' && isset($exceptions[$index])) {
            array_splice($exceptions, $index, 1);
        } elseif ($edit === 'move') {
            $exceptions = self::moved($exceptions, $index, $to);
        }

        return $exceptions;
    }

    /**
     * The track type whose Track Names exceptions an edit target names, or null for any
     * other target.
     *
     * @return 'audio'|'text'|null
     */
    private static function exceptionsKind(string $target): ?string
    {
        return match ($target) {
            'audio.names.exceptions' => 'audio',
            'text.names.exceptions' => 'text',
            default => null,
        };
    }

    /**
     * The track type whose sort rules an edit target names, or null for a target this form
     * does not have.
     *
     * @return 'audio'|'text'|null
     */
    private static function editKind(string $target): ?string
    {
        return match ($target) {
            'audio.order.rules' => 'audio',
            'text.order.rules' => 'text',
            default => null,
        };
    }

    /**
     * The value when it is one the setting offers, else the default, which is Leave as Is.
     *
     * @param list<\BackedEnum> $offered
     */
    private static function mode(mixed $raw, array $offered, string $default = 'leave'): string
    {
        $value = Cast::toString($raw);
        foreach ($offered as $case) {
            if ($case->value === $value) {
                return $value;
            }
        }

        return $default;
    }

    /**
     * A language or format list: a stored list, or the comma-joined string a token field
     * posts. Blanks and repeats are dropped, and the list stops at {@see self::MAX_VALUES}.
     *
     * @return list<string>
     */
    private static function stringList(mixed $raw): array
    {
        $items = is_string($raw) ? [$raw] : (is_array($raw) ? $raw : []);
        $values = [];
        foreach ($items as $item) {
            $parts = explode(',', is_scalar($item) ? (string) $item : '');
            foreach (Cast::toTrimmedNonEmptyStringList($parts) as $value) {
                if (!in_array($value, $values, true) && count($values) < self::MAX_VALUES) {
                    $values[] = $value;
                }
            }
        }

        return $values;
    }

}
