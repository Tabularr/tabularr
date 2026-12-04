<?php

declare(strict_types=1);

namespace Tests\Unit\Backup\SettingsBundle;

use App\Backup\SettingsBundle\TaskPresetReferences;
use App\Tasks\Execution\Models\TaskPreset;
use PHPUnit\Framework\TestCase;

/** How a settings bundle's reference to a task preset finds the preset on this installation. */
final class TaskPresetReferencesTest extends TestCase
{
    /** A bundle written before a built-in left the code names the built-in that took its place. */
    public function testAReplacedBuiltInKeyFindsItsSuccessor(): void
    {
        $references = TaskPresetReferences::of(
            [self::preset(7, 'Safe Text Normalization', 'abcd1234:safe-text')],
            ['abcd1234:repairs-only' => 'abcd1234:safe-text'],
        );

        $found = $references->find(['builtin_key' => 'abcd1234:repairs-only', 'uid' => '', 'name' => 'Repairs Only'], 'abcd1234');

        self::assertSame(7, $found?->id);
    }

    public function testAnUnknownBuiltInKeyFallsBackToTheName(): void
    {
        $references = TaskPresetReferences::of([self::preset(8, 'Mine', null)]);

        self::assertSame(8, $references->find(['builtin_key' => 'abcd1234:gone', 'uid' => '', 'name' => 'mine'], 'abcd1234')?->id);
        self::assertNull($references->find(['builtin_key' => 'abcd1234:gone', 'uid' => '', 'name' => 'Other'], 'abcd1234'));
    }

    private static function preset(int $id, string $name, ?string $builtinKey): TaskPreset
    {
        return new TaskPreset($id, $name, 'abcd1234', null, [], '', '', null, null, $builtinKey);
    }
}
