<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * The metadata providers a movie and a series must be matched on, from the
 * `metadata.required_movie_providers` and `metadata.required_series_providers` settings.
 *
 * Each setting names a provider by the id scheme it stands on, `tmdb` or `tvdb`, or holds
 * {@see self::BOTH}. A value naming no scheme reads as the registry default, so a stale value
 * never empties Metadata Matches.
 */
final readonly class RequiredProviders
{
    /** The setting value that requires every metadata provider. */
    public const string BOTH = 'both';

    /** The setting key of each kind a provider can be required for. */
    public const array KEYS = [
        'movie'  => 'metadata.required_movie_providers',
        'series' => 'metadata.required_series_providers',
    ];

    /** @var array<string, list<ExternalIdScheme>> The required schemes, keyed by `MediaKind` value. */
    private array $schemes;

    public function __construct(string $movie, string $series)
    {
        $this->schemes = [
            MediaKind::Movie->value  => self::schemesOf($movie, self::KEYS['movie']),
            MediaKind::Series->value => self::schemesOf($series, self::KEYS['series']),
        ];
    }

    /** The requirement the settings hold now. */
    public static function fromConfig(Config $config): self
    {
        return new self($config->settingString(self::KEYS['movie']), $config->settingString(self::KEYS['series']));
    }

    /** Whether a title of the kind must be matched on the provider that stands on the scheme. */
    public function requires(MediaKind $kind, ExternalIdScheme $scheme): bool
    {
        return in_array($scheme, $this->schemes[$kind->value] ?? [], true);
    }

    /** @return list<MediaKind> The kinds that must be matched on the provider that stands on the scheme. */
    public function kindsRequiring(ExternalIdScheme $scheme): array
    {
        return array_values(array_filter([MediaKind::Movie, MediaKind::Series], fn(MediaKind $kind): bool => $this->requires($kind, $scheme)));
    }

    /**
     * The kinds each provider type must be matched for, keyed by `connections.type`, read through
     * the id scheme its title service stands on, so a type with no title service is needed for no
     * kind. Metadata Matches asks about these kinds and Explore Library's Sources section counts
     * them, so the two always agree on what a provider is needed for.
     *
     * @param list<string> $types
     * @return array<string, list<MediaKind>>
     */
    public function kindsByType(MetadataProviderTitlesRegistry $registry, array $types): array
    {
        $kinds = [];
        foreach ($types as $type) {
            $scheme = $registry->forType($type)?->idScheme();
            $kinds[$type] = $scheme === null ? [] : $this->kindsRequiring($scheme);
        }

        return $kinds;
    }

    /** @return list<ExternalIdScheme> */
    private static function schemesOf(string $value, string $key): array
    {
        $value = trim($value);
        if ($value === self::BOTH) {
            return [ExternalIdScheme::Tmdb, ExternalIdScheme::Tvdb];
        }
        $scheme = ExternalIdScheme::tryFrom($value);
        if ($scheme === ExternalIdScheme::Tmdb || $scheme === ExternalIdScheme::Tvdb) {
            return [$scheme];
        }

        return $key === '' ? [] : self::schemesOf(SettingsRegistry::defaultFor($key), '');
    }
}
