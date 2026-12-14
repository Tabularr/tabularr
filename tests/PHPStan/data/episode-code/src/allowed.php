<?php

declare(strict_types=1);

namespace App\Core\Utils {
    /** Allowed: the authority writes the codes. */
    final class EpisodeCode
    {
        public static function episode(int $season, int $episode): string
        {
            return sprintf('S%02dE%02d', $season, $episode);
        }
    }
}

namespace App\Web\Presenters\Fixture {
    /** Allowed: a size, a percentage, and a code read rather than written. */
    final class NotAnEpisodeCode
    {
        public function size(int $width, int $height): string
        {
            return $width . 'x' . $height;
        }

        public function percent(int $share): string
        {
            return sprintf('%d%%', $share);
        }

        public function read(string $name): bool
        {
            return preg_match('/S(\d+)E(\d+)/i', $name) === 1;
        }
    }
}
