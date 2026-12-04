<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Web\Config\KeyboardShortcutScope;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Web/Config/KeyboardShortcutScope.php
 */
final class KeyboardShortcutScopeTest extends TestCase
{
    public function testGlobalOverlapsEveryScope(): void
    {
        foreach (KeyboardShortcutScope::cases() as $scope) {
            self::assertTrue(KeyboardShortcutScope::Global->overlaps($scope));
            self::assertTrue($scope->overlaps(KeyboardShortcutScope::Global));
        }
    }

    public function testAPageScopeOverlapsItself(): void
    {
        self::assertTrue(KeyboardShortcutScope::MediaTable->overlaps(KeyboardShortcutScope::MediaTable));
        self::assertTrue(KeyboardShortcutScope::Builder->overlaps(KeyboardShortcutScope::Builder));
    }

    public function testABuilderAndTheMediaTableNeverMeet(): void
    {
        self::assertFalse(KeyboardShortcutScope::Builder->overlaps(KeyboardShortcutScope::MediaTable));
        self::assertFalse(KeyboardShortcutScope::MediaTable->overlaps(KeyboardShortcutScope::Builder));
    }
}
