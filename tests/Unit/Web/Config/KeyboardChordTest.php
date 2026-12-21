<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Web\Config\CommandKey;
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
        self::assertSame(['Ctrl', 'Shift', 'Page Down'], KeyboardChord::keys('Ctrl+Shift+PageDown', CommandKey::Ctrl));
        self::assertSame(['Alt', 'Left'], KeyboardChord::keys('Alt+ArrowLeft', CommandKey::Ctrl));
        self::assertSame(['Del'], KeyboardChord::keys('Delete', CommandKey::Ctrl));
        self::assertSame(['Ctrl', '+'], KeyboardChord::keys('Ctrl++', CommandKey::Ctrl));
        self::assertSame(['+'], KeyboardChord::keys('+', CommandKey::Ctrl));
        self::assertSame('+', KeyboardChord::display('+', CommandKey::Ctrl));
        self::assertSame(['/'], KeyboardChord::keys('/', CommandKey::Ctrl));
        self::assertSame('Ctrl+Page Up', KeyboardChord::display('Ctrl+PageUp', CommandKey::Ctrl));
    }

    public function testAMacReadsCmdExceptWithAKeyItKeepsForItself(): void
    {
        self::assertSame(['Cmd', 'Shift', 'Z'], KeyboardChord::keys('Ctrl+Shift+Z', CommandKey::Cmd));
        self::assertSame('Cmd++', KeyboardChord::display('Ctrl++', CommandKey::Cmd));
        self::assertSame('Ctrl+Space', KeyboardChord::display('Ctrl+Space', CommandKey::Cmd));
        self::assertSame('Alt+Left', KeyboardChord::display('Alt+ArrowLeft', CommandKey::Cmd));
    }

    public function testAMacNamesItsDeleteKeysAsItsKeyboardDoes(): void
    {
        // A Mac's key above Return is Delete and sends Backspace, and the forward delete of a
        // laptop's keyboard is Fn with Delete.
        self::assertSame(['Cmd', 'Delete'], KeyboardChord::keys('Ctrl+Backspace', CommandKey::Cmd));
        self::assertSame('Fn+Delete', KeyboardChord::display('Delete', CommandKey::Cmd));
        self::assertSame('Ctrl+Backspace', KeyboardChord::display('Ctrl+Backspace', CommandKey::Ctrl));
        self::assertSame('Del', KeyboardChord::display('Delete', CommandKey::Ctrl));
    }

    public function testTheBrowserNamesAMacsKeysTheSameWay(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/js/app/key-caps.js');
        self::assertSame(1, preg_match('/export const MAC_KEY_LABELS = Object\.freeze\((\{.*?\})\);/s', $source, $match));
        $browser = json_decode((string) preg_replace('/,\s*\}$/', '}', $match[1] ?? ''), true);

        self::assertSame((new ReflectionClassConstant(KeyboardChord::class, 'MAC_KEY_LABELS'))->getValue(), $browser);
    }

    public function testTheBrowserNamesTheKeysAMacKeepsTheSameWay(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/js/app/key-caps.js');
        self::assertSame(1, preg_match('/export const KEPT_BY_A_MAC = Object\.freeze\((\[.*?\])\);/s', $source, $match));

        self::assertSame(CommandKey::KEPT_BY_A_MAC, json_decode($match[1] ?? '', true));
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
