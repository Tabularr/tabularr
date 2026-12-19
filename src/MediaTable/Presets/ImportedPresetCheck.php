<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\VisibleText;

/**
 * Checks a pasted preset before a builder shows any of it.
 *
 * The answer holds only what a save accepts. A filter with a rule the app cannot apply is
 * refused, and a column or a style preset goes on without the parts the notes name.
 *
 * @phpstan-type CheckedConfig array{config: array<int|string, mixed>, notes: list<PresetNote>}
 */
final class ImportedPresetCheck
{
    private function __construct() {}

    /**
     * @param array<int|string, mixed> $config
     * @return Result<array{name: string, config: array<int|string, mixed>, notes: list<string>}>
     */
    public static function check(string $type, string $name, array $config): Result
    {
        $shownName = VisibleText::clean($name);
        $checked = match ($type) {
            'column' => self::column($config),
            'filter' => self::filter($config),
            'style' => self::style($config),
            default => self::failure(NameMark::fromStars('This file is not a *Media Table* preset.')),
        };
        if ($checked->isFailure()) {
            return $checked;
        }
        ['config' => $kept, 'notes' => $notes] = $checked->getValue();
        $json = Json::encodeValue($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $tooLarge = $json === null ? 'The preset could not be read.' : PresetLimits::tooLarge($shownName, $json);
        if ($tooLarge !== null) {
            return self::failure($tooLarge);
        }
        if (VisibleText::hidesCharacters($name)) {
            array_unshift($notes, new PresetNote('The preset name has characters that do not show.', 'They were removed.'));
        }

        return Result::successWithArray(
            ['name' => $shownName, 'config' => $kept, 'notes' => PresetNote::sentences($notes)],
            'Checked an imported ' . $type . ' preset.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<int|string, mixed> $config
     * @return Result<CheckedConfig>
     */
    private static function column(array $config): Result
    {
        $checked = ColumnPresetCheck::forImport($config);
        if ($checked->isFailure()) {
            return $checked;
        }
        ['columns' => $columns, 'notes' => $notes] = $checked->getValue();

        return $columns === [] ? self::failure('The preset has no columns.') : self::kept($columns, $notes);
    }

    /**
     * @param array<int|string, mixed> $config
     * @return Result<CheckedConfig>
     */
    private static function filter(array $config): Result
    {
        $checked = FilterRuleCheck::forImport($config);
        if ($checked->isFailure()) {
            return $checked;
        }
        ['config' => $kept, 'notes' => $notes] = $checked->getValue();

        return $kept[UiPreset::FILTER_RULES_KEY] === [] ? self::failure('The filter has no rules.') : self::kept($kept, $notes);
    }

    /**
     * @param array<int|string, mixed> $config
     * @return Result<CheckedConfig>
     */
    private static function style(array $config): Result
    {
        $checked = StylePresetCheck::forImport($config);
        if ($checked->isFailure()) {
            return $checked;
        }
        ['config' => $kept, 'notes' => $notes] = $checked->getValue();

        return $kept['styles'] === [] ? self::failure('The preset has no styles.') : self::kept($kept, $notes);
    }

    /**
     * @param array<int|string, mixed> $config
     * @param list<PresetNote> $notes
     * @return Result<CheckedConfig>
     */
    private static function kept(array $config, array $notes): Result
    {
        return Result::successWithArray(['config' => $config, 'notes' => $notes], 'Checked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
