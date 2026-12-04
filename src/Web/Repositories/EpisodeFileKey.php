<?php

declare(strict_types=1);

namespace App\Web\Repositories;

/**
 * A comparable key for the same work, read from a filename, which keeps distinct works sharing
 * a title-level media item apart, such as episodes of a season or tracks of an album.
 */
final class EpisodeFileKey
{
    /**
     * A season and episode marker wins when present. Otherwise the key is a normalized filename
     * stem with the bracketed quality and codec tags stripped, so two re-encodes of one work,
     * which differ only inside brackets, match while different tracks and episodes do not.
     */
    public static function of(string $filename): string
    {
        if (preg_match('/S\d{1,4}E\d{1,4}(?:-?E\d{1,4})?/i', $filename, $m) === 1) {
            return 'EP:' . strtoupper($m[0]);
        }
        if (preg_match('/\bE\d{1,4}\b/i', $filename, $m) === 1) {
            return 'EP:' . strtoupper($m[0]);
        }

        $stem = preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $filename) ?? $filename;
        $stem = preg_replace('/\[[^\]]*]/', '', $stem) ?? $stem;
        $stem = preg_replace('/\s+/', ' ', $stem) ?? $stem;

        return 'STEM:' . strtolower(trim($stem));
    }
}
