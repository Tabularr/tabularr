<?php

declare(strict_types=1);

namespace App\Web\PresetPreview;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\FilterValueParser;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Presets\StyleDisplay;
use App\MediaTable\Presets\StyleShape;
use App\Web\Query\FilterValueConditions;
use App\Web\Services\AutomaticIcon;

/**
 * Draws one style on a made-up value that meets it, as a cell of the table draws it.
 *
 * It reads no database, so it draws a stranger's style before anyone chose it. Its Only When rules
 * are taken as met, and a style the database decides draws nothing.
 */
final readonly class StyleSampler
{
    /** The id of the one made-up row, above 0 because the presenter reads 0 as no row. */
    private const int ROW = 1;

    /** Where along its scale a bar, a meter, or stars stand, so the shape shows it is part full. */
    private const float ALONG_SCALE = 0.66;

    /** The value an automatic icon draws, as the mockups and the icon picker show them. */
    private const array AUTOMATIC_VALUES = ['auto:language-flag' => 'German', 'auto:country-flag' => 'CA', 'auto:file-type' => 'mkv'];

    /** A value of each field type that is not empty, for a style that marks any value. */
    private const array TYPE_VALUES = ['bytes' => '7086696038', 'bitrate' => '10616770', 'seconds' => '6120', 'minutes' => '102', 'unix_timestamp' => ''];

    /** How far past a bound a comparison's value goes, as a share of the bound. */
    private const float PAST_BOUND = 0.1;

    public function __construct(private PresetPreviewFactory $factory) {}

    /**
     * The style's cell HTML for a value of the column, or null when the style still draws nothing.
     *
     * @param array<string, mixed> $style A style as a style preset's config holds it.
     */
    public function sample(array $style, string $columnKey): ?string
    {
        $evaluator = $this->factory->evaluator(['styles' => [['when' => []] + $style]]);
        $rule = $evaluator->rulesFor($columnKey)[0]['rule'] ?? null;
        if ($rule === null) {
            return null;
        }
        // The made-up value meets the condition, so what a database decides for a date is met too.
        foreach (array_keys($evaluator->whenGroupsFor([$columnKey])) as $groupKey) {
            $evaluator->applyWhenMatches($groupKey, [self::ROW => true]);
        }
        $metadata = MediaColumnReferenceCatalog::columns();
        $value = $this->value($style, $columnKey, $rule->operator, $rule->values);
        $cell = $this->factory->presenter($evaluator)->renderCellFromMetadata(
            $columnKey,
            ['id' => self::ROW, Cast::toString($metadata[$columnKey]['row_key'] ?? '') => $value],
            $metadata,
            [$columnKey => ['key' => $columnKey]],
        );

        return PresetPreview::isStyled($cell) ? $cell : null;
    }

    /**
     * A value of the column that meets the rule, in the units the column stores.
     *
     * @param array<string, mixed> $style
     * @param list<string> $values The rule's values, as the evaluator reads them.
     */
    private function value(array $style, string $columnKey, string $operator, array $values): ?string
    {
        [$source, $field] = array_pad(explode('.', $columnKey, 2), 2, '');
        $meta = FilterValueConditions::resolveFilterFieldMeta($source, $field);
        $type = Cast::toString($meta['type'] ?? '');
        $first = FilterValueParser::normalizeValuesForField([$values[0] ?? ''], $meta, false)[0] ?? ($values[0] ?? '');
        $decoration = Cast::toStringKeyedArray($style['decoration'] ?? null);

        return match ($operator) {
            'is_null'                => null,
            'is_not_null'            => self::anyValue($decoration, $meta, $type),
            'gte', 'lte'             => $first,
            'gt'                     => self::past($first, $type, 1),
            'lt'                     => self::past($first, $type, -1),
            'has_any', 'has_all'     => implode(', ', $values),
            default                  => $first,
        };
    }

    /**
     * A value for a style that marks any value: the one its icon picks, one along its scale, or one
     * of the field's type.
     *
     * @param array<string, mixed> $decoration
     * @param array<string, mixed>|null $meta
     */
    private static function anyValue(array $decoration, ?array $meta, string $type): string
    {
        $icon = Cast::toString($decoration['icon'] ?? '');
        if (AutomaticIcon::tryFrom($icon) !== null) {
            return self::AUTOMATIC_VALUES[$icon];
        }
        $display = StyleDisplay::fromDecoration($decoration);
        if ($display->shape !== StyleShape::Value || $display->scaleColors !== []) {
            $ends = FilterValueParser::normalizeValuesForField([$display->from === '' ? '0' : $display->from, $display->to], $meta, false);
            if (count($ends) === 2 && is_numeric($ends[0]) && is_numeric($ends[1])) {
                $along = (float) $ends[0] + ((float) $ends[1] - (float) $ends[0]) * self::ALONG_SCALE;

                return self::number($along, $type);
            }
        }
        if ($type === 'unix_timestamp') {
            return FilterValueParser::normalizeValuesForField(['1 day ago'], $meta, false)[0] ?? '';
        }

        return self::TYPE_VALUES[$type] ?? (($meta['type'] ?? '') === 'boolean' ? '1' : 'Value');
    }

    /** A value just past a bound, above it for a direction of 1 and below it for -1. */
    private static function past(string $bound, string $type, int $direction): string
    {
        if (!is_numeric($bound)) {
            return $bound;
        }
        $value = (float) $bound;
        $step = $type === 'unix_timestamp' ? 3_600.0 : max(1.0, abs($value) * self::PAST_BOUND);
        if (!in_array($type, ['unix_timestamp', 'bytes', 'bitrate', 'seconds', 'minutes'], true) && abs($value) < 10) {
            $step = abs($value) < 1 ? 0.1 : 0.5;
        }

        return self::number($value + $direction * $step, $type);
    }

    /** A number as the column stores it: whole for a count of units, with its fraction otherwise. */
    private static function number(float $value, string $type): string
    {
        if (in_array($type, ['unix_timestamp', 'bytes', 'bitrate', 'seconds', 'minutes'], true)) {
            return (string) (int) round($value);
        }

        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
