<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\TrackConditionGroup;
use App\Tasks\TrackEdit\Recipe\TrackEdits;
use App\Tasks\TrackEdit\StreamKind;

/**
 * Constructs the version 2 recipe objects that carry other objects.
 *
 * The parser calls it after validating, and a test calls it to build a recipe directly.
 */
final class TrackRecipeV2Factory
{
    /**
     * @param list<TrackCustomRule> $customRules
     */
    public static function recipe(
        TrackTypeSettings $video,
        TrackTypeSettings $audio,
        TrackTypeSettings $text,
        array $customRules = [],
    ): TrackRecipeV2 {
        return new TrackRecipeV2($video, $audio, $text, $customRules);
    }

    /** A recipe with every setting on Leave as Is and no custom rule. */
    public static function empty(): TrackRecipeV2
    {
        return self::recipe(
            self::typeSettings(StreamKind::Video),
            self::typeSettings(StreamKind::Audio),
            self::typeSettings(StreamKind::Text),
        );
    }

    /** The same recipe, tagged with the name of the preset it was loaded from. */
    public static function labeled(TrackRecipeV2 $recipe, string $label): TrackRecipeV2
    {
        return new TrackRecipeV2($recipe->video, $recipe->audio, $recipe->text, $recipe->customRules, $label);
    }

    /** The settings of one track type. A setting left out stays on Leave as Is. */
    public static function typeSettings(
        StreamKind $kind,
        KeepSetting $keep = new KeepSetting(),
        OrderSetting $order = new OrderSetting(),
        DefaultSetting $default = new DefaultSetting(),
        MissingLanguageSetting $missingLanguage = new MissingLanguageSetting(),
        NamesSetting $names = new NamesSetting(),
        FlagMode $forced = FlagMode::Leave,
        FlagMode $sdh = FlagMode::Leave,
    ): TrackTypeSettings {
        return new TrackTypeSettings($kind, $keep, $order, $default, $missingLanguage, $names, $forced, $sdh);
    }

    public static function customRule(
        string $id,
        bool $enabled,
        TrackConditionGroup $match,
        TrackEdits $edits,
        CustomRuleTiming $timing = CustomRuleTiming::Before,
    ): TrackCustomRule {
        return new TrackCustomRule($id, $enabled, $match, $edits, $timing);
    }
}
