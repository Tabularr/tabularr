<?php

declare(strict_types=1);

// Not flagged: the test names this class as the authority over the spellings.

namespace App\Domain;

final class KindCatalog
{
    public static function isMusic(string $titleKind): bool
    {
        return $titleKind === 'album';
    }
}
