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
     * The id of the media server whose data the app still holds, set when the connection first
     * answered as another server and removed when the data is cleared or kept on purpose.
     */
    case ServerChangedFrom = 'mediaserver.changed_from';

    /**
     * Set on a connection that left without anyone choosing it, with what it holds: one that an
     * earlier version found missing from config.json, or one whose key a two-store import gave
     * another type. It goes when the connection is added again or its data is cleared.
     */
    case MissingFromConfig = 'config.missing';
}
