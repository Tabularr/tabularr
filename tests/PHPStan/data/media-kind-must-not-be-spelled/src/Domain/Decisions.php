<?php

declare(strict_types=1);

namespace App\Domain;

final class Decisions
{
    /** @param list<string> $kinds */
    public function decide(string $kind, string $entityType, array $kinds): string
    {
        // Flagged: the four comparison operators, on either side.
        if ($kind === 'movie' || 'series' !== $kind || $kind == 'album' || $kind != 'music') {
            return '';
        }

        // Flagged: an entry search type and a word a MediaKind method returns.
        $isEntry = $entityType === 'episode' || $entityType === 'Season';

        // Flagged: one match arm condition, and none for the default.
        $label = match ($kind) {
            'track', 'title' => 'Track',
            default => 'Other',
        };

        // Flagged: two spellings in a literal haystack.
        $isMusic = in_array($kind, ['music', 'album', 'person'], true);

        // Not flagged: a value that is not a spelling, a haystack that is not a literal, a word
        // no MediaKind method returns, and spellings as data rather than a decision.
        $quiet = $kind === 'unknown' || in_array('movie', $kinds, true) || $kind === 'show' || $kind === 'artist';
        $data = ['movie' => 'Movie', 'series' => 'Series'];

        return $label . ($isEntry ? '1' : '0') . ($isMusic ? '1' : '0') . ($quiet ? '1' : '0') . count($data);
    }
}
