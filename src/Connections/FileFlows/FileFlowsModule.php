<?php

declare(strict_types=1);

namespace App\Connections\FileFlows;

use App\Connections\Registry\ApiKeyLocation;
use App\Connections\Registry\ConnectionModule;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Core\Utils\SettingsPath;

/** The FileFlows adapter's connection type, an encoder that manages no library. */
final class FileFlowsModule implements ConnectionModule
{
    /**
     * The API key is FileFlows' API token, which signs each request. Port 19200 is the one
     * FileFlows' own documentation uses.
     */
    public static function descriptors(): array
    {
        return [
            new ConnectionTypeDescriptor('fileflows', ConnectionRole::Processing, 'FileFlows', 19200, 'fileflows', null, apiKeyLocation: new ApiKeyLocation(SettingsPath::of('Config', 'API'), '/config/api'), credentialName: 'API token'),
        ];
    }

    public static function services(): array
    {
        return [
            FileFlowsConnectionTester::class,
            FileFlowsQueueProbe::class,
        ];
    }
}
