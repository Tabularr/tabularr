<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe;

use App\Core\Utils\Cast;
use App\Tasks\TrackEdit\Recipe\V2\CustomRuleTiming;
use App\Tasks\TrackEdit\Recipe\V2\KeepMode;

/**
 * Whether a track recipe can remove a track, read from its stored shape.
 *
 * Tracks to Keep and an enabled custom rule are the only ways. A list that keeps every track, an
 * All Except These with nothing to remove, a disabled rule, and a rule that runs after the
 * standard rules remove none. The answer is about the recipe, so a file can still lose nothing.
 */
final class TrackRecipeRemoval
{
    /** @var list<string> The options that remove tracks a list keeps. */
    private const array OPTIONS = ['remove_commentary', 'remove_sdh', 'remove_no_language', 'one_per_language'];

    /** Reads the recipe of a preset's options, which a broken preset may lack. */
    public static function removesTracks(mixed $recipe): bool
    {
        $recipe = Cast::toStringKeyedArray($recipe);
        foreach (['audio', 'text'] as $kind) {
            if (self::keepRemoves(Cast::toStringKeyedArray(Cast::toStringKeyedArray($recipe[$kind] ?? null)['keep'] ?? null))) {
                return true;
            }
        }

        return array_any(
            Cast::toList($recipe['custom_rules'] ?? null),
            static fn(mixed $rule): bool => self::ruleRemoves(Cast::toStringKeyedArray($rule)),
        );
    }

    /** @param array<string, mixed> $keep */
    private static function keepRemoves(array $keep): bool
    {
        $lists = Cast::toList($keep['languages'] ?? null) !== [];

        return match (KeepMode::tryFrom(Cast::toString($keep['mode'] ?? ''))) {
            KeepMode::None => true,
            KeepMode::Only => $lists || Cast::toBool($keep['keep_forced'] ?? false),
            KeepMode::Except => $lists || array_any(self::OPTIONS, static fn(string $option): bool => Cast::toBool($keep[$option] ?? false)),
            KeepMode::Leave, null => false,
        };
    }

    /** @param array<string, mixed> $rule */
    private static function ruleRemoves(array $rule): bool
    {
        return Cast::toBool($rule['enabled'] ?? true)
            && ($rule['timing'] ?? CustomRuleTiming::Before->value) === CustomRuleTiming::Before->value
            && (Cast::toStringKeyedArray($rule['edits'] ?? null)['disposition'] ?? 'leave') === 'remove';
    }
}
