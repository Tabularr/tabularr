<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Tasks\Execution\Models\TaskPreset;
use App\Web\Config\Icon;
use App\Web\Presenters\TaskPresetMenuOption;
use PHPUnit\Framework\TestCase;

/** Pins the option every preset menu draws for a saved and a built-in preset. */
final class TaskPresetMenuOptionTest extends TestCase
{
    public function testASavedPresetIsItsNameWithItsDescriptionWhenItHasOne(): void
    {
        self::assertSame(['value' => '7', 'label' => 'Nightly'], TaskPresetMenuOption::of(self::preset(' ', null)));
        self::assertSame(
            ['value' => '7', 'label' => 'Nightly (Scan)', 'description' => 'Runs at night.', 'presetDescription' => 'menu'],
            TaskPresetMenuOption::of(self::preset(' Runs at night. ', null), 'Nightly (Scan)'),
        );
    }

    public function testABuiltInPresetCarriesTheLockAndTheBuiltInGroup(): void
    {
        self::assertSame([
            'value'       => '7',
            'label'       => 'Nightly',
            'description' => 'Runs at night.',
            'presetDescription' => 'menu',
            'group'       => 'Built-in',
            'icon'        => Icon::Locked->classes(),
            'iconTitle'   => 'Built-in preset',
        ], TaskPresetMenuOption::of(self::preset('Runs at night.', 'a1b2c3d4:nightly')));
    }

    public function testATaskGroupHeadsAPresetAndABuiltInKeepsItsLockThere(): void
    {
        self::assertSame(['value' => '7', 'label' => 'Nightly', 'group' => 'Library Scan'], TaskPresetMenuOption::of(self::preset(null, null), group: 'Library Scan'));
        self::assertSame([
            'value'     => '7',
            'label'     => 'Nightly',
            'group'     => 'Library Scan',
            'icon'      => Icon::Locked->classes(),
            'iconTitle' => 'Built-in preset',
        ], TaskPresetMenuOption::of(self::preset(null, 'a1b2c3d4:nightly'), group: 'Library Scan'));
    }

    public function testATrackPresetThatRemovesTracksCarriesTheBadge(): void
    {
        $preset = static fn(array $recipe): TaskPreset => new TaskPreset(7, 'Nightly', 'c89a360c', null, ['track_recipe' => $recipe], '', '', null, null);

        self::assertSame(
            ['value' => '7', 'label' => 'Nightly', 'badge' => 'Removes Tracks', 'badgeTone' => 'warning'],
            TaskPresetMenuOption::of($preset(['version' => 2, 'text' => ['keep' => ['mode' => 'none']]])),
        );
        self::assertSame(['value' => '7', 'label' => 'Nightly'], TaskPresetMenuOption::of($preset(['version' => 2])));
        self::assertTrue($preset(['version' => 2, 'text' => ['keep' => ['mode' => 'none']]])->jsonSerialize()['removes_tracks']);
        self::assertFalse(self::preset(null, null)->jsonSerialize()['removes_tracks']);
    }

    private static function preset(?string $description, ?string $builtinKey): TaskPreset
    {
        return new TaskPreset(7, 'Nightly', 'a1b2c3d4', $description, [], '', '', null, null, $builtinKey);
    }
}
