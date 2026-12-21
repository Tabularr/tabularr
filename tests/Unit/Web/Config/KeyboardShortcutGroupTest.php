<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Utils\TitleCase;
use App\Web\Config\CommandKey;
use App\Web\Config\KeyboardChord;
use App\Web\Config\KeyboardShortcut;
use App\Web\Config\KeyboardShortcutGroup;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Web/Config/KeyboardShortcutGroup.php
 *
 * A fixed key is listed beside the commands but no command can take it, so none ships bound
 * to one, and it reads like a command: a title case name and a description that is a sentence.
 */
final class KeyboardShortcutGroupTest extends TestCase
{
    public function testEscapeIsTheFixedKeyOfNavigationAndSelection(): void
    {
        self::assertSame(['Close'], array_column(KeyboardShortcutGroup::Navigation->fixedKeys(), 'label'));
        self::assertSame(['Clear Selection'], array_column(KeyboardShortcutGroup::Selection->fixedKeys(), 'label'));
        self::assertSame([], KeyboardShortcutGroup::Files->fixedKeys());
    }

    public function testAFixedKeyReadsLikeACommand(): void
    {
        foreach (KeyboardShortcutGroup::cases() as $group) {
            foreach ($group->fixedKeys() as $fixed) {
                self::assertSame(TitleCase::apply($fixed['label']), $fixed['label']);
                self::assertStringEndsWith('This key cannot be changed.', $fixed['description']);
                self::assertSame(['Esc'], KeyboardChord::keys($fixed['chords'][0] ?? '', CommandKey::Ctrl));
            }
        }
    }

    public function testNoCommandShipsBoundToAFixedKey(): void
    {
        $fixed = [];
        foreach (KeyboardShortcutGroup::cases() as $group) {
            foreach ($group->fixedKeys() as $key) {
                $fixed = [...$fixed, ...$key['chords']];
            }
        }
        foreach (KeyboardShortcut::cases() as $command) {
            self::assertSame([], array_intersect($fixed, $command->defaultChords()), $command->value);
        }
    }
}
