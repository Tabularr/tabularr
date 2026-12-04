<?php

declare(strict_types=1);

// Not flagged: a migration step describes the stored values at its version.

namespace App\Core\Database\Migration\Steps;

final class V1Fixture
{
    public function sql(): string
    {
        return "UPDATE mediaserver_titles SET library_type = 'series' WHERE library_type = 'movie'";
    }
}
