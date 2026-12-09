<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Connections\Registry\ApiKeyUse;
use App\Connections\Registry\ConnectionModule;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Tvdb\TvdbModule;

/** TheTVDB as a build that carries the project key declares it, so its connection is usable with no key. */
final class KeyedTvdbModule implements ConnectionModule
{
    public static function descriptors(): array
    {
        [$tvdb] = TvdbModule::descriptors();

        return [new ConnectionTypeDescriptor(
            $tvdb->type,
            $tvdb->role,
            $tvdb->label,
            $tvdb->defaultPort,
            $tvdb->logo,
            null,
            scanWeights: $tvdb->scanWeights,
            apiKeyUse: ApiKeyUse::Optional,
            metadataDescription: $tvdb->metadataDescription,
            updateDescription: $tvdb->updateDescription,
            updateTaskKey: $tvdb->updateTaskKey,
            updateTaskIcon: $tvdb->updateTaskIcon,
            fixedBaseUrl: $tvdb->fixedBaseUrl,
            apiKeyLocation: $tvdb->apiKeyLocation,
            textNeedsOwnKey: $tvdb->textNeedsOwnKey,
        )];
    }

    public static function services(): array
    {
        return TvdbModule::services();
    }
}
