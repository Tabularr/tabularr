<?php

declare(strict_types=1);

namespace App\Domain;

final class NewSpelling
{
    public function isChapter(string $unit): bool
    {
        // Flagged only for an enum whose method returns "chapter" or whose case is "audiobook".
        return $unit === 'chapter' || $unit === 'audiobook' || $unit === 'books';
    }
}
