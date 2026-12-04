<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Factory;
use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

final class TrackRecipeV2Test extends TestCase
{
    public function testSettingsForReturnsTheSettingsOfEachType(): void
    {
        $recipe = TrackRecipeV2Factory::empty();

        foreach (StreamKind::ordered() as $kind) {
            self::assertSame($kind, $recipe->settingsFor($kind)->kind);
        }
    }

    public function testTheStoredShapeOfABlankRecipe(): void
    {
        $leave = ['mode' => 'leave'];

        self::assertSame([
            'version' => TrackRecipeV2::VERSION,
            'audio' => ['keep' => $leave, 'order' => $leave, 'default' => $leave, 'missing_language' => $leave, 'names' => $leave],
            'text' => ['keep' => $leave, 'order' => $leave, 'default' => $leave, 'forced' => $leave, 'sdh' => $leave, 'missing_language' => $leave, 'names' => $leave],
            'video' => ['default' => $leave, 'missing_language' => $leave, 'names' => $leave],
            'custom_rules' => [],
        ], TrackRecipeV2Factory::empty()->toArray());
    }

    public function testTheLabelIsNotStored(): void
    {
        $labeled = TrackRecipeV2Factory::labeled(TrackRecipeV2Factory::empty(), 'Tagalog dub first');

        self::assertSame('Tagalog dub first', $labeled->label);
        self::assertSame(TrackRecipeV2Factory::empty()->toArray(), $labeled->toArray());
    }
}
