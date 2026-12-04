<?php

declare(strict_types=1);

namespace App\Web\Config;

/**
 * The keys the system or a browser already uses, and what that means for a binding.
 *
 * The system keeps a key from every page, so no command may take it. A browser keeps its tab
 * and window keys from a page, so only a desktop command may take one, because the desktop
 * app's window has no tabs. A browser also owns keys a page may take over, and taking one
 * is allowed with a warning. docs/KEYBOARD_SHORTCUTS.md, "Keys a page can bind".
 */
final class KeyboardKeyClaims
{
    /** @var array<string, string> The keys the system keeps, with what each does. */
    private const array SYSTEM = [
        'Alt+F4' => 'Close Window',
    ];

    /** @var array<string, string> The keys a browser never passes to a page, with what each does. */
    private const array BROWSER_RESERVED = [
        'Ctrl+N' => 'New Window',
        'Ctrl+Shift+N' => 'New Private Window',
        'Ctrl+T' => 'New Tab',
        'Ctrl+Shift+T' => 'Reopen Closed Tab',
        'Ctrl+W' => 'Close Tab',
        'Ctrl+Shift+W' => 'Close Window',
        'Ctrl+PageUp' => 'Previous Tab',
        'Ctrl+PageDown' => 'Next Tab',
        'F11' => 'Full Screen',
    ];

    /** @var array<string, string> The keys a browser uses but lets a page take, with what each does. */
    private const array BROWSER_OWNED = [
        'Ctrl+F' => 'Find',
        'F3' => 'Find Next',
        'Ctrl+P' => 'Print',
        'Ctrl+S' => 'Save Page',
        'Ctrl+D' => 'Bookmark',
        'Ctrl+L' => 'Address Bar',
        'F6' => 'Address Bar',
        'Ctrl+K' => 'Search the Web',
        'Ctrl+H' => 'History',
        'Ctrl+J' => 'Downloads',
        'Ctrl+R' => 'Reload',
        'F5' => 'Reload',
        'Ctrl+Shift+R' => 'Hard Reload',
        'Ctrl+U' => 'View Source',
        'F1' => 'Help',
        'F7' => 'Caret Browsing',
        'F10' => 'Menu Bar',
        'F12' => 'Developer Tools',
        'Ctrl+Shift+I' => 'Developer Tools',
        'Ctrl++' => 'Zoom In',
        'Ctrl+=' => 'Zoom In',
        'Ctrl+-' => 'Zoom Out',
        'Ctrl+0' => 'Reset Zoom',
        'Alt+ArrowLeft' => 'Back',
        'Alt+ArrowRight' => 'Forward',
    ];

    /** Why a command cannot take a chord, or null when it can. */
    public static function refusal(string $chord, KeyboardShortcutSurface $surface): ?string
    {
        if (isset(self::SYSTEM[$chord])) {
            return 'The system uses ' . KeyboardChord::display($chord) . ' for ' . self::SYSTEM[$chord] . ', so no command can use it.';
        }
        if (isset(self::BROWSER_RESERVED[$chord]) && $surface !== KeyboardShortcutSurface::Desktop) {
            return 'A browser keeps ' . KeyboardChord::display($chord) . ' for ' . self::BROWSER_RESERVED[$chord]
                . ' and never passes it to a page. Only a desktop app command can use it.';
        }

        return null;
    }

    /** What a command gives up by taking a chord the browser uses, or null when nothing. */
    public static function warning(string $chord): ?string
    {
        if (!isset(self::BROWSER_OWNED[$chord])) {
            return null;
        }

        return 'A browser uses ' . KeyboardChord::display($chord) . ' for ' . self::BROWSER_OWNED[$chord] . '. This command takes it over.';
    }
}
