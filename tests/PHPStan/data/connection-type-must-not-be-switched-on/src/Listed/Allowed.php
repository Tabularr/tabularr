<?php

declare(strict_types=1);

// Not flagged: the test allowlists this file.

namespace App\Listed;

final class Allowed
{
    public function isPlex(string $type): bool
    {
        return $type === 'plex';
    }
}
