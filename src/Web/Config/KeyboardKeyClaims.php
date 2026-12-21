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
 *
 * The browsers of a Mac use other keys than those of Windows and Linux for some of these, so a
 * person there is warned about their own browser's keys. A key that Windows or a browser elsewhere
 * keeps is refused on a Mac too, because the saved keys are the same on every computer.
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

    /** @var list<string> The keys of `BROWSER_RESERVED` the browsers of a Mac do not use. */
    private const array NOT_ON_A_MAC = ['F11'];

    /** @var array<string, string> The keys only a Mac's browser never passes to a page, with what each does. */
    private const array MAC_BROWSER_RESERVED = [
        'Ctrl+Alt+ArrowLeft' => 'Previous Tab',
        'Ctrl+Alt+ArrowRight' => 'Next Tab',
    ];

    /**
     * The keys a Mac's browser uses but lets a page take, with what each does, from the lists
     * that Google publishes for Chrome and Mozilla for Firefox.
     *
     * @var array<string, string>
     */
    private const array MAC_BROWSER_OWNED = [
        'Ctrl+F' => 'Find',
        'Ctrl+G' => 'Find Next',
        'Ctrl+P' => 'Print',
        'Ctrl+S' => 'Save Page',
        'Ctrl+D' => 'Bookmark',
        'Ctrl+L' => 'Address Bar',
        'Ctrl+K' => 'Search the Web',
        'Ctrl+Alt+F' => 'Search the Web',
        'Ctrl+Y' => 'History',
        'Ctrl+J' => 'Downloads',
        'Ctrl+Shift+J' => 'Downloads',
        'Ctrl+R' => 'Reload',
        'Ctrl+Shift+R' => 'Hard Reload',
        'Ctrl+U' => 'View Source',
        'Ctrl+Alt+U' => 'View Source',
        'Ctrl+Alt+I' => 'Developer Tools',
        'Ctrl+,' => 'Settings',
        'Ctrl++' => 'Zoom In',
        'Ctrl+=' => 'Zoom In',
        'Ctrl+-' => 'Zoom Out',
        'Ctrl+0' => 'Reset Zoom',
        'Ctrl+[' => 'Back',
        'Ctrl+ArrowLeft' => 'Back',
        'Ctrl+]' => 'Forward',
        'Ctrl+ArrowRight' => 'Forward',
    ];

    /** Why a command cannot take a chord, or null when it can. */
    public static function refusal(string $chord, KeyboardShortcutSurface $surface, CommandKey $commandKey): ?string
    {
        $mac = $commandKey === CommandKey::Cmd;
        $key = KeyboardChord::display($chord, $commandKey);
        if (isset(self::SYSTEM[$chord])) {
            return ($mac ? 'Windows and Linux use ' : 'The system uses ') . $key . ' for ' . self::SYSTEM[$chord] . ', so no command can use it.';
        }
        $use = self::BROWSER_RESERVED[$chord] ?? ($mac ? self::MAC_BROWSER_RESERVED[$chord] ?? null : null);
        if ($use !== null && $surface !== KeyboardShortcutSurface::Desktop) {
            return ($mac && in_array($chord, self::NOT_ON_A_MAC, true) ? 'A browser on Windows or Linux keeps ' : 'A browser keeps ')
                . $key . ' for ' . $use . ' and never passes it to a page. Only a desktop app command can use it.';
        }

        return null;
    }

    /** What a command gives up by taking a chord the browser uses, or null when nothing. */
    public static function warning(string $chord, CommandKey $commandKey): ?string
    {
        $use = ($commandKey === CommandKey::Cmd ? self::MAC_BROWSER_OWNED : self::BROWSER_OWNED)[$chord] ?? null;

        return $use === null
            ? null
            : 'A browser uses ' . KeyboardChord::display($chord, $commandKey) . ' for ' . $use . '. This command takes it over.';
    }
}
