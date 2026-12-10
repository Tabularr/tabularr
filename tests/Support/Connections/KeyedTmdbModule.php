<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Connections\Registry\ApiKeyUse;
use App\Connections\Registry\ConnectionModule;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Tmdb\TmdbModule;

/** TMDB as a build that carries its key declares it, for a step that adds it with no key typed. */
final class KeyedTmdbModule implements ConnectionModule
{
    public static function descriptors(): array
    {
        [$tmdb] = TmdbModule::descriptors();

        return [new ConnectionTypeDescriptor(
            $tmdb->type,
            $tmdb->role,
            $tmdb->label,
            $tmdb->defaultPort,
            $tmdb->logo,
            null,
            scanWeights: $tmdb->scanWeights,
            apiKeyUse: ApiKeyUse::Optional,
            metadataDescription: $tmdb->metadataDescription,
            updateDescription: $tmdb->updateDescription,
            updateTaskKey: $tmdb->updateTaskKey,
            updateTaskIcon: $tmdb->updateTaskIcon,
            fixedBaseUrl: $tmdb->fixedBaseUrl,
            attributionLogo: $tmdb->attributionLogo,
            apiKeyLocation: $tmdb->apiKeyLocation,
        )];
    }

    public static function services(): array
    {
        return TmdbModule::services();
    }
}
