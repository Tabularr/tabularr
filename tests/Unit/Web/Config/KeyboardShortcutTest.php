<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Utils\TitleCase;
use App\Web\Config\KeyboardChord;
use App\Web\Config\KeyboardShortcut;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Web/Config/KeyboardShortcut.php
 *
 * Every command's default keys are chords in their one spelling, no two commands share a
 * key, every name is title case, and every command and group says what it is for.
 */
final class KeyboardShortcutTest extends TestCase
{
    /** The commands that ship with no key, which a person binds on Settings → Keyboard. */
    private const array UNBOUND = [KeyboardShortcut::CopyRows];

    public function testEveryDefaultIsAChordInItsOneSpelling(): void
    {
        foreach (KeyboardShortcut::cases() as $shortcut) {
            $unbound = in_array($shortcut, self::UNBOUND, true);
            self::assertSame($unbound, $shortcut->defaultChords() === [], $shortcut->value . ($unbound ? ' ships with a key.' : ' ships with no key.'));
            foreach ($shortcut->defaultChords() as $chord) {
                self::assertSame($chord, KeyboardChord::normalize($chord), $shortcut->value . ' ships an unnormalized chord.');
            }
        }
    }

    public function testNoTwoCommandsShipWithTheSameKey(): void
    {
        $owners = [];
        foreach (KeyboardShortcut::cases() as $shortcut) {
            foreach ($shortcut->defaultChords() as $chord) {
                self::assertArrayNotHasKey($chord, $owners, $chord . ' is the default of ' . ($owners[$chord] ?? '') . ' and ' . $shortcut->value . '.');
                $owners[$chord] = $shortcut->value;
            }
        }
    }

    public function testAMacMovesToTheTrashWithCmdAndDelete(): void
    {
        // Del is Fn with Delete on a Mac laptop, and Cmd with Delete is what the Finder uses.
        self::assertContains('Ctrl+Backspace', KeyboardShortcut::MoveToTrash->defaultChords());
        self::assertContains('Delete', KeyboardShortcut::MoveToTrash->defaultChords());
    }

    public function testEveryNameIsTitleCase(): void
    {
        foreach (KeyboardShortcut::cases() as $shortcut) {
            self::assertSame(TitleCase::apply($shortcut->label()), $shortcut->label());
            self::assertSame(TitleCase::apply($shortcut->group()->label()), $shortcut->group()->label());
        }
    }

    public function testEveryCommandSaysWhatItDoes(): void
    {
        foreach (KeyboardShortcut::cases() as $shortcut) {
            self::assertStringEndsWith('.', $shortcut->description(), $shortcut->value);
            self::assertStringEndsWith('.', $shortcut->group()->description(), $shortcut->group()->value);
        }
    }

    public function testEveryIdIsNamespaced(): void
    {
        foreach (KeyboardShortcut::cases() as $shortcut) {
            self::assertMatchesRegularExpression('/^[a-z]+\.[a-z-]+$/', $shortcut->value);
        }
    }
}
