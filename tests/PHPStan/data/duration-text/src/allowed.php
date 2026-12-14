<?php

declare(strict_types=1);

namespace App\Core\Utils {
    /** Allowed: the authority writes the styles. */
    final class DurationFormatter
    {
        public static function position(int $total): string
        {
            return sprintf('%d:%02d', intdiv($total, 60), $total % 60) . intdiv($total, 60) . 'm';
        }
    }
}

namespace App\MediaProcessing\Subtitles\Formatting {
    /** Allowed: an SRT cue time is the file format's own. */
    final class SrtFormattingPolicy
    {
        public static function cue(int $ms): string
        {
            return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
        }
    }
}

namespace App\Web\Presenters\Fixture {
    /** Allowed: a unit after a count that is no span, and a size. */
    final class NotASpan
    {
        public function pixels(int $width): string
        {
            return $width . 'px';
        }

        public function percent(float $share): string
        {
            return (int) round($share * 100) . '%';
        }

        public function plural(string $label): string
        {
            return $label . 's';
        }

        public function sqliteModifier(int $seconds): string
        {
            return '-' . $seconds . ' seconds';
        }
    }
}
