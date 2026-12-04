<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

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
            self::assertSame('The system uses Alt+F4 for Close Window, so no command can use it.', KeyboardKeyClaims::refusal('Alt+F4', $surface));
        }
    }

    public function testABrowserTabKeyIsRefusedUnlessTheCommandIsDesktopOnly(): void
    {
        self::assertSame(
            'A browser keeps Ctrl+Page Down for Next Tab and never passes it to a page. Only a desktop app command can use it.',
            KeyboardKeyClaims::refusal('Ctrl+PageDown', KeyboardShortcutSurface::Both),
        );
        self::assertNull(KeyboardKeyClaims::refusal('Ctrl+PageDown', KeyboardShortcutSurface::Desktop));
    }

    public function testAKeyTheBrowserLendsCarriesAWarningAndNoRefusal(): void
    {
        self::assertNull(KeyboardKeyClaims::refusal('Ctrl+F', KeyboardShortcutSurface::Both));
        self::assertSame('A browser uses Ctrl+F for Find. This command takes it over.', KeyboardKeyClaims::warning('Ctrl+F'));
    }

    public function testAFreeKeyHasNeitherARefusalNorAWarning(): void
    {
        self::assertNull(KeyboardKeyClaims::refusal('F2', KeyboardShortcutSurface::Both));
        self::assertNull(KeyboardKeyClaims::warning('F2'));
    }

    /** A key spelled any other way would never match the chord a key press builds. */
    public function testEveryListedKeyIsAChordInItsOneSpelling(): void
    {
        $lists = (new ReflectionClass(KeyboardKeyClaims::class))->getConstants();
        self::assertNotSame([], $lists);
        foreach ($lists as $name => $list) {
            self::assertIsArray($list);
            foreach (array_keys($list) as $chord) {
                self::assertSame($chord, KeyboardChord::normalize((string) $chord), $name . ' lists ' . $chord . ' in another spelling.');
            }
        }
    }
}
