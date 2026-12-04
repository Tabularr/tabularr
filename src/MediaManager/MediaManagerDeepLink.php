<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;

/** Builds a title's path below a media manager's web URL. */
interface MediaManagerDeepLink extends ConnectionPort
{
    /** The title path, or an empty string when no link can be built. */
    public function titlePath(string $type, string $titleSlug, ?string $foreignAlbumId): string;

    /** The app's tag settings path below its web URL. */
    public function tagSettingsPath(): string;
}
