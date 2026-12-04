<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Web\Config\GeneralSearchTypeCatalog;
use App\Web\Presenters\GeneralSearchResultPresenter;
use App\Web\Repositories\GeneralSearchRepository;
use App\Web\Repositories\TrackPresetSampleFileRepository;

/**
 * The files the Tracks Preset Builder's result panel can show: the files of Edit Tracks, or
 * a sample file found by a library search and remembered for the next opening.
 *
 * @phpstan-type SampleFile array{id: int, name: string}
 * @phpstan-type SampleHit array{id: int, name: string, title: string}
 */
final class TrackPresetSampleFiles
{
    public const string SETTING_KEY = 'track_preset_builder.sample_file';


    public function __construct(
        private readonly TrackPresetSampleFileRepository $sampleFileRepository,
        private readonly GeneralSearchRepository $generalSearchRepository,
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly AppSettingsRepository $appSettingsRepository,
        private readonly Config $config,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return SampleFile|null The file picked last time, while it still qualifies. */
    public function remembered(): ?array
    {
        $path = $this->config->settingString(self::SETTING_KEY);
        $file = $path === '' ? null : $this->sampleFileRepository->fileAtPath($path);

        return $file === null ? null : ['id' => $file['id'], 'name' => basename($file['path'])];
    }

    /**
     * The picked file, remembered for the next opening, or null when it does not qualify or the
     * database did not answer, which the log then holds, so a failed read remembers nothing.
     *
     * @return SampleFile|null
     */
    public function remember(int $mediaFileId): ?array
    {
        $read = $this->mediaFileRepository->findFileById($mediaFileId)->log($this->resultHandler, __METHOD__);
        $file = $read->isFailure() ? null : $read->getValue();
        $sample = $file === null ? null : $this->sampleFileRepository->fileAtPath($file->filePath);
        if ($sample === null) {
            return null;
        }
        $this->appSettingsRepository->upsertRaw(self::SETTING_KEY, $sample['path'])->log($this->resultHandler, __METHOD__);

        return ['id' => $sample['id'], 'name' => basename($sample['path'])];
    }

    /**
     * The search hits that have a file the result panel can compile, each with that file.
     *
     * @return list<SampleHit>
     */
    public function search(string $term): array
    {
        $term = trim($term);
        if ($term === '') {
            return [];
        }
        $found = $this->generalSearchRepository->search($term, self::searchTypes(), SettingsRegistry::TRACK_PRESET_SAMPLE_SEARCH_LIMIT)
            ->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return [];
        }
        $items = $found->getValue()['items'];
        if ($items === [] && $found->getValue()['close_search']) {
            $close = $this->generalSearchRepository->searchClose($term, self::searchTypes(), SettingsRegistry::TRACK_PRESET_SAMPLE_SEARCH_LIMIT, [])
                ->log($this->resultHandler, __METHOD__);
            $items = $close->isSuccess() ? $close->getValue()['items'] : [];
        }
        $hits = [];
        $seen = [];
        foreach ($items as $hit) {
            $file = match (true) {
                GeneralSearchTypeCatalog::entryKindOf($hit->entityType) !== null => $this->sampleFileRepository->firstFileOfEntry($hit->entityId),
                $hit->mediaTitleId !== null => $this->sampleFileRepository->firstFileOfTitle($hit->mediaTitleId),
                default => null,
            };
            if ($file === null || isset($seen[$file['id']])) {
                continue;
            }
            $seen[$file['id']] = true;
            $hits[] = ['id' => $file['id'], 'name' => basename($file['path']), 'title' => GeneralSearchResultPresenter::title($hit)];
        }

        return $hits;
    }

    /**
     * The hit types a search looks through: series and movie titles, each standing for its first
     * file, and episodes.
     *
     * @return list<string>
     */
    private static function searchTypes(): array
    {
        return [
            MediaKind::Series->titleKind(),
            MediaKind::Movie->titleKind(),
            (string) MediaKind::Series->entrySearchType(),
        ];
    }

    /**
     * The files of Edit Tracks in their order, by id, with the ones no longer live left out.
     * When the database does not answer, the list is empty and the log holds the failure, so
     * the result panel shows no sample and nothing runs on it.
     *
     * @param list<int> $fileIds
     * @return list<SampleFile>
     */
    public function files(array $fileIds): array
    {
        $read = $this->mediaFileRepository->findLiveFilePathsByIds($fileIds)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return [];
        }
        $paths = $read->getValue();
        $files = [];
        foreach ($fileIds as $fileId) {
            if (isset($paths[$fileId])) {
                $files[] = ['id' => $fileId, 'name' => basename($paths[$fileId])];
            }
        }

        return $files;
    }
}
