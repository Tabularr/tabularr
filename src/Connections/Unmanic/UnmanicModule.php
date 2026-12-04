<?php

declare(strict_types=1);

namespace App\Connections\Unmanic;

use App\Connections\Registry\ApiKeyUse;
use App\Connections\Registry\ConnectionModule;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;

/** The Unmanic adapter's connection type, an encoder that manages no library. */
final class UnmanicModule implements ConnectionModule
{
    /**
     * Unmanic has no API key. Its API answers without authentication, and a reverse proxy in
     * front of it with basic authentication is not supported.
     */
    public static function descriptors(): array
    {
        return [
            new ConnectionTypeDescriptor('unmanic', ConnectionRole::Processing, 'Unmanic', 8888, 'unmanic', null, apiKeyUse: ApiKeyUse::None),
        ];
    }

    public static function services(): array
    {
        return [
            UnmanicConnectionTester::class,
            UnmanicQueueProbe::class,
        ];
    }
}
