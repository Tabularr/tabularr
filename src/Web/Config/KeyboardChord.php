<?php

declare(strict_types=1);

namespace App\Web\Config;

/**
 * The spelling of a key combination, which `chordFromEvent()` in `app/shortcuts` builds in the browser.
 *
 * A chord is `Ctrl+Alt+Shift+Key` with each modifier optional and in that order. `Ctrl` stands
 * for Ctrl, or Cmd on a Mac, where {@see CommandKey} says what a person reads. A letter is upper case, a named key is its `KeyboardEvent.key`
 * name, and the space bar is `Space`. A punctuation key is the character it types and never carries Shift,
 * because Shift is how the character is typed. Escape and Tab are never a chord, because
 * `app/escape-layers` owns the one and focus moves on the other.
 */
final class KeyboardChord
{
    /** @var list<string> The `KeyboardEvent.key` names a chord may end in. */
    private const array NAMED_KEYS = [
        'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Enter', 'Delete', 'Backspace',
        'Insert', 'Home', 'End', 'PageUp', 'PageDown', 'Space', 'ContextMenu',
    ];

    /** @var array<string, string> The key caps whose label differs from the key's name. */
    private const array KEY_LABELS = [
        'ArrowUp' => 'Up', 'ArrowDown' => 'Down', 'ArrowLeft' => 'Left', 'ArrowRight' => 'Right',
        'Delete' => 'Del', 'Insert' => 'Ins', 'PageUp' => 'Page Up', 'PageDown' => 'Page Down',
        'ContextMenu' => 'Menu', 'Escape' => 'Esc',
    ];

    /**
     * @var array<string, string> The keys a Mac's keyboard names otherwise: the key above Return
     *      is Delete there and sends Backspace, and the forward delete is Fn with Delete on a
     *      laptop's keyboard.
     */
    private const array MAC_KEY_LABELS = ['Backspace' => 'Delete', 'Delete' => 'Fn+Delete'];

    /** @var string The characters a punctuation key may type. */
    private const string PUNCTUATION = '`~!@#$%^&*()-_=+[]{}\\|;:\'",.<>/?';

    /**
     * The chord in its one spelling, or null when the text is not a chord.
     *
     * Modifier names are read case-insensitively, and `Control`, `Cmd` and `Meta` all read as
     * `Ctrl`, so a hand-edited setting still resolves.
     */
    public static function normalize(string $text): ?string
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        // A trailing plus is the plus key itself, as in `Ctrl++`.
        $key = str_ends_with($text, '++') || $text === '+' ? '+' : null;
        $parts = explode('+', $key === null ? $text : substr($text, 0, -1));
        if ($key === null) {
            $key = (string) array_pop($parts);
        } elseif ($parts !== [] && end($parts) === '') {
            array_pop($parts);
        }

        $modifiers = [];
        foreach ($parts as $part) {
            $modifier = self::modifier($part);
            if ($modifier === null || in_array($modifier, $modifiers, true)) {
                return null;
            }
            $modifiers[] = $modifier;
        }

        $name = self::keyName($key);
        if ($name === null) {
            return null;
        }
        if (str_contains(self::PUNCTUATION, $name)) {
            $modifiers = array_values(array_diff($modifiers, ['Shift']));
        }

        $ordered = array_values(array_intersect(['Ctrl', 'Alt', 'Shift'], $modifiers));
        $ordered[] = $name;

        return implode('+', $ordered);
    }

    /**
     * The key caps a person reads for a chord in its one spelling, such as `Ctrl` and `Page Down`,
     * with the command key of the computer they read it on.
     *
     * @return list<string>
     */
    public static function keys(string $chord, CommandKey $commandKey): array
    {
        if ($chord === '+') {
            return ['+'];
        }
        $parts = str_ends_with($chord, '++') ? [...explode('+', substr($chord, 0, -2)), '+'] : explode('+', $chord);

        $ctrl = $commandKey->with((string) end($parts))->label();
        $labels = $commandKey === CommandKey::Cmd ? self::MAC_KEY_LABELS + self::KEY_LABELS : self::KEY_LABELS;
        $caps = [];
        foreach ($parts as $part) {
            $label = $part === 'Ctrl' ? $ctrl : $labels[$part] ?? $part;
            array_push($caps, ...($label === '+' ? ['+'] : explode('+', $label)));
        }

        return $caps;
    }

    /** A chord written out for a sentence, such as `Ctrl+Page Down`. */
    public static function display(string $chord, CommandKey $commandKey): string
    {
        return implode('+', self::keys($chord, $commandKey));
    }

    private static function modifier(string $part): ?string
    {
        return match (strtolower(trim($part))) {
            'ctrl', 'control', 'cmd', 'meta' => 'Ctrl',
            'alt', 'option' => 'Alt',
            'shift' => 'Shift',
            default => null,
        };
    }

    private static function keyName(string $key): ?string
    {
        if ($key === '') {
            return null;
        }
        if (strlen($key) === 1) {
            if (ctype_alpha($key)) {
                return strtoupper($key);
            }
            if (ctype_digit($key) || str_contains(self::PUNCTUATION, $key)) {
                return $key;
            }

            return null;
        }
        if (preg_match('/^F([1-9]|1\d|2[0-4])$/i', $key, $match) === 1) {
            return 'F' . $match[1];
        }
        foreach (self::NAMED_KEYS as $named) {
            if (strcasecmp($named, $key) === 0) {
                return $named;
            }
        }

        return null;
    }
}
