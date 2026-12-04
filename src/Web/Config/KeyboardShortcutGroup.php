<?php

declare(strict_types=1);

namespace App\Web\Config;

/**
 * A section of Settings → Keyboard, in the order the page lists them.
 */
enum KeyboardShortcutGroup: string
{
    case Navigation = 'page-navigation';
    case Table = 'table';
    case Selection = 'selection';
    case Files = 'files';
    case Builders = 'builders';
    case Window = 'window';

    /** The section title. */
    public function label(): string
    {
        return match ($this) {
            self::Navigation => 'Navigation',
            self::Table => 'Media Table',
            self::Selection => 'Selection',
            self::Files => 'Files',
            self::Builders => 'Builders',
            self::Window => 'Window',
        };
    }

    /** The line under the section title. */
    public function description(): string
    {
        return match ($this) {
            self::Navigation => 'Keys that move between pages, open the search, and list every key.',
            self::Table => 'Keys that move through the media table and open its rows, while the table has the focus.',
            self::Selection => 'Keys that check rows in the media table, while the table has the focus.',
            self::Files => 'Keys that rename and trash files, and copy and move them through the clipboard.',
            self::Builders => 'Keys that save the column, filter, style, or tracks preset builder in front.',
            self::Window => 'Keys for the desktop app window.',
        };
    }

    /**
     * The keys of the section no command owns, which are listed but cannot be changed.
     *
     * Escape is one, because `app/escape-layers` owns it rather than `app/shortcuts`.
     *
     * The key is the name the settings search reaches the row by.
     *
     * @return list<array{key: string, label: string, description: string, chords: list<string>}>
     */
    public function fixedKeys(): array
    {
        return match ($this) {
            self::Navigation => [[
                'key'         => 'keyboard.close',
                'label'       => 'Close',
                'description' => 'Closes the open dialog, menu, or popover. This key cannot be changed.',
                'chords'      => ['Escape'],
            ]],
            self::Selection => [[
                'key'         => 'keyboard.clear-selection',
                'label'       => 'Clear Selection',
                'description' => 'Unchecks every row once nothing is open over the table. This key cannot be changed.',
                'chords'      => ['Escape'],
            ]],
            default => [],
        };
    }

    /** The icon beside the section title. */
    public function icon(): Icon
    {
        return match ($this) {
            self::Navigation => Icon::Forward,
            self::Table => Icon::MediaTablePage,
            self::Selection => Icon::SelectAll,
            self::Files => Icon::CopyAction,
            self::Builders => Icon::Save,
            self::Window => Icon::DesktopPage,
        };
    }
}
