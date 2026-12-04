<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata;

/**
 * The four sample stems shown on the File Naming settings page, so the user can see wrap
 * and placement against Sonarr, TRaSH, scene and Plex-simple names. Filename Layouts shows
 * all four, and Version Tag shows the first SHORT_COUNT beside the fields that change it.
 */
final class VersionTagPreview
{
    /** How many samples the short preview under Placement shows. */
    public const int SHORT_COUNT = 1;

    /** @var list<array{label: string, path: string}> */
    public const array SAMPLES = [
        [
            'label' => 'Sonarr episode',
            'path'  => '/media/Show Name (2020) - S01E01 - [other_custom_formats][WEBDL-1080p][HDR][DDP 5.1][x265] - Episode Title-EMBER.mkv',
        ],
        [
            'label' => 'TRaSH movie',
            'path'  => '/media/Movie (2009) [Bluray-1080p][DTS-HD MA 5.1][x265]-GROUP.mkv',
        ],
        [
            'label' => 'Scene',
            'path'  => '/media/Show.Name.S01E01.1080p.WEB-DL.DDP5.1.H.264-GROUP.mkv',
        ],
        [
            'label' => 'Plex-simple',
            'path'  => '/media/Movie (2009).mkv',
        ],
    ];

    public function __construct(
        private readonly VersionTagEditor $editor,
    ) {}

    /**
     * @param int|null $limit The number of samples, from the first, or null for every one.
     * @return list<array{label: string, before: string, after: string}>
     */
    public function lines(VersionTagStyle $style, ?int $limit = null): array
    {
        $lines = [];
        foreach (array_slice(self::SAMPLES, 0, $limit) as $sample) {
            $after = $this->editor->getNewVersionPath($sample['path'], $style);
            $lines[] = [
                'label'  => $sample['label'],
                'before' => basename($sample['path']),
                'after'  => basename($after),
            ];
        }

        return $lines;
    }
}
