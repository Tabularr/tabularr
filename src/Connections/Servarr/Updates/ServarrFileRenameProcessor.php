<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrRenamePreviewClient;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrTitleRef;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\RowCast;
use App\Core\Utils\StringUtils;
use App\Library\Rename\RepeatedYear;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaManager\Models\MediaManagerFileRename;
use App\MediaManager\Models\MediaManagerRenameAdjustments;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

/**
 * Works out the name each file of one Sonarr series or Radarr movie gets from its rename
 * suggestion, and logs the names that will be written.
 *
 * With `$verifyCurrent` on, a suggestion is used only when Sonarr or Radarr has read the
 * file as it is now. A size that differs from the file on disk means the title was not
 * rescanned, and a language list that differs from the app's MediaInfo means an in-place
 * edit kept the size, so Sonarr or Radarr never re-read it. See
 * docs/MEDIA_MANAGERS.md "Rescan and rename".
 */
class ServarrFileRenameProcessor
{
    /** Language codes that name no language, which neither side lists consistently. */
    private const array NO_LANGUAGE = ['UND', 'ZXX', 'MUL'];

    public function __construct(
        private readonly LoggerInterface            $logger,
        private readonly StringUtils                $stringUtils,
        private readonly ServarrRenamePreviewClient $servarrRenamePreviewClient,
        private readonly ServarrFilesClient         $servarrFilesClient,
        private readonly MediaInfoRepository        $mediaInfoRepository,
        private readonly LanguageUtils              $languageUtils,
    ) {}

    /**
     * The rename or skip for each of the given files that needs one, keyed by the file's
     * path. A file Sonarr or Radarr would leave as it is has no entry.
     *
     * A title whose files Sonarr or Radarr has not read since they changed size is a
     * failure logged as a warning, because no suggestion for it can be trusted.
     *
     * @param list<TaskRunFile> $taskRunFiles
     * @return Result<array<string, MediaManagerFileRename>>
     */
    public function plan(
        ServarrTitleRef          $title,
        array                    $taskRunFiles,
        MediaManagerRenameAdjustments $adjustments,
        bool                     $verifyCurrent,
    ): Result {
        $context = $title->context;
        $preview = $this->servarrRenamePreviewClient->getPreview($context, $title->itemId);
        if ($preview === null) {
            return Result::commandFailure(sprintf(
                'Could not read the rename suggestions for %s ID %d from %s.',
                LogText::name($context->getEntityLabel()),
                $title->itemId,
                LogText::name($context->getConnectionName()),
            ));
        }

        $records = [];
        if ($verifyCurrent) {
            $records = $this->servarrFilesClient->getFiles($context, $title->itemId);
            $stale = $this->firstStaleSize($records, $taskRunFiles, $context->getConnectionName());
            if ($stale !== null) {
                return Result::runtimeFailure($stale, LogLevel::Warning);
            }
        }

        $titlePath = rtrim($context->getTitlePath(), '/\\') . '/';
        $plan = [];
        foreach ($taskRunFiles as $taskRunFile) {
            $realPath = $taskRunFile->getRealPath();

            if ($verifyCurrent) {
                $record = self::recordFor($records, $realPath);
                $stale = $record === null ? null : $this->staleLanguages($record, $taskRunFile, $context->getConnectionName());
                if ($record !== null && $stale !== null) {
                    $plan[$realPath] = MediaManagerFileRename::skip($record->id, $realPath, $stale);
                    continue;
                }
            }

            $suggestion = self::suggestionFor($preview, $realPath, $context->getFileRenameIdField());
            if ($suggestion === null) {
                continue;
            }

            $written = $this->writtenRelativePath($suggestion['newPath'], $adjustments);
            if ($written === $suggestion['existingPath']) {
                continue;
            }

            // A suggestion is a path inside the title folder. Anything else is never followed,
            // because the app would move the file there itself.
            $relative = ServarrRenamePath::insideTitleFolder($written, $context->usesWindowsPaths());
            if ($relative === null) {
                $plan[$realPath] = MediaManagerFileRename::leavesTitleFolder($suggestion['id'], $realPath, sprintf(
                    '%s suggests "%s" for "%s", which is not a path inside the title folder, so the file keeps its name.',
                    $context->getConnectionName(),
                    $suggestion['newPath'],
                    basename($realPath),
                ));
                continue;
            }

            $plan[$realPath] = MediaManagerFileRename::rename($suggestion['id'], $realPath, $titlePath . $relative);
        }

        $this->logPlan($title, $plan);

        return Result::successWithArray($plan);
    }

    /**
     * The preview entry for a file, or null when Sonarr or Radarr suggests no new name.
     *
     * @param array<int, array<string, mixed>> $preview
     * @return array{id: int, existingPath: string, newPath: string}|null
     */
    private static function suggestionFor(array $preview, string $realPath, string $fileIdField): ?array
    {
        foreach ($preview as $item) {
            $existingPath = Cast::toString($item['existingPath'] ?? '');
            $newPath = Cast::toString($item['newPath'] ?? '');
            if (!isset($item[$fileIdField]) || $newPath === '' || !ServarrRenamePath::pathMatchesFilter($existingPath, $realPath)) {
                continue;
            }

            return ['id' => Cast::toInt($item[$fileIdField]), 'existingPath' => $existingPath, 'newPath' => $newPath];
        }

        return null;
    }

    /** The suggested path relative to the title folder, with the adjustments applied. */
    private function writtenRelativePath(string $suggested, MediaManagerRenameAdjustments $adjustments): string
    {
        $written = $suggested;
        if ($adjustments->stripSpecialCharacters) {
            $written = $this->stringUtils->stripSpecialCharacters($written);
        }
        if ($adjustments->removeRepeatedYear) {
            $written = RepeatedYear::keptOnce($written);
        }

        return $written;
    }

    /**
     * The warning for the first file whose size Sonarr or Radarr has stored differently from
     * the file on disk, or null when every known file matches.
     *
     * @param array<int, ServarrApiFile> $records
     * @param list<TaskRunFile> $taskRunFiles
     */
    private function firstStaleSize(array $records, array $taskRunFiles, string $connectionName): ?string
    {
        foreach ($taskRunFiles as $taskRunFile) {
            $realPath = $taskRunFile->getRealPath();
            $record = self::recordFor($records, $realPath);
            $size = @filesize($realPath);
            if ($record === null || $size === false || $record->size === $size) {
                continue;
            }

            return sprintf(
                'The title is skipped, because %s has not read "%s" since it changed: it stores %d bytes and the file has %d.',
                $connectionName,
                basename($realPath),
                $record->size,
                $size,
            );
        }

        return null;
    }

    /**
     * The reason to skip a file whose audio or subtitle languages Sonarr or Radarr lists
     * differently from the app's MediaInfo, or null when they agree or either side is unknown.
     */
    private function staleLanguages(ServarrApiFile $record, TaskRunFile $taskRunFile, string $connectionName): ?string
    {
        $mediaFileId = $taskRunFile->getMediaFileId();
        if ($mediaFileId === null) {
            return null;
        }

        $kinds = [
            'audio'    => [Cast::toString($record->mediaInfo['audioLanguages'] ?? ''), $this->mediaInfoRepository->findAudioTrackRowsByMediaFileId($mediaFileId)],
            'subtitle' => [Cast::toString($record->mediaInfo['subtitles'] ?? ''), $this->mediaInfoRepository->findTextTrackRowsByMediaFileId($mediaFileId)],
        ];
        foreach ($kinds as $kind => [$remoteList, $trackRows]) {
            if ($trackRows === []) {
                continue;
            }
            $remote = $this->languageSet(explode('/', $remoteList));
            $local = $this->languageSet(array_map(
                static fn(array $row): string => RowCast::nullableString($row['language_normalized'] ?? null)
                    ?? RowCast::nullableString($row['language'] ?? null)
                    ?? '',
                $trackRows,
            ));
            if ($remote === $local) {
                continue;
            }

            return sprintf(
                '%s still lists %s languages %s, and the file has %s. An edit that keeps the file size is not re-read by a rescan, so its suggested name is out of date.',
                $connectionName,
                $kind,
                $remote === [] ? 'none' : implode('+', $remote),
                $local === [] ? 'none' : implode('+', $local),
            );
        }

        return null;
    }

    /**
     * Two-letter codes, sorted and unique, with codes that name no language left out.
     *
     * @param array<int, string> $codes
     * @return list<string>
     */
    private function languageSet(array $codes): array
    {
        $set = [];
        foreach ($codes as $code) {
            $iso2 = $this->languageUtils->normalizeToIso2($code);
            if ($iso2 === null || in_array(strtoupper(trim($code)), self::NO_LANGUAGE, true)) {
                continue;
            }
            $set[$iso2] = $iso2;
        }
        ksort($set);

        return array_values($set);
    }

    /** @param array<int, ServarrApiFile> $records */
    private static function recordFor(array $records, string $realPath): ?ServarrApiFile
    {
        foreach ($records as $record) {
            if (ServarrRenamePath::pathMatchesFilter($record->relativePath, $realPath)) {
                return $record;
            }
        }

        return null;
    }

    /** @param array<string, MediaManagerFileRename> $plan */
    private function logPlan(ServarrTitleRef $title, array $plan): void
    {
        $renames = array_values(array_filter($plan, static fn(MediaManagerFileRename $rename): bool => $rename->skipReason === null));
        if ($renames === []) {
            $this->logger->verbose(sprintf('No files need renaming for %s ID %d.', LogText::name($title->context->getEntityLabel()), $title->itemId));
            return;
        }

        $count = count($renames);
        $this->logger->info(sprintf(
            '%s to rename in %s ID %d:',
            CountFormatter::withNoun($count, 'file', 'files'),
            LogText::name($title->context->getEntityLabel()),
            $title->itemId,
        ));
        $padding = strlen((string) $count) + 4;
        foreach ($renames as $index => $rename) {
            $this->logger->info(sprintf(
                "  %s%s\n%s%s",
                str_pad(($index + 1) . '.', $padding - 2),
                LogText::path($rename->oldPath),
                str_pad('', $padding),
                LogText::path($rename->newPath),
            ));
        }
    }
}
