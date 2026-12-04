<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

use App\Nfo\Scan\NfoRole;

/** One NFO file that may be written, and what it is of. */
final readonly class NfoTarget
{
    /** @param list<array{id: int, season: int, episode: int}> $entries The episodes of the video, in order. */
    public function __construct(
        public string $path,
        public NfoRole $role,
        public int $titleId,
        public string $titlePath,
        public array $entries = [],
    ) {}

    /** The key of an episode's block. */
    public static function keyOf(int $season, int $episode): string
    {
        return 's' . $season . 'e' . $episode;
    }
}
