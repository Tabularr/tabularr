<?php

declare(strict_types=1);

namespace App\Domain;

final class NotAKind
{
    public function tokenNeedsNumber(string $key): bool
    {
        // Not flagged: the test names this method for "episode".
        // Flagged: "track" is not one of the spellings the entry lists.
        return $key === 'episode' || $key === 'track';
    }

    public function isEpisode(string $type): bool
    {
        // Flagged: the entry names another method.
        return $type === 'episode';
    }
}
