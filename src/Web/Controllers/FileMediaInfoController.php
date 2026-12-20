<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Models\MediaFile;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Worker\MediaFileReferences;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\Streaming\SourceFacts;
use App\Streaming\SourceProbe;
use App\Streaming\VideoCopyCheck;
use App\Tasks\Execution\History\TrashCompanionLocator;
use App\Tasks\Staging\StagedOutputLocator;
use App\Web\Config\Icon;
use App\Web\Http\ApiResponder;
use App\Web\Http\MimeTypes;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\CliViewerTurn;
use App\Web\Services\Files\MediaInfoResponsePresenter;
use App\Web\Services\Files\MediaInfoVersionReader;
use App\Web\Services\Files\PlayableFileLocator;

final class FileMediaInfoController
{
    /** What the XML view of a file says when the database did not answer for the file's identity. */
    public const string IDENTITY_UNREAD = 'The database did not answer, so the title and episodes of the file could not be read.';

    /**
     * The "nothing to report" payload. A preview player asks for mediainfo to decorate
     * itself; when it cannot be produced the player must still open, so every miss
     * answers 200 with this shape instead of an error status.
     */
    private const array EMPTY_MEDIAINFO = [
        'needs_transcode'    => false,
        'audio_tracks'       => [],
        'video_codec'        => null,
        'video_mime'         => null,
        'container_mime'     => null,
        'needs_video_encode' => false,
        'starts_far_from_zero' => false,
        'text_tracks'        => [],
    ];

    public function __construct(
        private readonly MediaFileRepository        $mediaFileRepository,
        private readonly MediaIdentityRepository    $mediaIdentityRepository,
        private readonly PlayableFileLocator        $playableFileLocator,
        private readonly LoggerInterface             $logger,
        private readonly ResultHandler              $resultHandler,
        private readonly MediaInfoRepository        $mediainfoRepository,
        private readonly MediaInfoResponsePresenter $mediainfoPresenter,
        private readonly MediaManagerSatelliteRepository     $mediaManagerSatelliteRepository,
        private readonly Config                     $config,
        private readonly CommandRunner                $execCommand,
        private readonly MediaInfoVersionReader     $versions,
        private readonly ToolPathResolver $toolPaths,
        private readonly StagedOutputLocator $stagedOutputs,
        private readonly TrashCompanionLocator $trashCompanions,
        private readonly CliViewerTurn $cliViewerTurn,
        private readonly VideoCopyCheck $videoCopyCheck,
        private readonly SourceProbe $sourceProbe,
    ) {}

    /** GET /ui/files/{mediaFileId}/mediainfo */
    public function mediainfo(Request $request): Response
    {
        $mediaFileId = $request->getIntRoute('mediaFileId', 0);
        if ($mediaFileId < 1) {
            $this->logger->notice('mediainfo invalid media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return ApiResponder::error('Invalid media_file_id', 400, 'validation_error');
        }

        $result = $this->mediainfoRepository->findRecordByMediaFileId($mediaFileId)
            ->log($this->resultHandler, __METHOD__);

        if ($result->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($result), 500, 'db_error');
        }

        $read = $this->mediaFileRepository->findFileById($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($read), 500, 'db_error');
        }
        $file = $read->getValue();
        $extension = $file === null
            ? ''
            : ($file->fileExtension !== '' ? $file->fileExtension : (string) pathinfo($file->filename, PATHINFO_EXTENSION));
        $record = $result->getValue();
        $playback = [
            // A player opens this file, which is not the one it asked for where that one was replaced.
            'media_file_id' => $mediaFileId,
            'container_mime' => self::containerMime($extension),
            'needs_video_encode' => $file !== null && $this->videoCopyCheck->needsEncode($file->filePath, $extension, self::videoFormat($record)),
            'starts_far_from_zero' => $file !== null && $this->clockStartsFarFromZero($record, $file),
        ];
        if ($record === null) {
            return ApiResponder::ok([
                'needs_transcode' => false, 'audio_tracks' => [], 'video_codec' => null, 'video_mime' => null,
                ...$playback,
            ]);
        }

        return ApiResponder::ok([
            ...$this->mediainfoPresenter->build($record, $this->config->settingBool('ui.mediainfo_friendly_labels')),
            ...$playback,
        ]);
    }

    /**
     * The Content-Type the serve routes answer with for this extension, or null for none.
     *
     * The player asks the browser whether it opens this type before it plays the raw file,
     * because a codec the browser decodes can sit in a container it cannot open, such as
     * Matroska in Safari. {@see MimeTypes} is the one map both routes read. An extension it
     * does not know answers application/octet-stream, which names no container, so it is
     * null and the player keeps to the codec question alone.
     */
    private static function containerMime(string $extension): ?string
    {
        $ext = strtolower(ltrim($extension, '.'));
        $type = $ext === '' ? null : MimeTypes::forExtension($ext);

        return $type === null || !str_starts_with($type, 'video/') ? null : $type;
    }

    /**
     * GET /ui/files/{mediaFileId}/trashed-mediainfo
     *
     * MediaInfo for the trashed copy of a superseded version, addressed by row id. See
     * {@see \App\Web\Controllers\FileServeController::serveTrashedVersion()} for why the
     * row is the address.
     */
    public function trashedVersionMediaInfo(Request $request): Response
    {
        $mediaFileId = $request->getIntRoute('mediaFileId', 0);
        if ($mediaFileId < 1) {
            $this->logger->notice('trashedVersionMediaInfo invalid media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return ApiResponder::error('Invalid media_file_id', 400, 'validation_error');
        }

        $read = $this->mediaFileRepository->findFileById($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($read), 500, 'db_error');
        }
        $file = $read->getValue();
        if ($file === null || $file->deletedAt === null) {
            return ApiResponder::ok(self::EMPTY_MEDIAINFO);
        }

        $copy = $this->versions->trashedCopyPath($file);
        if ($copy === null) {
            return ApiResponder::ok(self::EMPTY_MEDIAINFO);
        }

        return $this->mediainfoForPath($copy, 'media_file_id=' . $mediaFileId, $file->fileExtension);
    }

    /**
     * GET /ui/staged/{id}/outputs/{index}/mediainfo
     *
     * The player's MediaInfo for a staged output, found by its row id and index.
     */
    public function stagedOutputMediaInfo(Request $request): Response
    {
        $stagedId = $request->getIntRoute('id', 0);
        $index = $request->getIntRoute('index', -1);
        $path = $stagedId > 0 && $index >= 0 ? $this->stagedOutputs->playablePath($stagedId, $index) : null;
        if (!is_string($path)) {
            return ApiResponder::ok(self::EMPTY_MEDIAINFO);
        }

        return $this->mediainfoForPath($path, 'staged_id=' . $stagedId . ' index=' . $index);
    }

    /**
     * GET /ui/trash-copies/{id}/mediainfo
     *
     * MediaInfo for a task-monitor trash companion, addressed by its `task_trash_copies` id as
     * {@see \App\Web\Controllers\FileServeController::serveTrashCompanion()} addresses it.
     */
    public function trashCompanionMediaInfo(Request $request): Response
    {
        $copyId = $request->getIntRoute('id', 0);
        $located = $this->trashCompanions->path($copyId)->log($this->resultHandler, __METHOD__);
        if ($located->isFailure()) {
            return ApiResponder::error('Unable to read the trash record', 500, 'db_error');
        }
        $path = $located->getValue();
        if ($path === '') {
            $this->logger->notice('Trash companion unavailable copy_id=' . $copyId, LogCategory::forClass(self::class));
            return ApiResponder::error('The trashed copy is no longer available', 404, 'not_found');
        }
        return $this->mediainfoForPath($path, 'copy_id=' . $copyId);
    }

    /**
     * Whether the file's clock starts far from 0, which the earliest delay of its video and sound
     * tracks says, as in an MKV cut out of a longer recording or an MP4 whose edit list starts late.
     * A browser plays such a file from its serve URL on that clock, where its time bar and its
     * subtitles would not count from 0, so the player streams it instead, which does.
     */
    public static function startsFarFromZero(?MediaInfoRecord $record): bool
    {
        $earliest = self::earliestDelay($record);

        return $earliest !== null && abs($earliest) >= SourceFacts::FAR_SECONDS;
    }

    /**
     * Whether a library file's clock starts far from 0, by its MediaInfo track delays, or by
     * ffprobe where MediaInfo gives none, as for a file whose MediaInfo was read fast. Detailed
     * MediaInfo set to Fast Scan Only leaves every file so, so ffprobe is the rule there, and it
     * is the start the stream and the speech of the file are read on. A file the player cannot
     * open is said to start at 0, and the stream that opens it then says why.
     */
    private function clockStartsFarFromZero(?MediaInfoRecord $record, MediaFile $file): bool
    {
        if (self::earliestDelay($record) !== null) {
            return self::startsFarFromZero($record);
        }
        $located = $this->playableFileLocator->locateFile($file, '[FileMediaInfoController] mediainfo');

        return is_string($located) && $this->sourceProbe->read($located)->shift() !== 0.0;
    }

    /** The earliest delay MediaInfo gives the file's video and sound tracks, or null when it gives none. */
    private static function earliestDelay(?MediaInfoRecord $record): ?float
    {
        $delays = array_filter(
            [...array_map(static fn($track): ?float => $track->delay, $record->videoTracks ?? []), ...array_map(static fn($track): ?float => $track->delay, $record->audioTracks ?? [])],
            static fn(?float $delay): bool => $delay !== null && is_finite($delay),
        );

        return $delays === [] ? null : min($delays);
    }

    /** The format of the file's first video track, or null when the record names none. */
    private static function videoFormat(?MediaInfoRecord $record): ?string
    {
        return ($record->videoTracks[0] ?? null)?->format;
    }

    /**
     * Probes one absolute path and presents the parsed record.
     *
     * Every failure, whether a missing binary, empty output, unparseable JSON or no media
     * section, answers with the same empty shape rather than an error status. The caller is a
     * preview player that has to open, without the codec pills. `$context` says how the file
     * was addressed, for the log line only. The container type comes from `$extension`, or
     * from the path without its trash suffix when that is empty, as the serve routes take it.
     */
    private function mediainfoForPath(string $filePath, string $context, string $extension = ''): Response
    {
        $extension = $extension !== '' ? $extension : TrashDirectoryNames::extensionOf($filePath);
        $probed = $this->versions->probe($filePath, 0, $context)->log($this->resultHandler, __METHOD__);
        $playback = [
            'container_mime' => self::containerMime($extension),
            'needs_video_encode' => $this->videoCopyCheck->needsEncode($filePath, $extension, $probed->isFailure() ? null : self::videoFormat($probed->getValue())),
            'starts_far_from_zero' => self::startsFarFromZero($probed->isFailure() ? null : $probed->getValue()),
        ];
        if ($probed->isFailure()) {
            return ApiResponder::ok(array_replace(self::EMPTY_MEDIAINFO, $playback));
        }

        return ApiResponder::ok([
            ...$this->mediainfoPresenter->build($probed->getValue(), $this->config->settingBool('ui.mediainfo_friendly_labels')),
            ...$playback,
        ]);
    }

    /** GET /partials/cli-viewer/{mediaFileId}?tool=...&format=... */
    public function cliViewerPartial(Request $request): Response
    {
        $mediaFileId = $request->getIntRoute('mediaFileId', 0);
        if ($mediaFileId < 1) {
            return Response::html(EmptyState::line('Invalid file ID.', Icon::ErrorAlert, error: true));
        }

        $tool = trim($request->getStringQuery('tool', 'mediainfo'));
        $format = trim($request->getStringQuery('format', 'text'));
        $pretty = ($request->getQueryParam('pretty', '1') === '1');

        if (!in_array($tool, ['mediainfo', 'mkvmerge', 'ffprobe'], true)) {
            return Response::html(EmptyState::line('Unknown tool.', Icon::ErrorAlert, error: true));
        }

        // The refusal answers 200, because htmx swaps no 4xx or 5xx answer and the viewer would
        // keep showing its loading line instead of the reason.
        $located = $this->playableFileLocator->locate($mediaFileId, 'cliViewerPartial', allowTrashedCopy: false);
        if ($located instanceof Response) {
            $payload = Json::decodeArrayOrEmpty($located->getBody());
            $error = $payload['error'] ?? [];
            $message = is_array($error) ? Cast::toString($error['message'] ?? '') : '';

            return Response::html(EmptyState::line($message, Icon::ErrorAlert, error: true));
        }

        $refusal = $tool === 'mediainfo' ? MediaFileReferences::reasonOn(HostPlatform::current(), $located) : null;
        if ($refusal !== null) {
            return Response::html(EmptyState::line('MediaInfo is not run on this file. ' . $refusal, Icon::ErrorAlert, error: true));
        }
        if (!$this->cliViewerTurn->take()) {
            return Response::html(EmptyState::line('Another file is being read. Try again in a moment.', Icon::ErrorAlert, error: true));
        }
        try {
            $execResult = $this->execCommand->run(
                $this->buildCliCommand($tool, $format, $located),
                logDebug: $tool !== 'mkvmerge' || $format !== 'json',
                timeoutSeconds: SettingsRegistry::TOOL_PAGE_TIMEOUT_SECONDS,
                maxOutputBytes: SettingsRegistry::CLI_VIEWER_MAX_BYTES,
            );
        } finally {
            $this->cliViewerTurn->release();
        }
        if ($this->execCommand->timedOut() || $this->execCommand->outputLimitReached()) {
            return Response::html(EmptyState::line('Command failed: ' . ReaderMessage::of($execResult), Icon::ErrorAlert, error: true));
        }
        $output = $this->execCommand->output();

        if ($execResult->isFailure() && trim($output) === '') {
            return Response::html(EmptyState::line('Command failed: ' . ReaderMessage::of($execResult), Icon::ErrorAlert, error: true));
        }

        if ($format === 'json' && $pretty && trim($output) !== '') {
            $decoded = Json::decodeValue($output, $jsonError);
            if ($jsonError !== null) {
                $this->logger->warning('cliViewerPartial() JSON pretty-print failed: ' . $jsonError, LogCategory::forClass(self::class));
            } else {
                $encoded = Json::encodeValue($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if ($encoded !== null) {
                    $output = $encoded;
                }
            }
        }

        $escapedOutput = ViewEscape::escape($output);
        return Response::html('<pre class="modal-code-output cli-viewer-pre">' . $escapedOutput . '</pre>');
    }

    /**
     * The answer of the XML view when the database did not answer for the file's item, title,
     * episodes, or seasons, so the view never shows a file with part of its identity left out.
     */
    private static function identityUnread(): Response
    {
        return new Response(self::IDENTITY_UNREAD, 503, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** GET /partials/internal-xml/{mediaFileId} returns raw XML for the browser to render. */
    public function internalXmlPartial(Request $request): Response
    {
        $mediaFileId = $request->getIntRoute('mediaFileId', 0);
        if ($mediaFileId < 1) {
            return new Response('Invalid file ID.', 400, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $read = $this->mediaFileRepository->findFileById($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return new Response(ReaderMessage::of($read), 503, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $fileRow = $read->getValue();
        if ($fileRow === null) {
            return new Response('File not found.', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        // Build the XML
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<media_container>' . "\n";

        // media_files
        $xml .= $this->rowToXml('media_file', $fileRow->toArray(), ['edge_hash']);

        // media_items
        $mediaItemId = $fileRow->mediaItemId;
        if ($mediaItemId > 0) {
            $itemRead = $this->mediaIdentityRepository->findMediaItemById($mediaItemId)->log($this->resultHandler, __METHOD__);
            if ($itemRead->isFailure()) {
                return self::identityUnread();
            }
            $itemRow = $itemRead->getValue();
            if ($itemRow !== null) {
                $xml .= $this->rowToXml('media_item', $itemRow);

                // media_titles
                $titleId = Cast::toInt($itemRow['media_title_id'] ?? 0);
                if ($titleId > 0) {
                    $titleRead = $this->mediaIdentityRepository->findTitleById($titleId)->log($this->resultHandler, __METHOD__);
                    if ($titleRead->isFailure()) {
                        return self::identityUnread();
                    }
                    $titleRow = $titleRead->getValue();
                    if ($titleRow !== null) {
                        $xml .= $this->rowToXml('media_title', $titleRow);
                    }
                }

                // media_entries (+ its media_volume)
                $entryIdsResult = $this->mediaIdentityRepository->findEntryIdsForItem($mediaItemId)->log($this->resultHandler, __METHOD__);
                if ($entryIdsResult->isFailure()) {
                    return self::identityUnread();
                }
                foreach ($entryIdsResult->getValue() as $entryId) {
                    $entryRead = $this->mediaIdentityRepository->findEntryById($entryId)->log($this->resultHandler, __METHOD__);
                    if ($entryRead->isFailure()) {
                        return self::identityUnread();
                    }
                    $entryRow = $entryRead->getValue();
                    if ($entryRow === null) {
                        continue;
                    }
                    $xml .= $this->rowToXml('media_entry', $entryRow);

                    $volumeId = Cast::toInt($entryRow['media_volume_id'] ?? 0);
                    if ($volumeId > 0) {
                        $volumeRead = $this->mediaIdentityRepository->findVolumeById($volumeId)->log($this->resultHandler, __METHOD__);
                        if ($volumeRead->isFailure()) {
                            return self::identityUnread();
                        }
                        $volumeRow = $volumeRead->getValue();
                        if ($volumeRow !== null) {
                            $xml .= $this->rowToXml('media_volume', $volumeRow);
                        }
                    }
                }
            }
        }

        // mediamanager_files
        $mediaManagerFile = $this->mediaManagerSatelliteRepository->findFileByMediaFileId($mediaFileId);
        if ($mediaManagerFile !== null) {
            $xml .= $this->rowToXml('mediamanager_file', $mediaManagerFile->toArray());
        }

        // mediainfo_general_tracks
        $generalRow = $this->mediainfoRepository->findGeneralRowByMediaFileId($mediaFileId);
        if ($generalRow !== null) {
            $xml .= $this->rowToXml('mediainfo_general_tracks', $generalRow, ['mediainfo_hash']);
        }

        // mediainfo_video_tracks
        $videoTracks = $this->mediainfoRepository->findVideoTrackRowsByMediaFileId($mediaFileId);
        if ($videoTracks !== []) {
            $xml .= "  <mediainfo_video_tracks>\n";
            foreach ($videoTracks as $track) {
                $xml .= $this->rowToXml('track', $track, [], '    ');
            }
            $xml .= "  </mediainfo_video_tracks>\n";
        }

        // mediainfo_audio_tracks
        $audioTracks = $this->mediainfoRepository->findAudioTrackRowsByMediaFileId($mediaFileId);
        if ($audioTracks !== []) {
            $xml .= "  <mediainfo_audio_tracks>\n";
            foreach ($audioTracks as $track) {
                $xml .= $this->rowToXml('track', $track, [], '    ');
            }
            $xml .= "  </mediainfo_audio_tracks>\n";
        }

        // mediainfo_text_tracks
        $textTracks = $this->mediainfoRepository->findTextTrackRowsByMediaFileId($mediaFileId);
        if ($textTracks !== []) {
            $xml .= "  <mediainfo_text_tracks>\n";
            foreach ($textTracks as $track) {
                $xml .= $this->rowToXml('track', $track, [], '    ');
            }
            $xml .= "  </mediainfo_text_tracks>\n";
        }

        $xml .= '</media_container>' . "\n";

        return new Response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    /**
     * Converts an associative row array to an XML element string.
     *
     * Columns listed in $exclude are skipped. Null values are omitted.
     * The element is self-closing if no attributes remain.
     *
     * @param array<string, mixed> $row
     * @param string[] $exclude Column names to skip
     */
    private function rowToXml(string $tagName, array $row, array $exclude = [], string $indent = '  '): string
    {
        $attrs = '';
        foreach ($row as $key => $value) {
            if (in_array($key, $exclude, true)) {
                continue;
            }
            if ($value === null) {
                continue;
            }
            $escapedKey = $this->escapeXmlAttr($key);
            if (is_bool($value)) {
                $escapedValue = $value ? '1' : '0';
            } elseif (is_int($value) || is_float($value)) {
                $escapedValue = (string) $value;
            } else {
                $escapedValue = $this->escapeXmlAttr(Cast::toString($value));
            }
            $attrs .= ' ' . $escapedKey . '="' . $escapedValue . '"';
        }
        return $indent . '<' . $tagName . $attrs . "/>\n";
    }

    /** Escapes a string for use as an XML attribute value. */
    private function escapeXmlAttr(string $value): string
    {
        // XML attributes require XML entities, including &apos; for an apostrophe.
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * Builds the CLI command string for a given tool, format, and file path.
     *
     * $tool arrives from the query string and has already been checked against the
     * allowlist by the caller; it is matched here against the enum rather than trusted,
     * so an unrecognized value can only reach the `default` arm.
     */
    private function buildCliCommand(string $tool, string $format, string $filePath): CommandLine
    {
        $binary = ExternalTool::tryFrom($tool);
        $program = $binary === null ? CommandLine::create('') : $this->toolPaths->commandLine($binary);

        return match ($binary) {
            ExternalTool::MediaInfo => match ($format) {
                'json' => $program->with('--Output=JSON', $filePath),
                default => $program->with($filePath),
            },
            ExternalTool::MkvMerge => match ($format) {
                'json' => $program->with('-J', $filePath),
                default => $program->with('-i', $filePath),
            },
            ExternalTool::Ffprobe => match ($format) {
                'json' => $program->with('-v', 'quiet', '-print_format', 'json', '-show_format', '-show_streams', $filePath),
                default => $program->with('-v', 'quiet', '-show_format', '-show_streams', $filePath),
            },
            // This is unreachable, because the caller allowlists $tool before calling.
            // Spelling it as a program that cannot exist keeps the `default` arm from being
            // an executable instruction. An `echo "Unknown tool"` here is a real command
            // that would run, and with no shell to run it there is nothing to echo.
            default => $program,
        };
    }
}
