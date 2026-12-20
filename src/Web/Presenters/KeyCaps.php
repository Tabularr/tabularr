<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\CommandKey;
use App\Web\Config\KeyboardChord;

/**
 * The key caps of a command's keys, such as `Ctrl` + `A` or `Del`, from chords in the spelling
 * {@see KeyboardChord} defines, with `Cmd` in place of `Ctrl` for a person on a Mac.
 *
 * Settings → Keyboard and the shortcuts dialog draw keys through it, and `app/settings-keyboard`
 * builds the same markup for the key the capture popover records.
 */
final readonly class KeyCaps
{
    /**
     * The chords as caps, with "or" between two of them, or `$none` when there are none.
     *
     * @param list<string> $chords The chords in their one spelling.
     * @param string       $none   The text for a command with no key.
     */
    public static function html(array $chords, string $none = 'No Key'): string
    {
        if ($chords === []) {
            return '<span class="key-caps"><span class="key-caps-none">' . ViewEscape::escape($none) . '</span></span>';
        }

        $html = '';
        $commandKey = CommandKey::current();
        foreach ($chords as $index => $chord) {
            if ($index > 0) {
                $html .= '<span class="key-caps-or">or</span>';
            }
            $html .= '<span class="key-caps-chord">';
            foreach (KeyboardChord::keys($chord, $commandKey) as $position => $key) {
                if ($position > 0) {
                    $html .= '<span class="key-caps-plus" aria-hidden="true">+</span>';
                }
                $html .= '<kbd class="key-caps-key">' . ViewEscape::escape($key) . '</kbd>';
            }
            $html .= '</span>';
        }

        return '<span class="key-caps">' . $html . '</span>';
    }
}
