<?php

declare(strict_types=1);

namespace App\Web\ValueCatalogs;

use App\Core\Models\Result;
use App\Core\ValueCatalog;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\Web\Repositories\FileExtensionCountRepository;
use App\Web\Repositories\TrackValueCountRepository;

/**
 * Subtitle file extensions, ranked by the subtitles the library holds.
 *
 * The subtitle format options compare a track's extension, which its codec id resolves to,
 * so an embedded track counts under its resolved extension and a sidecar file under its own.
 */
final class SubtitleFormatCatalogProvider implements ValueCatalogProvider
{
    public function __construct(
        private readonly TrackValueCountRepository    $trackValues,
        private readonly FileExtensionCountRepository $fileExtensions,
    ) {}

    #[\Override]
    public function catalog(): ValueCatalog
    {
        return ValueCatalog::SubtitleFormat;
    }

    #[\Override]
    public function supplied(): array
    {
        $entries = [];
        foreach (SubtitleFormat::EXTENSION_NAMES as $extension => $name) {
            $entries[] = new CatalogEntry($extension, $name);
        }

        return $entries;
    }

    #[\Override]
    public function library(): Result
    {
        $embedded = $this->trackValues->subtitleCodecs();
        if ($embedded->isFailure()) {
            return $embedded;
        }
        $files = $this->fileExtensions->extensions();
        if ($files->isFailure()) {
            return $files;
        }

        $counts = [];
        foreach ($embedded->getValue() as $pair) {
            $extension = SubtitleFormat::resolveExtension($pair['codec_id'], $pair['format']);
            if ($extension !== '') {
                $counts[$extension] = ($counts[$extension] ?? 0) + $pair['tracks'];
            }
        }
        foreach ($files->getValue() as $row) {
            if (in_array($row['extension'], SubtitleFormat::EXTENSIONS, true)) {
                $counts[$row['extension']] = ($counts[$row['extension']] ?? 0) + $row['files'];
            }
        }
        arsort($counts);

        /** @var Result<list<string>> $result */
        $result = Result::successWithArray(array_map(strval(...), array_keys($counts)));
        return $result;
    }
}
