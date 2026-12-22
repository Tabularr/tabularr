<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaInfo\Database\MediaInfoRepository;
use App\Tasks\Execution\History\TrashCompanionLocator;
use App\Tasks\Staging\StagedOutputLocator;
use App\Web\Http\ApiResponder;
use App\Web\Http\ContentDisposition;
use App\Web\Http\MimeTypes;
use App\Web\Http\PlayedFile;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\Files\DownloadFileLocator;
use App\Web\Services\Files\PlayableFileLocator;

final class FileServeController
{
    public function __construct(
        private readonly MediaFileRepository $mediaFileRepository,
        private readonly PlayableFileLocator $playableFileLocator,
        private readonly ResultHandler       $resultHandler,
        private readonly LoggerInterface      $logger,
        private readonly MediaInfoRepository $mediainfoRepository,
        private readonly StagedOutputLocator $stagedOutputs,
        private readonly TrashCompanionLocator $trashCompanions,
        private readonly DownloadFileLocator $downloadFiles,
        private readonly PlayedFile          $playedFile,
    ) {}

    /**
     * GET /ui/files/{mediaFileId}/download
     *
     * Offers a library file to save, whole or the one range `Range` names, so a browser can
     * resume a large file. {@see DownloadFileLocator} holds it to the folders Upload reaches.
     * The web server streams the bytes, so a file of any size costs PHP no memory. HEAD asks
     * whether a download would start, and starts none.
     */
    public function download(Request $request): Response
    {
        $located = $this->downloadFiles->locate($request->getIntRoute('mediaFileId', 0));
        if ($located instanceof Response) {
            return $located;
        }

        $served = Response::serveFile($located['path'], 'application/octet-stream', 0, $request->getHeader('range'), resolved: true)
            ->withHeader('Content-Disposition', ContentDisposition::attachment($located['name']))
            ->withHeader('Cache-Control', 'no-store');
        if ($request->isMethod('HEAD')) {
            return new Response('', $served->getStatusCode(), $served->getHeaders());
        }
        $this->logger->info('Download of ' . LogText::path($located['path']) . ' started.', LogCategory::forClass(self::class));

        return $served;
    }

    /**
     * GET /ui/staged/{id}/outputs/{index}/serve
     *
     * Serves a staged output for Play, found by its row id and its index in that row. The
     * path comes from the row, never from the request.
     */
    public function serveStagedOutput(Request $request): Response
    {
        $stagedId = $request->getIntRoute('id', 0);
        $index = $request->getIntRoute('index', -1);
        $path = $stagedId > 0 && $index >= 0 ? $this->stagedOutputs->playablePath($stagedId, $index) : null;
        if ($path === false) {
            $this->logger->warning('serveStagedOutput found the drive not answering staged_id=' . $stagedId . ' index=' . $index, LogCategory::forClass(self::class));
            return ApiResponder::error('The drive that holds this staged output is not answering.', 503, 'unavailable');
        }
        if ($path === null) {
            $this->logger->notice('serveStagedOutput not found staged_id=' . $stagedId . ' index=' . $index, LogCategory::forClass(self::class));
            return ApiResponder::error('This staged output is no longer waiting.', 404, 'not_found');
        }

        // The locator answers the output's real path, so a link swapped in since is refused.
        $response = $this->playedFile->serve($request, $path, MimeTypes::forExtension(strtolower((string) TempDirectoryNames::extensionOf($path))));
        if ($request->isMethod('HEAD')) {
            return new Response('', $response->getStatusCode(), $response->getHeaders());
        }

        return $response;
    }

    /**
     * GET /ui/files/{mediaFileId}/serve
     *
     * Streams the raw file to the browser with the appropriate Content-Type.
     * Supports HTTP Range requests (for video seeking).
     * Text previews are capped at 512 KB except ASS subtitles used by the player.
     * Security: path must be under a configured, active library path.
     */
    public function serve(Request $request): Response
    {
        $mediaFileId = $request->getIntRoute('mediaFileId', 0);
        if ($mediaFileId < 1) {
            $this->logger->notice('serve invalid media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return ApiResponder::error('Invalid media_file_id', 400, 'validation_error');
        }

        $read = $this->mediaFileRepository->findFileById($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($read), 503, 'db_error');
        }
        $file = $read->getValue();
        // A player goes on with the file it opened after a task replaced it, from the copy in the trash.
        $plays = $request->getStringQuery(PlayedFile::QUERY) === '1';
        if ($file === null || ($file->deletedAt !== null && !$plays)) {
            $this->logger->notice('serve file not found media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return ApiResponder::error('File not found', 404, 'not_found');
        }

        $located = $this->playableFileLocator->locateFile($file, 'serve', allowTrashedCopy: $plays);
        if ($located instanceof Response) {
            return $located;
        }
        $filePath = $located;

        $ext = strtolower(ltrim($file->fileExtension !== '' ? $file->fileExtension : (string) TempDirectoryNames::extensionOf($filePath), '.'));
        $contentType = MimeTypes::forExtension($ext);
        $isVideo = str_starts_with($contentType, 'video/');
        $isText = str_starts_with($contentType, 'text/') || $contentType === 'application/json';
        $previewLimit = $isText && $ext !== 'ass' ? 524288 : 0;

        $requestMethod = $request->getMethod();
        $userAgent = trim((string) $request->getHeader('user-agent', ''));

        $audioCodec = 'unknown';
        $audioTrackCount = 0;
        $miResult = $this->mediainfoRepository->findRecordByMediaFileId($mediaFileId)
            ->log($this->resultHandler, __METHOD__);
        if ($miResult->isSuccess()) {
            $miRecord = $miResult->getValue();
            if ($miRecord !== null) {
                $tracks = $miRecord->audioTracks;
                $audioTrackCount = count($tracks);
                if (isset($tracks[0])) {
                    $audioCodec = (string) ($tracks[0]->format ?? 'unknown');
                }
            }
        }

        if (strlen($userAgent) > 120) {
            $userAgent = substr($userAgent, 0, 120) . '...';
        }

        $this->logger->debug('serve() request media_file_id=' . $mediaFileId
            . ' method=' . $requestMethod . ' ext=' . $ext . ' type=' . $contentType
            . ' audio_codec=' . $audioCodec . ' video=' . ($isVideo ? 'y' : 'n'), LogCategory::forClass(self::class));

        $response = $this->playedFile->serve($request, $filePath, $contentType, $previewLimit);

        if ($request->isMethod('HEAD')) {
            return new Response('', $response->getStatusCode(), $response->getHeaders());
        }

        return $response;
    }

    /**
     * GET /ui/files/{mediaFileId}/trashed-serve
     *
     * Streams the trashed copy of a superseded version, addressed by its `media_files.id`
     * rather than by a filename.
     *
     * The path comes from the row's recorded `trashed_path`, so it keeps working after the
     * `trash_dir` setting is re-pointed and cannot pick the wrong file when two titles
     * trashed a same-named one. Nothing path-like is accepted from the request, so there is
     * no traversal surface to defend. The only reachable files are ones the app recorded, or,
     * for a legacy row, ones found inside the configured trash tree.
     */
    public function serveTrashedVersion(Request $request): Response
    {
        $mediaFileId = $request->getIntRoute('mediaFileId', 0);
        if ($mediaFileId < 1) {
            $this->logger->notice('serveTrashedVersion invalid media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return ApiResponder::error('Invalid media_file_id', 400, 'validation_error');
        }

        $read = $this->mediaFileRepository->findFileById($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($read), 503, 'db_error');
        }
        $file = $read->getValue();
        if ($file === null || $file->deletedAt === null) {
            $this->logger->notice('serveTrashedVersion not a trashed version media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return ApiResponder::error('No trashed copy for this file', 404, 'not_found');
        }

        // The locator asks a share from a child, so a silent one is refused at once, and it
        // refuses a trashed copy that is a link to a file outside every library.
        $located = $this->playableFileLocator->locateFile($file, 'serveTrashedVersion');
        if ($located instanceof Response) {
            return $located;
        }

        $ext = strtolower(ltrim($file->fileExtension !== '' ? $file->fileExtension : TrashDirectoryNames::extensionOf($located), '.'));
        $contentType = MimeTypes::forExtension($ext);
        $isText = str_starts_with($contentType, 'text/') || $contentType === 'application/json';
        $previewLimit = $isText && $ext !== 'ass' ? 524288 : 0;

        $this->logger->debug('serveTrashedVersion media_file_id=' . $mediaFileId . ' ext=' . $ext, LogCategory::forClass(self::class));

        $response = $this->playedFile->serve($request, $located, $contentType, $previewLimit);

        if ($request->isMethod('HEAD')) {
            return new Response('', $response->getStatusCode(), $response->getHeaders());
        }

        return $response;
    }

    /**
     * GET /ui/trash-copies/{id}/serve
     *
     * Streams a backup copy a task run kept in the trash, an extracted subtitle or a cleaned
     * sidecar, whose subject has no `media_files` row of its own. It is addressed by its
     * `task_trash_copies` id, so the request carries no filename or path.
     * {@see TrashCompanionLocator} says why that leaves nothing to traverse.
     */
    public function serveTrashCompanion(Request $request): Response
    {
        $copyId = $request->getIntRoute('id', 0);
        $located = $this->trashCompanions->path($copyId)->log($this->resultHandler, __METHOD__);
        if ($located->isFileSystemFailure()) {
            return ApiResponder::error('The drive that holds the trashed copy is not answering', 503, 'unavailable');
        }
        if ($located->isFailure()) {
            return ApiResponder::error('Unable to read the trash record', 500, 'db_error');
        }
        $path = $located->getValue();
        if ($path === '') {
            $this->logger->notice('Trash companion unavailable copy_id=' . $copyId, LogCategory::forClass(self::class));
            return ApiResponder::error('The trashed copy is no longer available', 404, 'not_found');
        }

        // The type comes from the name without its `.trashed` suffix, so a cleaned subtitle
        // is served as text with the preview limit rather than as an unknown binary.
        $ext = TrashDirectoryNames::extensionOf($path);
        $contentType = MimeTypes::forExtension($ext);
        $isText = str_starts_with($contentType, 'text/') || $contentType === 'application/json';
        $previewLimit = $isText && $ext !== 'ass' ? 524288 : 0;
        $this->logger->debug('serveTrashCompanion() path=' . LogText::path($path) . ' type=' . $contentType, LogCategory::forClass(self::class));

        // The locator answers the copy's real path, so a link swapped in since is refused.
        $response = $this->playedFile->serve($request, $path, $contentType, $previewLimit);
        if ($request->isMethod('HEAD')) {
            return new Response('', $response->getStatusCode(), $response->getHeaders());
        }

        return $response;
    }
}
