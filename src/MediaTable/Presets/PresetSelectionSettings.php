<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\VisibleText;

/**
 * Translates the seven settings that hold a preset choice between `ui_presets` row ids and preset
 * names, so a settings bundle can carry the choice to another installation.
 *
 * Four hold what the Media Table was last used with, `media_table.last_column_preset_id`,
 * `media_table.last_posters_column_preset_id`, `media_table.last_filter_preset_id`, and
 * `media_table.last_style_preset_ids`. Three hold what it
 * opens with, `ui.default_column_preset`, `ui.default_filter_preset`, and
 * `ui.default_style_presets`. All of them store AUTOINCREMENT ids, and id `1` is some other preset
 * on the receiving machine. That is the hazard that keeps `tag_workspace` presets out of a bundle.
 * See {@see UiPresetRepository::PORTABLE_TYPES}.
 *
 * A translated row therefore ships with its `value` neutralized to the setting's word for no
 * preset and the choice carried alongside as `preset_names`. An importer that ignores the extra
 * field lands on no preset, which is the safe direction. One that reads it resolves the names
 * against its own rows. A setting's own words, such as `last_used`, travel as they are.
 */
final class PresetSelectionSettings
{
    /**
     * A map of Media Table control key to the `ui_presets` type its choice names.
     *
     * It is keyed by control rather than by setting key, because
     * {@see MediaControlRegistry} owns the setting names and the nothing-selected defaults.
     * This class knows only which controls point at presets.
     *
     * @var array<string, string>
     */
    public const array TRANSLATED_CONTROLS = [
        'column_preset' => 'column',
        'posters_column_preset' => 'column',
        'filter_preset' => 'filter',
        'styles'        => 'style',
    ];

    /**
     * What Settings, Media Table calls the setting that holds each control's default. The Posters
     * view's preset has no such setting.
     *
     * @var array<string, string>
     */
    private const array SETTING_LABELS = [
        'column_preset' => 'Default Column Preset',
        'filter_preset' => 'Default Filter Preset',
        'styles'        => 'Default Style Presets',
    ];

    /** A default's word for no preset. The Media Table reads a default whose preset is gone as this. */
    private const string WORD_NONE = '__none__';

    /** A default's word, in a setting that holds several presets, for every one of them. */
    private const string WORD_ALL = '__all__';

    /**
     * Values of a last-used setting that are not ids and survive a round trip untouched.
     * `__all__` means every style preset, which stays true whatever the local ids are.
     *
     * @var list<string>
     */
    private const array LAST_USED_WORDS = ['', '__all__', '__none__'];

    /**
     * The same for a default that holds one preset.
     *
     * @var list<string>
     */
    private const array SINGLE_WORDS = ['last_used', self::WORD_NONE];

    /**
     * The preset a default that holds one preset names, or null when it holds a word such as
     * `last_used` or `__none__`. The Media Table's script reads the setting the same way.
     */
    public static function chosenPresetId(string $value): ?int
    {
        $value = trim($value);
        // Every word of a default holds a letter, so only digits name a preset.
        if (!ctype_digit($value)) {
            return null;
        }
        $id = (int) $value;

        return $id > 0 ? $id : null;
    }

    /** The empty, locked style preset that installs had before V207. An older bundle can name it. */
    public const string LOCKED_STYLE_PRESET = 'Default';

    public function __construct(
        private readonly UiPresetRepository $uiPresetRepository,
        private readonly ResultHandler      $resultHandler,
    ) {}

    /**
     * A map of setting key to what its value can be, resolved through
     * {@see MediaControlRegistry} so renaming a control renames it here too. `sentinel` is the
     * value for no preset, `words` are the values that are not ids, and `label` names a default
     * on screen and is null for a last-used setting.
     *
     * @return array<string, array{type: string, sentinel: string, words: list<string>, multiple: bool, label: ?string}>
     */
    public static function translatedKeys(): array
    {
        $out = [];
        foreach (self::TRANSLATED_CONTROLS as $controlKey => $presetType) {
            $descriptor = MediaControlRegistry::descriptor($controlKey);
            if ($descriptor === null) {
                continue;
            }
            if ($descriptor['settingKey'] !== null) {
                $out[$descriptor['settingKey']] = [
                    'type'     => $presetType,
                    'sentinel' => $descriptor['default'],
                    'words'    => self::LAST_USED_WORDS,
                    'multiple' => $descriptor['multiValue'],
                    'label'    => null,
                ];
            }
            if ($descriptor['gate'] !== null) {
                $out[$descriptor['gate']] = [
                    'type'     => $presetType,
                    'sentinel' => self::WORD_NONE,
                    'words'    => $descriptor['multiValue'] ? [...self::SINGLE_WORDS, self::WORD_ALL] : self::SINGLE_WORDS,
                    'multiple' => $descriptor['multiValue'],
                    'label'    => self::SETTING_LABELS[$controlKey] ?? null,
                ];
            }
        }

        return $out;
    }

    public static function isTranslated(string $key): bool
    {
        return isset(self::translatedKeys()[$key]);
    }

    /** The value that means "nothing selected" for a translated key. */
    public static function sentinelFor(string $key): string
    {
        return self::translatedKeys()[$key]['sentinel'] ?? '';
    }

    /** What the screen calls a default, or null for a last-used setting. */
    public static function defaultLabel(string $key): ?string
    {
        return self::translatedKeys()[$key]['label'] ?? null;
    }

    /**
     * Whether a selection of this key names the style preset that was locked, or one of its name.
     * A default never does, because a bundle from before V207 carries a default's ids and no name.
     */
    public static function isLockedStylePreset(string $key, string $name): bool
    {
        $setting = self::translatedKeys()[$key] ?? null;

        return $setting !== null
            && $setting['type'] === 'style'
            && $setting['label'] === null
            && strcasecmp(trim($name), self::LOCKED_STYLE_PRESET) === 0;
    }

    /** Whether a value is one of the setting's words rather than a list of row ids. */
    public static function isWord(string $key, string $value): bool
    {
        return in_array(trim($value), self::translatedKeys()[$key]['words'] ?? [], true);
    }

    /** Whether a value holds row ids and nothing else. */
    public static function isIdList(string $value): bool
    {
        $ids = self::split($value);

        return $ids !== [] && array_all($ids, static fn(string $id): bool => ctype_digit($id));
    }

    /**
     * The exported form of a translated row: the neutral sentinel plus the selected
     * preset names. A selection that is already a word carries no names, and neither does one
     * whose presets are all gone.
     *
     * @return Result<array{value: string, preset_names: list<string>}>
     */
    public function toNames(string $key, string $value): Result
    {
        ['type' => $type, 'sentinel' => $sentinel] = self::translatedKeys()[$key];

        if (self::isWord($key, $value)) {
            /** @var Result<array{value: string, preset_names: list<string>}> $passthrough */
            $passthrough = Result::successWithArray(
                ['value' => trim($value), 'preset_names' => []],
                $key . ' carries a word; nothing to translate.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
            return $passthrough;
        }

        $identities = $this->uiPresetRepository->listPresetIdentities()->log($this->resultHandler, __METHOD__);
        if ($identities->isFailure()) {
            return Result::databaseFailure('Preset identities could not be read: ' . $identities->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $namesById = [];
        foreach ($identities->getValue() as $identity) {
            if ($identity['type'] === $type) {
                $namesById[$identity['id']] = $identity['name'];
            }
        }

        $names = [];
        foreach (self::split($value) as $id) {
            if (ctype_digit($id) && isset($namesById[(int) $id])) {
                $names[] = $namesById[(int) $id];
            }
        }

        /** @var Result<array{value: string, preset_names: list<string>}> $result */
        $result = Result::successWithArray(
            ['value' => $sentinel, 'preset_names' => $names],
            'Translated ' . $key . ' to ' . CountFormatter::withNoun(count($names), 'name', 'names') . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * The local value for a translated row, which is the names resolved against this
     * installation's presets, and the names that are not here. `value` is null when none is.
     *
     * A setting that holds one preset takes the first that is here.
     *
     * @param list<string> $names
     * @return Result<array{value: ?string, missing: list<string>}>
     */
    public function toLocalValue(string $key, array $names): Result
    {
        ['type' => $type, 'multiple' => $multiple] = self::translatedKeys()[$key];

        $names = array_values(array_filter(array_map(trim(...), $names), static fn(string $name): bool => $name !== ''));
        if ($names === []) {
            /** @var Result<array{value: ?string, missing: list<string>}> $none */
            $none = Result::successWithArray(['value' => null, 'missing' => []], 'No names for ' . $key . '.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
            return $none;
        }

        $identities = $this->uiPresetRepository->listPresetIdentities()->log($this->resultHandler, __METHOD__);
        if ($identities->isFailure()) {
            return Result::databaseFailure('Preset identities could not be read: ' . $identities->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        // The same bundle's ui_presets group upserts on a case-insensitive name and cleans the
        // name it writes, so resolving a selection more strictly misses its own import. An exact
        // name wins, and a loose one that two presets share names neither.
        $exact = [];
        $loose = [];
        foreach ($identities->getValue() as $identity) {
            if ($identity['type'] !== $type) {
                continue;
            }
            $exact[$identity['name']] = $identity['id'];
            $looseName = self::looseName($identity['name']);
            $loose[$looseName] = array_key_exists($looseName, $loose) ? null : $identity['id'];
        }

        $ids = [];
        $missing = [];
        foreach ($names as $name) {
            $id = $exact[$name] ?? $loose[self::looseName($name)] ?? null;
            if ($id === null) {
                $missing[] = $name;
            } else {
                $ids[$id] = (string) $id;
            }
        }
        if (!$multiple) {
            $ids = array_slice($ids, 0, 1);
        }

        /** @var Result<array{value: ?string, missing: list<string>}> $result */
        $result = Result::successWithArray(
            ['value' => $ids === [] ? null : implode(',', $ids), 'missing' => array_values(array_unique($missing))],
            'Resolved ' . count($ids) . ' of ' . CountFormatter::withNoun(count($names), 'name', 'names') . ' for ' . $key . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    private static function looseName(string $name): string
    {
        return mb_strtolower(VisibleText::clean($name));
    }

    /** @return list<string> */
    private static function split(string $value): array
    {
        $parts = [];
        foreach (explode(',', $value) as $part) {
            $part = trim($part);
            if ($part !== '') {
                $parts[] = $part;
            }
        }

        return $parts;
    }
}
