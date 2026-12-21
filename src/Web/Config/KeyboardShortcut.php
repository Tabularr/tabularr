<?php

declare(strict_types=1);

namespace App\Web\Config;

use App\Web\Presenters\OptionName;

/**
 * The commands a key can run, and the keys each is bound to before any change.
 *
 * The value is the command id the browser registers a handler under in `app/shortcuts`, and
 * `tests/js/shortcut-ownership-contract.test.js` holds the two sides to the same ids. A chord
 * is the spelling {@see KeyboardChord} defines. docs/KEYBOARD_SHORTCUTS.md is the design.
 */
enum KeyboardShortcut: string
{
    case NewWindow = 'window.new';
    case Back = 'history.back';
    case Forward = 'history.forward';
    case Reload = 'page.reload';
    case Search = 'search.focus';
    case ShowShortcuts = 'help.shortcuts';
    case OpenHelp = 'help.open';
    case CopyFiles = 'files.copy';
    case CutFiles = 'files.cut';
    case PasteFiles = 'files.paste';
    case Rename = 'files.rename';
    case MoveToTrash = 'files.trash';
    case MoveUp = 'table.up';
    case MoveDown = 'table.down';
    case MoveLeft = 'table.left';
    case MoveRight = 'table.right';
    case PageUp = 'table.page-up';
    case PageDown = 'table.page-down';
    case FirstRow = 'table.first';
    case LastRow = 'table.last';
    case Open = 'table.open';
    case ShowDetails = 'table.details';
    case RowMenu = 'table.menu';
    case ParentFolder = 'table.parent';
    case CopyRows = 'table.copy-rows';
    case ExtendUp = 'selection.extend-up';
    case ExtendDown = 'selection.extend-down';
    case ExtendLeft = 'selection.extend-left';
    case ExtendRight = 'selection.extend-right';
    case ExtendPageUp = 'selection.extend-page-up';
    case ExtendPageDown = 'selection.extend-page-down';
    case ExtendToFirst = 'selection.extend-first';
    case ExtendToLast = 'selection.extend-last';
    case ToggleRow = 'selection.toggle';
    case SelectAll = 'selection.all';
    case BuilderSave = 'builder.save';
    case BuilderSaveAndClose = 'builder.save-close';

    /** The name the settings search and its links reach this command's row by. */
    public function settingKey(): string
    {
        return 'keyboard.' . $this->value;
    }

    /** The command name a person reads on Settings → Keyboard. */
    public function label(): string
    {
        return match ($this) {
            self::NewWindow => 'New Window',
            self::Back => 'Back',
            self::Forward => 'Forward',
            self::Reload => 'Reload',
            self::Search => 'Search',
            self::ShowShortcuts => 'Show Shortcuts',
            self::OpenHelp => 'Open Help',
            self::CopyFiles => 'Copy Files',
            self::CutFiles => 'Cut Files',
            self::PasteFiles => 'Paste Files',
            self::Rename => 'Rename',
            self::MoveToTrash => 'Move to Trash',
            self::MoveUp => 'Move Up',
            self::MoveDown => 'Move Down',
            self::MoveLeft => 'Move Left',
            self::MoveRight => 'Move Right',
            self::PageUp => 'Page Up',
            self::PageDown => 'Page Down',
            self::FirstRow => 'First Row',
            self::LastRow => 'Last Row',
            self::Open => 'Open',
            self::ShowDetails => 'Show Details',
            self::RowMenu => 'Row Menu',
            self::ParentFolder => 'Parent Folder',
            self::CopyRows => 'Copy Rows as Text',
            self::ExtendUp => 'Extend Up',
            self::ExtendDown => 'Extend Down',
            self::ExtendLeft => 'Extend Left',
            self::ExtendRight => 'Extend Right',
            self::ExtendPageUp => 'Extend Page Up',
            self::ExtendPageDown => 'Extend Page Down',
            self::ExtendToFirst => 'Extend to First Row',
            self::ExtendToLast => 'Extend to Last Row',
            self::ToggleRow => 'Toggle Row',
            self::SelectAll => 'Select All',
            self::BuilderSave => 'Save',
            self::BuilderSaveAndClose => 'Save & Close',
        };
    }

    /** What the command does, in the settings search, as plain words. */
    public function description(): string
    {
        return OptionName::plain($this->shortcutDescriptionHtml());
    }

    /** What the command does, under its name on Settings → Keyboard, with the controls it names marked. */
    public function shortcutDescriptionHtml(): string
    {
        return match ($this) {
            self::NewWindow => 'Opens another desktop app window on the same page.',
            self::Back => 'Goes back to the previous page, folder, or filter.',
            self::Forward => 'Goes forward again after ' . OptionName::html('Back') . '.',
            self::Reload => 'Loads the page again at the same address, so the table opens on the same folder.',
            self::Search => 'Puts the caret in the search box. On a settings page it searches the settings.',
            self::ShowShortcuts => 'Lists every key and the command it runs.',
            self::OpenHelp => 'Opens the help panel at the help page of the dialog in front. With no dialog open, it opens the help page of the page you are on, and with none, the list of every help page. A confirm prompt opens only its own help page.',
            self::CopyFiles => 'Copies the selected files, or the highlighted row, so pasting puts a copy in another folder. A browser also copies their paths as text.',
            self::CutFiles => 'Cuts the selected files, or the highlighted row, so pasting them moves them.',
            self::PasteFiles => 'Pastes the copied or cut files into the open folder, after asking.',
            self::Rename => 'Renames the highlighted file or folder. With several files selected it renames them together.',
            self::MoveToTrash => 'Moves the selected files and folders, or the highlighted row, to the trash after asking.',
            self::MoveUp => 'Highlights the row above, as a click on it does.',
            self::MoveDown => 'Highlights the row below, as a click on it does.',
            self::MoveLeft => 'Highlights the title to the left in ' . OptionName::html('Posters View') . '.',
            self::MoveRight => 'Highlights the title to the right in ' . OptionName::html('Posters View') . '.',
            self::PageUp => 'Highlights the row a screen above.',
            self::PageDown => 'Highlights the row a screen below.',
            self::FirstRow => 'Highlights the first row of the table.',
            self::LastRow => 'Highlights the last row of the table.',
            self::Open => 'Opens the highlighted folder or file, as a double-click does.',
            self::ShowDetails => 'Shows the highlighted row in the media panel.',
            self::RowMenu => 'Opens the menu of the highlighted row, as a right-click does.',
            self::ParentFolder => 'Goes up to the folder that holds the open folder.',
            self::CopyRows => 'Copies the selected rows, or the highlighted row, as text with a tab between cells and a first line naming the columns, for pasting into a spreadsheet.',
            self::ExtendUp => 'Checks every row from where the selection started to the row above.',
            self::ExtendDown => 'Checks every row from where the selection started to the row below.',
            self::ExtendLeft => 'Checks every title from where the selection started to the one on the left in ' . OptionName::html('Posters View') . '.',
            self::ExtendRight => 'Checks every title from where the selection started to the one on the right in ' . OptionName::html('Posters View') . '.',
            self::ExtendPageUp => 'Checks every row from where the selection started to the row a screen above.',
            self::ExtendPageDown => 'Checks every row from where the selection started to the row a screen below.',
            self::ExtendToFirst => 'Checks every row from where the selection started to the first row.',
            self::ExtendToLast => 'Checks every row from where the selection started to the last row.',
            self::ToggleRow => 'Checks or unchecks the highlighted row.',
            self::SelectAll => 'Checks every matching row, as the header checkbox does.',
            self::BuilderSave => 'Saves the preset in the builder in front and keeps the builder open, as its ' . OptionName::html('Save') . ' does, and saves the edits of the cues in the ' . OptionName::html('Edit') . ' step of ' . OptionName::html('Edit Subtitles') . '.',
            self::BuilderSaveAndClose => 'Saves the preset in the builder in front and closes the builder, as its ' . OptionName::html('Save & Close') . ' does.',
        };
    }

    /** The section of Settings → Keyboard the command is listed in. */
    public function group(): KeyboardShortcutGroup
    {
        return match ($this) {
            self::NewWindow => KeyboardShortcutGroup::Window,
            self::Back, self::Forward, self::Reload, self::Search, self::ShowShortcuts, self::OpenHelp => KeyboardShortcutGroup::Navigation,
            self::CopyFiles, self::CutFiles, self::PasteFiles, self::Rename, self::MoveToTrash => KeyboardShortcutGroup::Files,
            self::MoveUp, self::MoveDown, self::MoveLeft, self::MoveRight, self::PageUp, self::PageDown, self::FirstRow, self::LastRow,
            self::Open, self::ShowDetails, self::RowMenu, self::ParentFolder, self::CopyRows => KeyboardShortcutGroup::Table,
            self::ExtendUp, self::ExtendDown, self::ExtendLeft, self::ExtendRight, self::ExtendPageUp, self::ExtendPageDown,
            self::ExtendToFirst, self::ExtendToLast, self::ToggleRow, self::SelectAll => KeyboardShortcutGroup::Selection,
            self::BuilderSave, self::BuilderSaveAndClose => KeyboardShortcutGroup::Builders,
        };
    }

    /**
     * The keys the command is bound to until someone changes them.
     *
     * @return list<string>
     */
    public function defaultChords(): array
    {
        return match ($this) {
            self::NewWindow => ['Ctrl+N'],
            self::Back => ['Alt+ArrowLeft'],
            self::Forward => ['Alt+ArrowRight'],
            self::Reload => ['F5', 'Ctrl+R'],
            self::Search => ['/'],
            self::ShowShortcuts => ['?'],
            self::OpenHelp => ['F1'],
            self::CopyFiles => ['Ctrl+C'],
            self::CutFiles => ['Ctrl+X'],
            self::PasteFiles => ['Ctrl+V'],
            self::Rename => ['F2'],
            self::MoveToTrash => ['Delete', 'Ctrl+Backspace'],
            self::MoveUp => ['ArrowUp'],
            self::MoveDown => ['ArrowDown'],
            self::MoveLeft => ['ArrowLeft'],
            self::MoveRight => ['ArrowRight'],
            self::PageUp => ['PageUp'],
            self::PageDown => ['PageDown'],
            self::FirstRow => ['Home'],
            self::LastRow => ['End'],
            self::Open => ['Enter'],
            self::ShowDetails => ['Alt+Enter'],
            self::RowMenu => ['Shift+F10', 'ContextMenu'],
            self::ParentFolder => ['Backspace', 'Alt+ArrowUp'],
            self::CopyRows => [],
            self::ExtendUp => ['Shift+ArrowUp'],
            self::ExtendDown => ['Shift+ArrowDown'],
            self::ExtendLeft => ['Shift+ArrowLeft'],
            self::ExtendRight => ['Shift+ArrowRight'],
            self::ExtendPageUp => ['Shift+PageUp'],
            self::ExtendPageDown => ['Shift+PageDown'],
            self::ExtendToFirst => ['Shift+Home'],
            self::ExtendToLast => ['Shift+End'],
            self::ToggleRow => ['Space', 'Ctrl+Space'],
            self::SelectAll => ['Ctrl+A'],
            self::BuilderSave => ['Ctrl+S'],
            self::BuilderSaveAndClose => ['Ctrl+Enter'],
        };
    }

    /** Where the command runs. A browser tab leaves a desktop command's keys to itself. */
    public function surface(): KeyboardShortcutSurface
    {
        return match ($this) {
            self::NewWindow, self::Back, self::Forward, self::Reload => KeyboardShortcutSurface::Desktop,
            default => KeyboardShortcutSurface::Both,
        };
    }

    /** Where the command's keys work. Two commands share a key only when their scopes never meet. */
    public function scope(): KeyboardShortcutScope
    {
        if ($this === self::Rename || $this === self::MoveToTrash) {
            return KeyboardShortcutScope::MediaTable;
        }

        return match ($this->group()) {
            KeyboardShortcutGroup::Table, KeyboardShortcutGroup::Selection => KeyboardShortcutScope::MediaTable,
            KeyboardShortcutGroup::Builders => KeyboardShortcutScope::Builder,
            default => KeyboardShortcutScope::Global,
        };
    }
}
