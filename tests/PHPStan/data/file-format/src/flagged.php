<?php

declare(strict_types=1);

namespace App\Web\Services\Fixture;

/** Flagged: each list names the file types a feature takes by hand. */
final class HandListedFormats
{
    private const array TRACK_EDIT_CONTAINERS = ['mkv', 'mp4', 'm4v'];

    public function embeds(string $extension): bool
    {
        return in_array($extension, ['mkv', 'mp4'], true);
    }

    public function retimes(string $extension): bool
    {
        return in_array($extension, ['srt', 'vtt', 'ass', 'ssa'], true);
    }

    public function cleans(string $extension): bool
    {
        return in_array($extension, ['srt', 'ass'], true) && self::TRACK_EDIT_CONTAINERS !== [];
    }
}
