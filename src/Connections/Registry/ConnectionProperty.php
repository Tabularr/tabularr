<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * Stable keys stored in a connection row's provider-discovered properties JSON.
 */
enum ConnectionProperty: string
{
    case WatchesFolders = 'watches_folders';

    /** Where a media manager or a media server wrote NFO files of its own when it was last asked, as a list. */
    case WritesNfo = 'writes_nfo';

    case PlexMachineIdentifier = 'plex.machine_identifier';

    /**
     * The titles of the libraries whose agent has the app's metadata provider as its primary
     * provider, as a list, from the last time the server's libraries were read.
     */
    case ProviderPrimaryLibraries = 'mediaserver.provider_primary_libraries';

    /**
     * The ids of the libraries whose agent holds the app's metadata provider, as a list, from the last
     * time the server's libraries were read. The server's text there is what the provider sent it.
     */
    case ProviderAgentLibraries = 'mediaserver.provider_agent_libraries';

    /**
     * The Jellyfin or Emby server's own id, which is `Id` from `/System/Info/Public` and
     * the `serverId` their web clients put in a detail route. One key serves both, because
     * the value is per connection and a connection is exactly one server of one type.
     */
    case MediaServerId = 'mediaserver.server_id';

    /**
     * The seconds a Jellyfin or Emby server waits after a library scan request before it reads the
     * folder, from its own setting when it was last asked, as an integer.
     */
    case FolderReadWait = 'mediaserver.folder_read_wait';

    /**
     * The id of the media server whose data the app still holds, set when the connection first
     * answered as another server and removed when the data is cleared or kept on purpose.
     */
    case ServerChangedFrom = 'mediaserver.changed_from';

    /**
     * Set by a version before the database was the one store of the connections on a connection
     * that left without anyone choosing it, with what it holds. No version sets it now, and
     * {@see ConnectionRepository::bringBackHidden()} brings each such connection back turned off.
     */
    case MissingFromConfig = 'config.missing';

    /**
     * The connection key a connection had before an import gave the key to another service, which
     * turned this one off, so an import that names the key with this connection's type again gives
     * the key back to it, with its data.
     */
    case KeptFrom = 'config.kept_from';
}
