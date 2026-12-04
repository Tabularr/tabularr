<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * What a company did for a title, as `metadataprovider_title_companies.role` stores it. TMDB names
 * a series' networks and every title's production companies, and TheTVDB names all five.
 */
enum MetadataProviderCompanyRole: string
{
    case Production = 'production';
    case Network = 'network';
    case Studio = 'studio';
    case Distributor = 'distributor';
    case SpecialEffects = 'special_effects';

    /** The role of a TheTVDB `companyType.companyTypeName`, such as Production Company, or null for one it does not know. */
    public static function fromTvdbTypeName(string $name): ?self
    {
        return match (strtolower(trim($name))) {
            'production company', 'production' => self::Production,
            'network'                          => self::Network,
            'studio'                           => self::Studio,
            'distributor'                      => self::Distributor,
            'special effects'                  => self::SpecialEffects,
            default                            => null,
        };
    }
}
