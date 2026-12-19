<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe;

use App\Core\Utils\NameMark;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaTable\Presets\PresetLimits;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeRefusal;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackEditConversion;

/**
 * Boundary helpers for the stored Edit Tracks preset options.
 *
 * {@see TrackRecipeV2Parser} owns recipe validation. This codec owns the common options a
 * preset carries beside its recipe, and stores the recipe in the parser's canonical shape.
 */
final class TrackRecipeCodec
{
    /** @var list<string> */
    private const array COMMON_KEYS = ['skip_processed', 'file_time_limit_seconds', TrackEditConversion::OPTION, 'track_recipe'];

    /**
     * The recipe of a new preset, with every setting on Leave as Is.
     *
     * @return array<string, mixed>
     */
    public static function emptyRecipe(): array
    {
        return ['version' => TrackRecipeV2::VERSION];
    }

    /**
     * Validate task-preset options and store the recipe in its canonical shape.
     *
     * @param array<string, mixed> $options
     * @return Result<array<string, mixed>>
     */
    public static function normalizeOptions(array $options, TrackRecipeV2Parser $parser): Result
    {
        foreach (array_keys($options) as $key) {
            if (!is_string($key) || !in_array($key, self::COMMON_KEYS, true)) {
                return Result::invalidArgumentFailure(
                    NameMark::fromStars('Unknown *Edit Tracks* option: ') . (is_string($key) ? $key : 'non-string'),
                    LogLevel::Notice,
                )->withCategory(LogCategory::forClass(self::class));
            }
        }

        $recipe = self::objectOrNull($options['track_recipe'] ?? self::emptyRecipe());
        if ($recipe === null) {
            return TrackRecipeRefusal::of('track_recipe must be an object.', '', self::class);
        }
        $parsed = $parser->parse($recipe);
        if ($parsed->isFailure()) {
            return $parsed;
        }

        $normalized = [];
        if (array_key_exists('skip_processed', $options)) {
            $normalized['skip_processed'] = Cast::toBool($options['skip_processed']);
        }
        // Only a preset that converts says so, because the option is off for every other.
        if (TrackEditConversion::isOn($options)) {
            $normalized[TrackEditConversion::OPTION] = true;
        }
        if (array_key_exists('file_time_limit_seconds', $options)) {
            $timeout = Cast::toInt($options['file_time_limit_seconds']);
            if ($timeout < 0) {
                return Result::invalidArgumentFailure(NameMark::fromStars('*Time Limit Per File* cannot be negative.'), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $normalized['file_time_limit_seconds'] = $timeout;
        }
        $normalized['track_recipe'] = $parsed->getValue()->toArray();

        /** @var Result<array<string, mixed>> $result */
        $result = Result::successWithArray($normalized, NameMark::fromStars('*Edit Tracks* options validated.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Whether a preset's name and its options, or its recipe, keep the limits every preset has.
     *
     * @param array<string, mixed> $stored
     * @return Result<null>
     */
    public static function withinLimits(string $name, array $stored): Result
    {
        $json = Json::encodeValue($stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $tooLarge = $json === null ? 'The preset could not be read.' : PresetLimits::tooLarge($name, $json);

        return $tooLarge === null
            ? Result::success('The preset keeps the limits.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::invalidArgumentFailure($tooLarge, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Copy a recipe with a fresh UUID v4 on every custom rule, for a duplicated preset.
     *
     * @param array<string, mixed> $recipe
     * @return array<string, mixed>
     */
    public static function regenerateRuleIds(array $recipe): array
    {
        $copy = $recipe;
        $rules = is_array($copy['custom_rules'] ?? null) ? $copy['custom_rules'] : [];
        foreach ($rules as $index => $rawRule) {
            $rule = self::objectOrNull($rawRule);
            if ($rule !== null) {
                $rule['id'] = self::newRuleId();
                $rules[$index] = $rule;
            }
        }
        if ($rules !== []) {
            $copy['custom_rules'] = $rules;
        }
        return $copy;
    }

    /** @return array<string, mixed>|null */
    public static function objectOrNull(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        foreach (array_keys($value) as $key) {
            if (!is_string($key)) {
                return null;
            }
        }
        /** @var array<string, mixed> $value */
        return $value;
    }

    /** A fresh UUID v4, the id of a new custom rule. */
    public static function newRuleId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
