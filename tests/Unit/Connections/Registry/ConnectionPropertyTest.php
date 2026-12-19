<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\ConnectionProperty;
use PHPUnit\Framework\TestCase;

final class ConnectionPropertyTest extends TestCase
{
    public function testExactSetOfCases(): void
    {
        $cases = ConnectionProperty::cases();

        self::assertCount(10, $cases);
        self::assertSame(
            [ConnectionProperty::WatchesFolders, ConnectionProperty::WritesNfo, ConnectionProperty::PlexMachineIdentifier, ConnectionProperty::ProviderPrimaryLibraries, ConnectionProperty::ProviderAgentLibraries, ConnectionProperty::MediaServerId, ConnectionProperty::FolderReadWait, ConnectionProperty::ServerChangedFrom, ConnectionProperty::MissingFromConfig, ConnectionProperty::KeptFrom],
            $cases,
        );
    }

    public function testBackingValue(): void
    {
        // These strings are persisted in every connection's properties JSON, so renaming
        // one silently orphans the value already stored under the old key.
        self::assertSame('writes_nfo', ConnectionProperty::WritesNfo->value);
        self::assertSame('plex.machine_identifier', ConnectionProperty::PlexMachineIdentifier->value);
        self::assertSame('mediaserver.provider_primary_libraries', ConnectionProperty::ProviderPrimaryLibraries->value);
        self::assertSame('mediaserver.provider_agent_libraries', ConnectionProperty::ProviderAgentLibraries->value);
        self::assertSame('mediaserver.server_id', ConnectionProperty::MediaServerId->value);
        self::assertSame('mediaserver.folder_read_wait', ConnectionProperty::FolderReadWait->value);
        self::assertSame('mediaserver.changed_from', ConnectionProperty::ServerChangedFrom->value);
        self::assertSame('config.missing', ConnectionProperty::MissingFromConfig->value);
        self::assertSame('config.kept_from', ConnectionProperty::KeptFrom->value);
    }

    public function testFromBackingValue(): void
    {
        self::assertSame(
            ConnectionProperty::PlexMachineIdentifier,
            ConnectionProperty::from('plex.machine_identifier'),
        );
        self::assertSame(
            ConnectionProperty::MediaServerId,
            ConnectionProperty::from('mediaserver.server_id'),
        );
    }
}
