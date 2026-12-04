<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

/**
 * How a library of TV shows or of movies stands toward the app's provider, by the agent the server gives it.
 *
 * Only a library on the server's own source, or on the app's agent already, can take the agent,
 * because every other agent decides itself which show and episode each file is, and moving a
 * library off it makes the server match every item again.
 */
enum ProviderLibraryStand: string
{
    /** On the server's own source alone, such as Plex Series or Plex Movie. */
    case ServerSource = 'server';

    /** On the app's agent, with the server's own source as its primary provider. */
    case Added = 'added';

    /**
     * On an agent whose primary provider is the app's, which makes the server match every item
     * again under the app's ids.
     */
    case ProviderPrimary = 'provider_primary';

    /** On another agent of the server's new kind, such as Plex NFO Series or one a person made. */
    case OtherAgent = 'other';

    /** On one of the server's old agents, such as Plex's old TheTVDB agent. */
    case OldAgent = 'old';

    /** Whether Add to Plex may give the library the app's agent. */
    public function canTakeTheAgent(): bool
    {
        return $this === self::ServerSource || $this === self::Added;
    }
}
