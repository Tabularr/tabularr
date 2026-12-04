<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\TrackConditionGroup;
use App\Tasks\TrackEdit\Recipe\TrackEdits;
use App\Tasks\TrackEdit\Recipe\V2\DefaultMode;
use App\Tasks\TrackEdit\Recipe\V2\DefaultSetting;
use App\Tasks\TrackEdit\Recipe\V2\FlagMode;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Factory;
use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

final class TrackRecipeV2FactoryTest extends TestCase
{
    public function testEmptyLeavesEverySettingAndHasNoRule(): void
    {
        $recipe = TrackRecipeV2Factory::empty();

        self::assertSame(StreamKind::Video, $recipe->video->kind);
        self::assertSame(StreamKind::Audio, $recipe->audio->kind);
        self::assertSame(StreamKind::Text, $recipe->text->kind);
        self::assertSame(FlagMode::Leave, $recipe->text->forced);
        self::assertSame([], $recipe->customRules);
        self::assertSame('', $recipe->label);
    }

    public function testRecipeKeepsEachTypeInItsPlace(): void
    {
        $audio = TrackRecipeV2Factory::typeSettings(StreamKind::Audio, default: new DefaultSetting(DefaultMode::Position, position: 1));
        $rule = TrackRecipeV2Factory::customRule('0b9a8c7d-6e5f-4a3b-9c2d-1e0f9a8b7c6d', false, new TrackConditionGroup('all', false, []), new TrackEdits());
        $recipe = TrackRecipeV2Factory::recipe(
            TrackRecipeV2Factory::typeSettings(StreamKind::Video),
            $audio,
            TrackRecipeV2Factory::typeSettings(StreamKind::Text),
            [$rule],
        );

        self::assertSame($audio, $recipe->audio);
        self::assertSame([$rule], $recipe->customRules);
        self::assertFalse($rule->enabled);
    }

    public function testLabeledKeepsEverythingButTheLabel(): void
    {
        $recipe = TrackRecipeV2Factory::recipe(
            TrackRecipeV2Factory::typeSettings(StreamKind::Video),
            TrackRecipeV2Factory::typeSettings(StreamKind::Audio, default: new DefaultSetting(DefaultMode::None)),
            TrackRecipeV2Factory::typeSettings(StreamKind::Text),
        );
        $labeled = TrackRecipeV2Factory::labeled($recipe, 'English audio first');

        self::assertSame('English audio first', $labeled->label);
        self::assertSame($recipe->audio, $labeled->audio);
        self::assertSame($recipe->customRules, $labeled->customRules);
    }
}
