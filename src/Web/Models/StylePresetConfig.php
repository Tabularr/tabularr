<?php

declare(strict_types=1);

namespace App\Web\Models;

use App\Core\Utils\Cast;
use App\MediaTable\Presets\UiPreset;

/**
 * Immutable value object for the top-level style-preset config_json shape.
 *
 * Constructed via {@see fromArray()} from a decoded ui_presets.config_json row.
 */
final readonly class StylePresetConfig
{
    /** @param StyleRule[] $styles */
    public function __construct(
        public int   $version,
        public array $styles,
    ) {}

    /**
     * @param array<string, mixed> $data Decoded config_json array.
     */
    public static function fromArray(array $data): self
    {
        $styles = [];
        foreach ((array) ($data['styles'] ?? []) as $styleData) {
            if (!is_array($styleData)) {
                continue;
            }
            /** @var array<string, mixed> $styleData */
            $styles[] = StyleRule::fromArray($styleData);
        }

        return new self(
            version: Cast::toInt($data['version'] ?? UiPreset::STYLE_VERSION),
            styles : $styles,
        );
    }

    /**
     * @return array{version: int, styles: array<int, array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'version' => $this->version,
            'styles'  => array_values(array_map(static fn(StyleRule $r): array => $r->toArray(), $this->styles)),
        ];
    }
}
