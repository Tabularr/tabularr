<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Connections\Servarr\Models\ServarrLanguageMapper;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Models\Result;
use App\MediaManager\MediaManagerFileLanguageEditor;
use App\MediaManager\MediaManagerFileReader;
use App\MediaManager\MediaManagerFolderRenamer;
use App\MediaManager\MediaManagerTitleTagger;
use App\MediaManager\Models\MediaManagerFolderRename;
use App\MediaManager\Models\MediaManagerLanguageFile;
use App\MediaManager\Models\MediaManagerLanguageVocabulary;
use App\MediaManager\Models\MediaManagerQualityCutoff;

/**
 * Reads and edits what Sonarr, Radarr or Lidarr records for the title a path belongs to: its
 * tags, its files' languages and format scores, and its folder name.
 *
 * Each call finds the connection and the item from the path through {@see ServarrProcessor},
 * as the processor always has, and maps the answer to the app's own values.
 */
final readonly class ServarrTitleRecords implements MediaManagerTitleTagger, MediaManagerFileLanguageEditor, MediaManagerFileReader, MediaManagerFolderRenamer
{
    public function __construct(
        private ServarrProcessor      $servarrProcessor,
        private ServarrLanguageMapper $languageMapper,
    ) {}

    public function types(): array
    {
        return ['radarr', 'sonarr', 'lidarr'];
    }

    public function tagLabels(string $path): ?array
    {
        $tags = $this->servarrProcessor->getTags($path);
        if ($tags === null) {
            return null;
        }

        return array_values(array_map(static fn(array $tag): string => $tag['label'], $tags));
    }

    /** @return Result<bool> */
    public function addTag(string $path, string $tag): Result
    {
        return $this->servarrProcessor->addTag($path, $tag);
    }

    /** @return Result<bool> */
    public function removeTag(string $path, string $tag): Result
    {
        return $this->servarrProcessor->removeTag($path, $tag);
    }

    public function languageFiles(string $titlePath): ?array
    {
        $files = $this->servarrProcessor->getFilesByTitlePath($titlePath);
        if ($files === null) {
            return null;
        }

        $languageFiles = [];
        foreach ($files as $file) {
            $languageFiles[] = new MediaManagerLanguageFile(
                $file->id,
                $file->path,
                $file->relativePath,
                array_values($this->languageMapper->getIso2FromArrLanguages($file->languages)),
            );
        }

        return $languageFiles;
    }

    public function languageVocabulary(string $titlePath): ?MediaManagerLanguageVocabulary
    {
        $languageIds = $this->servarrProcessor->languageIds($titlePath);

        return $languageIds === null ? null : new MediaManagerLanguageVocabulary($this->languageMapper->recordedIso2($languageIds), $languageIds);
    }

    public function updateLanguages(string $titlePath, MediaManagerLanguageVocabulary $vocabulary, array $changes): ?array
    {
        // Each file's current languages, so a regional variant it holds is sent back as itself.
        $files = $this->servarrProcessor->getFilesByTitlePath($titlePath);
        if ($files === null) {
            return null;
        }
        $held = [];
        foreach ($files as $file) {
            $held[$file->id] = $file->languages;
        }

        $edits = [];
        $unsent = [];
        foreach ($changes as $change) {
            $languages = $this->languageMapper->buildEditorLanguagesPayload($vocabulary->languageNames, $change['languages'], $held[$change['fileId']] ?? []);
            // An empty list would clear the record, so the file is not sent.
            if ($languages === []) {
                $unsent[] = $change['fileId'];
                continue;
            }
            $edits[] = ['id' => $change['fileId'], 'fields' => ['languages' => $languages]];
        }

        $results = $edits === [] ? [] : $this->servarrProcessor->editFiles($titlePath, $edits);
        if ($results === null) {
            return null;
        }

        $updated = array_values(array_map(
            static fn(array $result): array => ['fileIds' => array_values($result['fileIds']), 'success' => $result['success']],
            $results,
        ));
        if ($unsent !== []) {
            $updated[] = ['fileIds' => $unsent, 'success' => false];
        }

        return $updated;
    }

    /** @return Result<list<string>> */
    public function knownFilePaths(string $titlePath): Result
    {
        return $this->servarrProcessor->getKnownFilePathsByTitlePath($titlePath);
    }

    public function fileFormatScores(string $titlePath): ?array
    {
        return $this->servarrProcessor->getEpisodeFilesCustomFormatScores($titlePath);
    }

    public function fileReleaseGroups(string $path): ?array
    {
        $files = $this->servarrProcessor->getFilesByTitlePath($path);
        if ($files === null) {
            return null;
        }

        $groups = [];
        foreach ($files as $file) {
            $key = $file->relativePath !== '' ? $file->relativePath : $file->path;
            if ($key !== '') {
                $groups[$key] = trim($file->releaseGroup);
            }
        }

        return $groups;
    }

    public function qualityCutoff(string $titlePath): ?MediaManagerQualityCutoff
    {
        $profile = $this->servarrProcessor->getQualityProfile($titlePath);

        return $profile === null ? null : new MediaManagerQualityCutoff($profile->upgradeAllowed, $profile->cutoffFormatScore);
    }

    public function renameTitleFolder(string $titlePath, array $taskRunFiles, ?\Closure $beforeRequest = null): Result
    {
        return $this->servarrProcessor->renameTitleDirectory($titlePath, $taskRunFiles, $beforeRequest);
    }

    public function moveTitleFolder(string $titlePath, string $folderName, ?\Closure $beforeRequest = null): Result
    {
        return $this->servarrProcessor->moveTitleDirectory($titlePath, $folderName, $beforeRequest);
    }

    /** @return Result<mixed> */
    public function awaitTitleFolderMove(MediaManagerFolderRename $rename): Result
    {
        return $this->servarrProcessor->awaitTitleFolderMove($rename->newTitlePath, $rename->itemId);
    }

    public function suggestTitleFolder(string $titlePath): Result
    {
        return $this->servarrProcessor->suggestTitleDirectory($titlePath);
    }
}
