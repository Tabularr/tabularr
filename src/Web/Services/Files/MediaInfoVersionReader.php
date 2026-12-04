<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

use App\Config\SettingsRegistry;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\FileTypeService;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\Library\Restore\TrashSourceResolver;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Worker\MediaFileReferences;
use App\Web\Presenters\MediaInfoCompare\CompareSource;

/**
 * Reads the MediaInfo of one version of a media file, from the best source it still has.
 *
 * A live version's MediaInfo is the library's stored record. A replaced version is probed
 * from the copy the trash keeps, which has every field, and else read from the snapshot
 * MediaInfo History kept when it was replaced, which has the curated ones. The trashed copy
 * is found through {@see TrashSourceResolver}, the authority the trashed-version preview
 * and its MediaInfo endpoint use, so a compare reads no file a preview could not.
 *
 * A file is asked first through {@see UnreachableRootGuard}, which asks a share from a child,
 * so mediainfo runs only on a share that has just answered.
 */
final class MediaInfoVersionReader
{
    public function __construct(
        private readonly MediaFileRepository  $mediaFiles,
        private readonly MediaInfoRepository  $mediaInfo,
        private readonly MediaInfoHistory     $history,
        private readonly TrashSourceResolver  $trashSources,
        private readonly MediaInfoJsonParser  $parser,
        private readonly CommandRunner        $commands,
        private readonly ToolPathResolver     $toolPaths,
        private readonly ResultHandler        $resultHandler,
        private readonly UnreachableRootGuard $rootGuard,
    ) {}

    /** Whether a file with this extension is a video or audio file the compare reads. */
    public static function reads(string $extension): bool
    {
        $extension = strtolower(ltrim(trim($extension), '.'));

        return $extension !== '' && FileTypeService::isPrimaryMediaExtension($extension);
    }

    /**
     * One version's MediaInfo. `$side` names the version in the message of a failure, which
     * the compare shows in place of the diff.
     *
     * @return Result<VersionMediaInfo>
     */
    public function read(int $mediaFileId, string $side): Result
    {
        $read = $this->mediaFiles->findFileById($mediaFileId);
        if ($read->isFailure()) {
            return $read;
        }
        $file = $read->getValue();
        if ($file === null) {
            return Result::fileNotFoundFailure('The ' . $side . ' version is not in the library database.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (!self::reads($file->fileExtension)) {
            return Result::invalidFileExtensionFailure('The ' . $side . ' version is not a video or audio file.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($file->deletedAt === null) {
            $stored = $this->mediaInfo->findRecordByMediaFileId($file->id)->log($this->resultHandler, __METHOD__);
            if ($stored->isFailure()) {
                return $stored;
            }
            $record = $stored->getValue();

            return $record instanceof MediaInfoRecord
                ? Result::successWithObject(new VersionMediaInfo($record, CompareSource::Stored))
                : Result::fileNotFoundFailure('The ' . $side . ' version has no MediaInfo yet. A library scan reads it.', LogLevel::Notice)
                    ->withCategory(LogCategory::forClass(self::class));
        }

        $copy = $this->trashedCopyPath($file);
        if ($copy !== null) {
            $probed = $this->probe($copy, $file->id, 'media_file_id=' . $file->id)->log($this->resultHandler, __METHOD__);
            if ($probed->isSuccess()) {
                return Result::successWithObject(new VersionMediaInfo($probed->getValue(), CompareSource::TrashedCopy));
            }
        }

        $snapshot = $this->history->find($file->id)->log($this->resultHandler, __METHOD__);
        if ($snapshot->isFailure()) {
            return $snapshot;
        }
        $kept = $snapshot->getValue();
        if ($kept !== null) {
            return Result::successWithObject(new VersionMediaInfo($kept->record, CompareSource::Snapshot, $kept->capturedAt));
        }

        return Result::fileNotFoundFailure(
            'The ' . $side . ' version is no longer in the trash, and its MediaInfo was not kept, so it cannot be compared.',
            LogLevel::Notice,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The trashed copy of a replaced version, or null when the trash no longer holds it.
     */
    public function trashedCopyPath(MediaFile $file): ?string
    {
        if ($file->deletedAt === null) {
            return null;
        }
        $source = $this->trashSources->resolve($file, null, $this->rootGuard);

        return $source !== null && $this->rootGuard->isReadable($source->path) === true ? $source->path : null;
    }

    /**
     * Probes one file with mediainfo. `$context` says how the file was addressed, for the
     * log line of a failure.
     *
     * @return Result<MediaInfoRecord>
     */
    public function probe(string $path, int $mediaFileId, string $context): Result
    {
        $stat = $this->rootGuard->stat($path);
        if ($stat === null) {
            return Result::fileSystemFailure('The drive that holds ' . $context . ' is not answering.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($stat === false) {
            return Result::fileNotFoundFailure('mediainfo found no file for ' . $context . '.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $refusal = MediaFileReferences::reasonOn(HostPlatform::current(), $path);
        if ($refusal !== null) {
            return Result::commandFailure('mediainfo was not given ' . $context . '. ' . $refusal, LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $run = $this->commands->run(
            $this->toolPaths->commandLine(ExternalTool::MediaInfo)->with('-f', '--Output=JSON', $path),
            timeoutSeconds: SettingsRegistry::TOOL_PAGE_TIMEOUT_SECONDS,
            maxOutputBytes: SettingsRegistry::MEDIAINFO_OUTPUT_MAX_BYTES,
        );
        $output = $this->commands->output();
        if ($run->isFailure() || trim($output) === '') {
            return Result::commandFailure('mediainfo could not read ' . $context . ': ' . ReaderMessage::of($run), LogLevel::Warning)->withCause($run)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $json = Json::decodeValue($output, $problem);
        if ($problem !== null || !is_array($json) || empty($json['media'])) {
            return Result::parsingFailure('mediainfo gave no media section for ' . $context . ($problem !== null ? ': ' . $problem : '.'), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array<string, mixed> $json */
        return Result::successWithObject($this->parser->parse(
            $json,
            $mediaFileId,
            $stat['mtime'],
            $stat['size'],
        ));
    }
}
