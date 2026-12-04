<?php

declare(strict_types=1);

namespace App\Connections\Tdarr;

use App\Connections\Registry\ApiKeyUse;
use App\Connections\Registry\ConnectionModule;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;

/** The Tdarr adapter's connection type, a transcoder that manages no library. */
final class TdarrModule implements ConnectionModule
{
    /**
     * Tdarr's API key is optional. Its API is unauthenticated by default, and its tester treats
     * a keyless connection as fine unless the server answers 401 or 403.
     */
    public static function descriptors(): array
    {
        return [
            new ConnectionTypeDescriptor('tdarr', ConnectionRole::Processing, 'Tdarr', 8265, 'tdarr', null, apiKeyUse: ApiKeyUse::Optional),
        ];
    }

    public static function services(): array
    {
        return [
            TdarrConnectionTester::class,
            TdarrQueueProbe::class,
        ];
    }
}
