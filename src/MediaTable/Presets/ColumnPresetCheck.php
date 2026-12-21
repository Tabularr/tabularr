<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\VisibleText;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;

/** Checks the columns of a column preset before the builder shows them or a save stores them. */
final class ColumnPresetCheck
{
    private function __construct() {}

    /**
     * What makes the preset too large to save, or null.
     *
     * @param array<int|string, mixed> $columns
     */
    public static function tooLarge(array $columns): ?string
    {
        if (count($columns) > PresetLimits::COLUMNS) {
            return 'A preset takes at most ' . CountFormatter::format(PresetLimits::COLUMNS) . ' columns. This one has ' . CountFormatter::format(count($columns)) . '.';
        }
        $ordinal = 0;
        foreach ($columns as $column) {
            $ordinal++;
            $label = is_array($column) ? Cast::toString($column['label'] ?? '') : '';
            if (mb_strlen(VisibleText::clean($label)) > PresetLimits::LABEL_LENGTH) {
                return 'Column ' . $ordinal . ' has a name longer than ' . PresetLimits::LABEL_LENGTH . ' characters.';
            }
        }

        return null;
    }

    /**
     * The columns the app knows, and a note for each other one. A preset that had columns and has
     * none left fails.
     *
     * @param array<int|string, mixed> $columns
     * @return Result<array{columns: list<array<string, mixed>>, notes: list<PresetNote>}>
     */
    public static function forImport(array $columns): Result
    {
        $tooLarge = self::tooLarge($columns);
        if ($tooLarge !== null) {
            return self::failure($tooLarge);
        }
        $known = MediaColumnReferenceCatalog::columns();
        $kept = [];
        $notes = [];
        $ordinal = 0;
        foreach ($columns as $column) {
            $ordinal++;
            $label = 'Column ' . $ordinal;
            if (!is_array($column)) {
                $notes[] = new PresetNote($label . ' is not a column.', 'It was left out.');
                continue;
            }
            $key = trim(Cast::toString($column['key'] ?? $column['column_key'] ?? ''));
            if (!isset($known[$key])) {
                $notes[] = new PresetNote($label . ': ' . PresetNote::quote($key) . ' is not a column this version knows.', 'The column was left out.');
                continue;
            }
            if (VisibleText::hidesCharacters(Cast::toString($column['label'] ?? ''))) {
                $notes[] = new PresetNote($label . ' has characters in its name that do not show.', 'They were removed.');
            }
            $given = ['key' => $key] + array_map(
                static fn(mixed $part): bool|string => is_bool($part) ? $part : Cast::toString($part),
                Cast::toStringKeyedArray($column),
            );
            $kept[] = $given;
            array_push($notes, ...self::changes($column, $given, $label));
        }
        if ($kept === [] && $columns !== []) {
            return self::failure('No column of this preset can be used. ' . $notes[0]->problem);
        }
        $kept = array_values(MediaColumnReferenceCatalog::normalizePresetColumns($kept, fallbackToDefault: false));

        return Result::successWithArray(['columns' => $kept, 'notes' => $notes], 'Checked ' . CountFormatter::withNoun(count($kept), 'column', 'columns') . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What a column the app knows loses: a format or a width it does not take, and its unknown parts.
     *
     * @param array<array-key, mixed> $column As the preset gives it.
     * @param array<string, bool|string> $given The same as texts and flags.
     * @return list<PresetNote>
     */
    private static function changes(array $column, array $given, string $label): array
    {
        $stored = array_first(MediaColumnReferenceCatalog::normalizePresetColumns([$given], fallbackToDefault: false)) ?? [];
        $notes = [];
        foreach (['format', 'width'] as $part) {
            $value = trim(Cast::toString($given[$part] ?? ''));
            if (!in_array($value, ['', 'auto'], true) && ($stored[$part] ?? '') === 'auto') {
                $notes[] = new PresetNote($label . ': ' . PresetNote::quote($value) . ' is not a ' . $part . ' this column takes.', 'Its ' . $part . NameMark::fromStars(' is *Auto*.'));
            }
        }
        $unknown = UnknownPresetParts::note($column, UnknownPresetParts::COLUMN, 'a column', $label);

        return $unknown === null ? $notes : [...$notes, $unknown];
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
