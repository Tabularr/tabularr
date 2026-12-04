<?php

declare(strict_types=1);

// Not flagged: a migration step describes the schema at its own version.

namespace App\Core\Database\Migration\Steps;

final class V1Fixture
{
    public const string CHECK = "service IN ('plex', 'jellyfin')";

    /** @var list<string> */
    public const array SERVICES = ['plex', 'jellyfin'];
}
