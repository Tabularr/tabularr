<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Web\Config\CommandKey;
use App\Web\Config\KeyboardChord;
use App\Web\Config\KeyboardKeyClaims;
use App\Web\Config\KeyboardShortcutSurface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Mirrors: src/Web/Config/KeyboardKeyClaims.php
 *
 * A system key is refused everywhere, a browser's tab key is refused unless the command is
 * desktop only, and a key the browser lets a page take carries a warning.
 */
final class KeyboardKeyClaimsTest extends TestCase
{
    public function testASystemKeyIsRefusedOnEverySurface(): void
    {
        foreach (KeyboardShortcutSurface::cases() as $surface) {
            self::assertSame('The system uses Alt+F4 for Close Window, so no command can use it.', KeyboardKeyClaims::refusal('Alt+F4', $surface, CommandKey::Ctrl));
        }
    }

    public function testABrowserTabKeyIsRefusedUnlessTheCommandIsDesktopOnly(): void
    {
        self::assertSame(
            'A browser keeps Ctrl+Page Down for Next Tab and never passes it to a page. Only a desktop app command can use it.',
            KeyboardKeyClaims::refusal('Ctrl+PageDown', KeyboardShortcutSurface::Both, CommandKey::Ctrl),
        );
        self::assertNull(KeyboardKeyClaims::refusal('Ctrl+PageDown', KeyboardShortcutSurface::Desktop, CommandKey::Ctrl));
    }

    public function testAKeyTheBrowserLendsCarriesAWarningAndNoRefusal(): void
    {
        self::assertNull(KeyboardKeyClaims::refusal('Ctrl+F', KeyboardShortcutSurface::Both, CommandKey::Ctrl));
        self::assertSame('A browser uses Ctrl+F for Find. This command takes it over.', KeyboardKeyClaims::warning('Ctrl+F', CommandKey::Ctrl));
    }

    public function testAFreeKeyHasNeitherARefusalNorAWarning(): void
    {
        self::assertNull(KeyboardKeyClaims::refusal('F2', KeyboardShortcutSurface::Both, CommandKey::Ctrl));
        self::assertNull(KeyboardKeyClaims::warning('F2', CommandKey::Ctrl));
    }

    public function testAMacIsWarnedAboutTheKeysOfItsOwnBrowsers(): void
    {
        self::assertSame('A browser uses Cmd+Y for History. This command takes it over.', KeyboardKeyClaims::warning('Ctrl+Y', CommandKey::Cmd));
        self::assertNull(KeyboardKeyClaims::warning('Ctrl+Y', CommandKey::Ctrl));
        self::assertNull(KeyboardKeyClaims::warning('F5', CommandKey::Cmd));
        self::assertNull(KeyboardKeyClaims::warning('Ctrl+H', CommandKey::Cmd));
    }

    /** The saved keys are the same on every computer, so a key refused on one is refused on a Mac too. */
    public function testAMacIsToldWhoseKeyARefusedOneIs(): void
    {
        self::assertSame(
            'Windows and Linux use Alt+F4 for Close Window, so no command can use it.',
            KeyboardKeyClaims::refusal('Alt+F4', KeyboardShortcutSurface::Both, CommandKey::Cmd),
        );
        self::assertSame(
            'A browser on Windows or Linux keeps F11 for Full Screen and never passes it to a page. Only a desktop app command can use it.',
            KeyboardKeyClaims::refusal('F11', KeyboardShortcutSurface::Both, CommandKey::Cmd),
        );
        self::assertSame(
            'A browser keeps Cmd+T for New Tab and never passes it to a page. Only a desktop app command can use it.',
            KeyboardKeyClaims::refusal('Ctrl+T', KeyboardShortcutSurface::Both, CommandKey::Cmd),
        );
        self::assertSame(
            'A browser keeps Cmd+Alt+Right for Next Tab and never passes it to a page. Only a desktop app command can use it.',
            KeyboardKeyClaims::refusal('Ctrl+Alt+ArrowRight', KeyboardShortcutSurface::Both, CommandKey::Cmd),
        );
        self::assertNull(KeyboardKeyClaims::refusal('Ctrl+Alt+ArrowRight', KeyboardShortcutSurface::Both, CommandKey::Ctrl));
    }

    /** A key spelled any other way would never match the chord a key press builds. */
    public function testEveryListedKeyIsAChordInItsOneSpelling(): void
    {
        $lists = (new ReflectionClass(KeyboardKeyClaims::class))->getConstants();
        self::assertNotSame([], $lists);
        foreach ($lists as $name => $list) {
            self::assertIsArray($list);
            foreach (array_is_list($list) ? $list : array_keys($list) as $chord) {
                self::assertIsString($chord);
                self::assertSame($chord, KeyboardChord::normalize($chord), $name . ' lists ' . $chord . ' in another spelling.');
            }
        }
    }
}
