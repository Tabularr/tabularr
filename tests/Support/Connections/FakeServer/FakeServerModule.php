<?php

declare(strict_types=1);

namespace Tests\Support\Connections\FakeServer;

use App\Connections\Registry\ConnectionModule;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ScanRequests;

/**
 * The module of `fakeserver`, a media server no shipped module declares.
 *
 * It holds what docs/CONNECTIONS.md asks of a new type and nothing more: one descriptor with
 * no icon, scan weights or table alias, and the services of the media server ports. File
 * change updates are opt-in, as for every media server.
 * `ConnectionTypeExtensibilityTest` installs it beside `ConnectionsDefinitions::MODULES`.
 */
final class FakeServerModule implements ConnectionModule
{
    public const string TYPE = 'fakeserver';

    /** The key of the Get Latest from FakeServer task. It is a test key, absent from the lock. */
    public const string UPDATE_TASK_KEY = 'fa4e5e01';

    /** The key of the Get Latest from All FakeServer Libraries task. It is a test key, absent from the lock. */
    public const string SYNC_TASK_KEY = 'fa4e5e02';

    public static function descriptors(): array
    {
        return [
            new ConnectionTypeDescriptor(self::TYPE, ConnectionRole::MediaServer, 'FakeServer', 9100, null, ScanRequests::Off, updateTaskKey: self::UPDATE_TASK_KEY, syncTaskKey: self::SYNC_TASK_KEY),
        ];
    }

    public static function services(): array
    {
        return [
            FakeServerConnectionTester::class,
            FakeServerSyncAdapter::class,
            FakeServerNotifyClient::class,
            FakeServerIdentityRefresh::class,
        ];
    }
}
