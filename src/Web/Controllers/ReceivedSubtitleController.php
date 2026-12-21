<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Core\Files\ChunkStatus;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleAnalysis;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleStaging;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Templating\ViewRenderer;

/**
 * Receives verified subtitle chunks and analyzes complete files for the editor.
 *
 * Uploading them is step 2's, through {@see \App\Tasks\SubtitleApply\UploadSubtitlesPreflight}.
 */
final readonly class ReceivedSubtitleController
{
    public function __construct(
        private ReceivedSubtitleStaging $staging,
        private ReceivedSubtitleAnalysis $analysis,
        private SubtitleInventoryService $inventory,
        private LibraryPathGuard $libraryPathGuard,
        private LanguageUtils $languageUtils,
        private ViewRenderer $viewRenderer,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    public function receive(Request $request): Response
    {
        $created = $this->staging->create(
            $this->sessionId(),
            $request->getStringInput('name'),
            $request->getIntInput('size', -1),
            Cast::toIntOrNull($request->getBodyParam('mtime')),
        )->log($this->resultHandler, __METHOD__);
        if ($created->isFailure()) {
            $this->logger->notice('Received subtitle refused: ' . $created->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($created)], 400);
        }

        return Response::json(['ok' => true, 'data' => [
            'id' => $created->getValue()->id,
            'chunk_bytes' => SettingsRegistry::UPLOAD_CHUNK_BYTES,
        ]]);
    }

    public function chunk(Request $request): Response
    {
        $sessionId = $this->sessionId();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $id = $request->getStringRoute('id');
        $offset = Cast::toIntOrNull($request->getQueryParam('offset'));
        $checksum = strtolower(trim($request->getHeader('X-Upload-Checksum', '') ?? ''));
        if ($offset === null || $offset < 0 || preg_match('/^[0-9a-f]{8}$/', $checksum) !== 1) {
            $this->logger->notice('Received subtitle chunk has an invalid offset or checksum: ' . $id, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The chunk has an invalid offset or checksum.'], 400);
        }
        $input = fopen('php://input', 'rb');
        if ($input === false) {
            $this->logger->error('Received subtitle chunk body could not be opened: ' . $id, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The chunk could not be read.'], 500);
        }
        $appended = $this->staging->append($sessionId, $id, $offset, $input, $checksum, Cast::toIntOrNull($request->getHeader('Content-Length')))
            ->log($this->resultHandler, __METHOD__);
        fclose($input);
        if ($appended->isFailure()) {
            $this->logger->notice('Received subtitle chunk refused: ' . $id . ': ' . $appended->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($appended)], $appended->isFileNotFoundFailure() ? 410 : 400);
        }
        $receipt = $appended->getValue();
        $status = match ($receipt->status) {
            ChunkStatus::Accepted => 200,
            ChunkStatus::OffsetMismatch => 409,
            ChunkStatus::ChecksumMismatch => 422,
        };

        return Response::json(['ok' => $status === 200, 'data' => [
            'received' => $receipt->received,
            'complete' => $receipt->complete,
        ]], $status);
    }

    public function analyze(Request $request): Response
    {
        $id = $request->getStringRoute('id');
        $found = $this->staging->findForSession($this->sessionId(), $id)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            $this->logger->notice('Received subtitle analysis refused: ' . $id . ': ' . $found->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($found)], 404);
        }

        $videoIds = array_values(array_filter(array_map(Cast::toInt(...), (array) $request->getBodyParam('video_ids', [])), static fn(int $id): bool => $id > 0));
        $folderPath = $request->getStringInput('folder_path');
        if ($videoIds === [] && $folderPath === '') {
            $this->logger->notice('Received subtitle analysis has no video scope: ' . $id, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Choose a video or a folder.'], 400);
        }
        if ($videoIds === [] && !$this->libraryPathGuard->isInsideLibrary($folderPath)) {
            $this->logger->notice('Received subtitle analysis folder is outside the library: ' . LogText::path($folderPath), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Choose a folder inside a library.'], 400);
        }
        $inventory = $videoIds !== []
            ? $this->inventory->forVideos(array_slice($videoIds, 0, 1000))
            : $this->inventory->forFolder($folderPath, 1000);
        $inventory->log($this->resultHandler, __METHOD__);
        if ($inventory->isFailure()) {
            $this->logger->error('Received subtitle inventory failed: ' . $inventory->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The video list could not be read.'], 500);
        }
        $placed = $request->getIntInputOrNull('placed_video_id');
        $analyzed = $this->analysis->analyze($found->getValue(), $inventory->getValue(), $placed === null ? null : ($inventory->getValue()->video($placed)->videoId ?? $placed))
            ->log($this->resultHandler, __METHOD__);
        if ($analyzed->isFailure()) {
            $this->logger->notice('Received subtitle analysis failed: ' . $id . ': ' . $analyzed->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($analyzed)], 422);
        }

        $data = $analyzed->getValue();
        $textLanguage = $data['text_language'] ?? null;
        $data['text_language_name'] = $this->languageUtils->getNameFromIso2(is_string($textLanguage) ? $textLanguage : null);
        $data['row_html'] = $this->viewRenderer->render('partials/subtitle-received-row.php', ['analysis' => $data]);

        return Response::json(['ok' => true, 'data' => $data]);
    }

    public function discard(Request $request): Response
    {
        $found = $this->staging->findForSession($this->sessionId(), $request->getStringRoute('id'))->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            $this->logger->notice('Received subtitle discard found no file: ' . $request->getStringRoute('id'), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($found)], 404);
        }
        $this->staging->discard($found->getValue());

        return Response::json(['ok' => true]);
    }

    public function discardSelected(Request $request): Response
    {
        $ids = $request->getBodyParam('ids', []);
        if (!is_array($ids)) {
            $this->logger->notice('Received subtitle discard has no file list.', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Choose received subtitles to discard.'], 400);
        }
        foreach (array_slice($ids, 0, SettingsRegistry::SUBTITLE_RECEIVED_MAX_FILES) as $id) {
            if (!is_string($id)) {
                continue;
            }
            $found = $this->staging->findForSession($this->sessionId(), $id);
            if ($found->isSuccess()) {
                $this->staging->discard($found->getValue());
            }
        }

        return Response::json(['ok' => true]);
    }

    private function sessionId(): string
    {
        return session_id() ?: '';
    }
}
