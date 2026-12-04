<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Core\Utils\Cast;
use App\Library\Release\ReleaseQualityKey;
use App\MediaManager\Models\MediaManagerQualityChoice;

/** A connection's quality definition and its equivalent release facts. */
final readonly class ServarrQualityChoice
{
    /** @param array<string, mixed> $quality */
    public function __construct(public string $label, public array $quality) {}

    public function key(): string
    {
        return self::keyForName(Cast::toString($this->quality['name'] ?? ''));
    }

    public static function keyForName(string $name): string
    {
        return ReleaseQualityKey::forName($name);
    }

    /** @return array{source: ?string, resolution: ?int, quality_name: ?string} */
    public function releasePatch(): array
    {
        $resolution = Cast::toInt($this->quality['resolution'] ?? 0);
        $source = strtolower(Cast::toString($this->quality['source'] ?? ''));
        $source = match ($source) {
            'web', 'webdl' => 'webdl', 'webrip' => 'webrip',
            'television', 'tv' => $resolution <= 480 ? 'sdtv' : 'hdtv',
            'televisionraw' => 'rawhd', 'blurayraw' => 'remux',
            'unknown' => null, default => $source,
        };
        if (($this->quality['modifier'] ?? '') === 'remux' && $source === 'bluray') {
            $source = 'remux';
        }
        if (($this->quality['modifier'] ?? '') === 'rawhd') {
            $source = 'rawhd';
        }
        return ['source' => $source, 'resolution' => $resolution > 0 ? $resolution : null,
            'quality_name' => Cast::toString($this->quality['name'] ?? '')];
    }

    /** The choice as Release Info reads it, with its key and release facts worked out. */
    public function toChoice(): MediaManagerQualityChoice
    {
        $patch = $this->releasePatch();

        return new MediaManagerQualityChoice($this->key(), $this->label, $patch['source'], $patch['resolution'], $patch['quality_name'] ?? '');
    }
}
