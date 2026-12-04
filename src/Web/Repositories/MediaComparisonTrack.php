<?php

declare(strict_types=1);

namespace App\Web\Repositories;

/**
 * One stream of a compared file, reduced to what a comparison reads: its kind, its language,
 * its format as a label, its own title and whether it plays by default.
 */
final readonly class MediaComparisonTrack
{
    public const string VIDEO = 'video';
    public const string AUDIO = 'audio';
    public const string SUBTITLE = 'subtitle';

    /**
     * @param string $kind one of {@see self::VIDEO}, {@see self::AUDIO} and {@see self::SUBTITLE}
     * @param string $language the stored two-letter code in capitals, such as `EN`, or ''
     * @param string $format such as `HEVC 1080p`, `EAC3 5.1` or `SRT`
     */
    public function __construct(
        public string $kind,
        public string $language,
        public string $format,
        public string $title,
        public bool $default,
        public bool $forced,
    ) {}
}
