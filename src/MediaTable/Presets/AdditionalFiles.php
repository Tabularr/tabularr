<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

/**
 * Adds files alongside a filtered table's matches, as selected by the Also Show menu.
 * The `additional_files` request parameter and a preset's stored default share these values.
 * `matches` explicitly selects only matching files when a preset defaults to additional files.
 */
enum AdditionalFiles: string
{
    case MatchingFiles = '';
    case WholeFolder = 'folder';
    case WholeTitle = 'title';

    /**
     * The menu uses `matches` because a combobox reads '' as no selection.
     * An absent `additional_files` request parameter opens the filter preset's default.
     */
    private const string MATCHING_FILES_MENU_VALUE = 'matches';

    public static function fromRequestValue(string $value): self
    {
        $value = strtolower(trim($value));
        if ($value === self::MATCHING_FILES_MENU_VALUE) {
            return self::MatchingFiles;
        }
        return self::tryFrom($value) ?? self::MatchingFiles;
    }

    /** Whether a value names a mode. An empty one is Only Matching Files. */
    public static function isKnown(string $value): bool
    {
        $value = strtolower(trim($value));

        return $value === self::MATCHING_FILES_MENU_VALUE || self::tryFrom($value) !== null;
    }

    /** The mode's name, as the menus list it. */
    public function label(): string
    {
        return match ($this) {
            self::MatchingFiles => 'Only Matching Files',
            self::WholeFolder => 'Files in the Same Folder',
            self::WholeTitle => 'Files for the Same Title',
        };
    }

    /** The mode's value in a menu, which is its request value except for Matching files. */
    public function menuValue(): string
    {
        return $this === self::MatchingFiles ? self::MATCHING_FILES_MENU_VALUE : $this->value;
    }

    /**
     * Lists the options shared by the toolbar and preset builder's Also Show menus.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function menuOptions(): array
    {
        return array_map(
            static fn(self $mode): array => ['value' => $mode->menuValue(), 'label' => $mode->label()],
            self::cases(),
        );
    }
}
