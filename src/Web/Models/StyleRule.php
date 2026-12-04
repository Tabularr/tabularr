<?php

declare(strict_types=1);

namespace App\Web\Models;

use App\Core\Utils\Cast;
use App\Core\Utils\StoredColor;
use App\MediaTable\Fields\TrackPosition;
use App\MediaTable\Presets\StyleDisplay;
use App\MediaTable\Presets\StyleIcon;

/**
 * Immutable value object for one style of a style preset: the columns it decorates, the
 * condition a cell meets, the Only When rules its file meets, and the decoration.
 *
 * Constructed via {@see fromArray()} from the decoded config_json styles list.
 */
final readonly class StyleRule
{
    public function __construct(
        public string $id,
        public bool   $enabled,
        /** @var list<array{source: string, field: string}> */
        public array  $columns,
        public string $operator,
        /** @var list<string> */
        public array  $values,
        public string $decorationIcon,
        public string $decorationIconColor,
        public string $decorationBorderColor,
        public string $decorationTextColor,
        public bool   $decorationIconOnly = false,
        public string $decorationFillColor = '',
        public bool $decorationFillSoft = false,
        /** The track position the style decorates, or null for every track. */
        public int|string|null $track = null,
        /** @var list<array<string, mixed>> The Only When filter rules. An empty list is always. */
        public array $when = [],
        /** How the style shows a number, or null for the plain value. */
        public ?StyleDisplay $display = null,
    ) {}

    /**
     * Reads a stored style. A color or an icon the app does not know is none, so a preset saved
     * before the save checked them draws without it.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $decoration = is_array($data['decoration'] ?? null) ? $data['decoration'] : [];
        $icon = StyleIcon::usable(Cast::toString($decoration['icon'] ?? ''));
        $fillColor = StoredColor::usable(Cast::toString($decoration['fillColor'] ?? ''));

        return new self(
            id                   : Cast::toString($data['id'] ?? ''),
            enabled              : (bool) ($data['enabled'] ?? true),
            columns              : self::columnList($data['columns'] ?? null),
            operator             : Cast::toString($data['operator'] ?? ''),
            values               : array_values(array_map(
                static fn(mixed $v): string => Cast::toString($v),
                (array) ($data['values'] ?? []),
            )),
            decorationIcon       : $icon,
            decorationIconColor  : StoredColor::usable(Cast::toString($decoration['iconColor'] ?? '')),
            decorationBorderColor: StoredColor::usable(Cast::toString($decoration['borderColor'] ?? '')),
            decorationTextColor  : StoredColor::usable(Cast::toString($decoration['textColor'] ?? '')),
            decorationIconOnly   : $icon !== '' && ($decoration['iconOnly'] ?? false) === true,
            decorationFillColor  : $fillColor,
            decorationFillSoft   : $fillColor !== '' && ($decoration['fillSoft'] ?? false) === true,
            track                : TrackPosition::ofStyle($data),
            when                 : self::ruleList($data['when'] ?? null),
            display              : StyleDisplay::fromDecoration($decoration),
        );
    }

    /** @return list<array{source: string, field: string}> */
    private static function columnList(mixed $columns): array
    {
        $out = [];
        foreach (is_array($columns) ? $columns : [] as $column) {
            $source = is_array($column) ? Cast::toString($column['source'] ?? '') : '';
            $field = is_array($column) ? Cast::toString($column['field'] ?? '') : '';
            if ($source !== '' && $field !== '') {
                $out[] = ['source' => $source, 'field' => $field];
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function ruleList(mixed $rules): array
    {
        $out = [];
        foreach (is_array($rules) ? $rules : [] as $rule) {
            if (is_array($rule)) {
                $out[] = Cast::toStringKeyedArray($rule);
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return TrackPosition::carryStyle([
            'id'         => $this->id,
            'enabled'    => $this->enabled,
            'columns'    => $this->columns,
            'operator'   => $this->operator,
            'values'     => $this->values,
            'when'       => $this->when,
            'decoration' => [
                'icon'        => $this->decorationIcon,
                'iconColor'   => $this->decorationIconColor,
                'borderColor' => $this->decorationBorderColor,
                'fillColor'   => $this->decorationFillColor,
                'fillSoft'    => $this->decorationFillSoft,
                'textColor'   => $this->decorationTextColor,
                'iconOnly'    => $this->decorationIconOnly,
            ] + ($this->display?->decorationEntry() ?? []),
        ], $this->track);
    }
}
