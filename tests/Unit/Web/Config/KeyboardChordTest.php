<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Web\Config\KeyboardChord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

/**
 * Mirrors: src/Web/Config/KeyboardChord.php
 *
 * The spelling here is the one `chordFromEvent()` in `app/shortcuts` builds, which
 * tests/js/shortcuts.test.js covers from the browser side, and `app/key-caps` labels the keys
 * with the same list.
 */
final class KeyboardChordTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function chords(): iterable
    {
        yield 'a letter is upper case' => ['ctrl+a', 'Ctrl+A'];
        yield 'modifiers take one order' => ['Shift+Alt+Ctrl+K', 'Ctrl+Alt+Shift+K'];
        yield 'Cmd and Meta read as Ctrl' => ['Cmd+C', 'Ctrl+C'];
        yield 'Control reads as Ctrl' => ['Control+V', 'Ctrl+V'];
        yield 'a named key keeps its name' => ['alt+arrowleft', 'Alt+ArrowLeft'];
        yield 'a function key' => ['f2', 'F2'];
        yield 'the last function key' => ['F24', 'F24'];
        yield 'the space bar' => ['ctrl+space', 'Ctrl+Space'];
        yield 'a punctuation key drops Shift' => ['Shift+?', '?'];
        yield 'a bare slash' => ['/', '/'];
        yield 'the plus key' => ['Ctrl++', 'Ctrl++'];
        yield 'the plus key alone' => ['Shift++', '+'];
        yield 'a digit' => ['Ctrl+1', 'Ctrl+1'];
        yield 'surrounding space' => ['  Delete ', 'Delete'];
    }

    #[DataProvider('chords')]
    public function testNormalizesToTheOneSpelling(string $text, string $chord): void
    {
        self::assertSame($chord, KeyboardChord::normalize($text));
    }

    /** @return iterable<string, array{string}> */
    public static function notChords(): iterable
    {
        yield 'empty' => [''];
        yield 'a modifier alone' => ['Ctrl+'];
        yield 'a repeated modifier' => ['Ctrl+Ctrl+A'];
        yield 'an unknown modifier' => ['Hyper+A'];
        yield 'an unknown key' => ['Ctrl+Banana'];
        yield 'Escape, which app/escape-layers owns' => ['Escape'];
        yield 'Tab, which moves focus' => ['Tab'];
        yield 'past the last function key' => ['F25'];
        yield 'a letter outside ASCII' => ['Ctrl+é'];
    }

    public function testKeysAreTheCapsAPersonReads(): void
    {
        self::assertSame(['Ctrl', 'Shift', 'Page Down'], KeyboardChord::keys('Ctrl+Shift+PageDown'));
        self::assertSame(['Alt', 'Left'], KeyboardChord::keys('Alt+ArrowLeft'));
        self::assertSame(['Del'], KeyboardChord::keys('Delete'));
        self::assertSame(['Ctrl', '+'], KeyboardChord::keys('Ctrl++'));
        self::assertSame(['+'], KeyboardChord::keys('+'));
        self::assertSame('+', KeyboardChord::display('+'));
        self::assertSame(['/'], KeyboardChord::keys('/'));
        self::assertSame('Ctrl+Page Up', KeyboardChord::display('Ctrl+PageUp'));
    }

    public function testTheBrowserLabelsKeysTheSameWay(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/js/app/key-caps.js');
        self::assertSame(1, preg_match('/export const KEY_LABELS = Object\.freeze\((\{.*?\})\);/s', $source, $match));
        $browser = json_decode((string) preg_replace('/,\s*\}$/', '}', $match[1] ?? ''), true);

        // Escape is never a chord, so only the server labels it, for the fixed rows, and the
        // Escape ownership guard keeps its name out of every module but app/escape-layers.
        $server = (array) (new ReflectionClassConstant(KeyboardChord::class, 'KEY_LABELS'))->getValue();
        unset($server['Escape']);

        self::assertSame($server, $browser);
    }

    #[DataProvider('notChords')]
    public function testRefusesWhatIsNotAChord(string $text): void
    {
        self::assertNull(KeyboardChord::normalize($text));
    }
}
