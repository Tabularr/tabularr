<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleStaging;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Http\ApiResponder;
use App\Web\Http\OpenedFile;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\SubtitlePreviewPresenter;
use App\Web\Services\Subtitles\LocatedSubtitleSource;
use App\Web\Services\Subtitles\ReceivedSubtitlePreviewFactory;
use App\Web\Services\Subtitles\SubtitlePreviewContent;
use App\Web\Services\Subtitles\SubtitlePreviewReader;
use App\Web\Services\Subtitles\SubtitlePreviewState;
use App\Web\Services\Subtitles\SubtitleSourceFile;
use App\Web\Services\Subtitles\SubtitleSourceLocator;
use App\Web\Templating\ViewRenderer;

/**
 * The preview column of Edit Subtitles: one source's player, coverage and cue table.
 *
 * Every route names its source by {@see
 * \App\MediaProcessing\Subtitles\Inventory\SubtitleSource::key()} in `source`, and {@see
 * SubtitleSourceLocator} finds it in its video's inventory before anything is read. See
 * docs/SUBTITLE_MANAGER.md "The preview contract".
 */
final class SubtitlePreviewController
{
    public function __construct(
        private readonly SubtitleSourceLocator $locator,
        private readonly SubtitlePreviewReader $reader,
        private readonly SubtitlePreviewPresenter $presenter,
        private readonly SubtitleTextNormalizer $normalizer,
        private readonly ReceivedSubtitleStaging $receivedStaging,
        private readonly SubtitleInventoryService $inventory,
        private readonly CueListLoader $cueLoader,
        private readonly ReceivedSubtitlePreviewFactory $receivedPreviewFactory,
        private readonly ViewRenderer $viewRenderer,
        private readonly MercureSettings $mercureSettings,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * GET /partials/subtitles/preview?source=KEY, with `collapsed=1` to render the rail and
     * `layout=split` for the details and player beside the cues, as a preview inside a list.
     *
     * A pending embedded track renders its subscribe URL, and the column asks again when the
     * extraction's end is published.
     */
    public function preview(Request $request): Response
    {
        $key = $request->getStringQuery('source', '');
        if (str_starts_with($key, 'received:')) {
            return $this->receivedPreview($request, $key);
        }
        $collapsed = $request->getStringQuery('collapsed', '') === '1';
        $split = $request->getStringQuery('layout', '') === 'split';
        $located = $this->locator->locate($key)->log($this->resultHandler, __METHOD__);
        if ($located->isFailure()) {
            return Response::html($this->viewRenderer->render('partials/subtitle-preview.php', [
                'preview'    => null,
                'sourceKey'  => $key,
                'collapsed'  => $collapsed,
                'split'      => $split,
                'mercureUrl' => '',
            ]));
        }

        $source = $located->getValue();
        $content = $this->reader->read($source);

        return Response::html($this->viewRenderer->render('partials/subtitle-preview.php', [
            'preview'    => $this->presenter->present($source, $content),
            'sourceKey'  => $key,
            'collapsed'  => $collapsed,
            'split'      => $split,
            'mercureUrl' => $content->state === SubtitlePreviewState::Pending
                ? $this->mercureSettings->subscribeUrl([MercureTopics::embeddedText($source->source->videoId)])
                : '',
        ]));
    }

    /** GET /partials/subtitles/preview/raw?source=KEY: the source's text in a viewer. */
    public function raw(Request $request): Response
    {
        $key = $request->getStringQuery('source', '');
        $file = str_starts_with($key, 'received:') ? $this->receivedFile($key) : $this->file($key);
        $text = null;
        $truncated = false;
        if ($file instanceof SubtitleSourceFile && !$file->isImage) {
            $read = OpenedFile::contentsOf(WindowsLongPath::forPhp($file->path), $file->resolved, SettingsRegistry::SUBTITLE_PREVIEW_RAW_LIMIT_BYTES + 1);
            $truncated = $read !== false && strlen($read) > SettingsRegistry::SUBTITLE_PREVIEW_RAW_LIMIT_BYTES;
            $text = $read === false ? null : $this->normalizer->normalize($read, basename($file->path));
        }

        if ($truncated && $text !== null) {
            $cut = substr($text, 0, SettingsRegistry::SUBTITLE_PREVIEW_RAW_LIMIT_BYTES);
            $lastBreak = strrpos($cut, "\n");
            $text = $lastBreak === false ? $cut : substr($cut, 0, $lastBreak);
        }

        return Response::html($this->viewRenderer->render('partials/subtitle-preview-raw.php', [
            'text'      => $text,
            'truncated' => $truncated,
        ]));
    }

    /**
     * GET /ui/subtitles/source-file?source=KEY, with `download=1` for the file as it is on
     * disk. Without it a text source is served as UTF-8 for the player, and a PGS stream as
     * its bytes. An external file that is a link to a file outside every library is refused
     * with the locator's 403, and every read comes from the one handle that was checked.
     */
    public function sourceFile(Request $request): Response
    {
        $key = $request->getStringQuery('source', '');
        if (str_starts_with($key, 'received:')) {
            return $this->receivedSourceFile($request, $key);
        }
        $located = $this->locator->locate($key)->log($this->resultHandler, __METHOD__);
        $file = $located->isSuccess() ? $this->reader->file($located->getValue()) : null;
        if ($file instanceof Response) {
            return $file;
        }
        if ($file === null) {
            $this->logger->notice('sourceFile has no file for source=' . $key, LogCategory::forClass(self::class));

            return ApiResponder::error('The subtitle has no file to serve', 404, 'not_found');
        }

        if ($request->getStringQuery('download', '') === '1') {
            return Response::serveFile($file->path, 'application/octet-stream', resolved: $file->resolved)
                ->withHeader('Content-Disposition', self::attachment($this->downloadName($located->getValue(), $file)))
                ->withHeader('Cache-Control', 'no-store');
        }
        if ($file->isImage) {
            return Response::serveFile($file->path, 'application/octet-stream', resolved: $file->resolved)->withHeader('Cache-Control', 'no-store');
        }

        $text = OpenedFile::contentsOf(WindowsLongPath::forPhp($file->path), $file->resolved, SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES + 1);
        if ($text !== false && strlen($text) > SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES) {
            return ApiResponder::error('The subtitle file is larger than 16 MB, which the player does not read.', 413, 'too_large');
        }
        if ($text === false) {
            $this->logger->error('sourceFile cannot read ' . LogText::path($file->path), LogCategory::forClass(self::class));

            return ApiResponder::error('The subtitle file cannot be read', 500, 'server_error');
        }

        return new Response($this->normalizer->normalize($text), 200, [
            'Content-Type'  => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** The staged file's cues and video before any file is installed beside the video. */
    private function receivedPreview(Request $request, string $key): Response
    {
        $found = $this->receivedStaging->findForSession(session_id() ?: '', substr($key, strlen('received:')))->log($this->resultHandler, __METHOD__);
        $videoId = $request->getIntQuery('video_id');
        $inventory = $videoId > 0 ? $this->inventory->forVideos([$videoId])->log($this->resultHandler, __METHOD__) : null;
        $video = $inventory?->isSuccess() ? ($inventory->getValue()->videos[0] ?? null) : null;
        $file = $found->isSuccess() && $this->receivedStaging->isComplete($found->getValue()) ? $found->getValue() : null;
        if ($file === null || $video === null) {
            return Response::html($this->viewRenderer->render('partials/subtitle-preview.php', [
                'preview' => null, 'sourceKey' => $key, 'collapsed' => false, 'mercureUrl' => '',
            ]));
        }
        $path = $this->receivedStaging->pathFor($file);
        $text = @file_get_contents($path);
        $extension = strtolower(pathinfo($file->name, PATHINFO_EXTENSION));
        $cues = $text === false ? null : $this->cueLoader->fromText($text, $extension, $file->name)->log($this->resultHandler, __METHOD__);
        $content = $cues?->isSuccess()
            ? SubtitlePreviewContent::ready($cues->getValue(), $path, null, $file->size)
            : SubtitlePreviewContent::failed('The received subtitle could not be read.');
        $preview = $this->presenter->present($this->receivedPreviewFactory->create($video, $file, $path), $content);
        $preview['fileParts'][0] = $file->name . ' (Received)';

        return Response::html($this->viewRenderer->render('partials/subtitle-preview.php', [
            'preview' => $preview, 'sourceKey' => $key, 'collapsed' => false, 'mercureUrl' => '',
        ]));
    }

    /** A received source is read only from the current browser session's staging area. */
    private function receivedFile(string $key): ?SubtitleSourceFile
    {
        $found = $this->receivedStaging->findForSession(session_id() ?: '', substr($key, strlen('received:')))->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() && $this->receivedStaging->isComplete($found->getValue())
            ? new SubtitleSourceFile($this->receivedStaging->pathFor($found->getValue()), false)
            : null;
    }

    /** Serves a received file to the player or downloads its original bytes. */
    private function receivedSourceFile(Request $request, string $key): Response
    {
        $file = $this->receivedFile($key);
        if ($file === null) {
            $this->logger->notice('The received subtitle is unavailable: ' . $key, LogCategory::forClass(self::class));

            return ApiResponder::error('The received subtitle is unavailable.', 404, 'not_found');
        }
        $found = $this->receivedStaging->findForSession(session_id() ?: '', substr($key, strlen('received:')));
        $name = $found->isSuccess() ? $found->getValue()->name : 'subtitle';
        if ($request->getStringQuery('download', '') === '1') {
            return Response::serveFile($file->path, 'application/octet-stream')
                ->withHeader('Content-Disposition', self::attachment($name))
                ->withHeader('Cache-Control', 'no-store');
        }
        $text = @file_get_contents($file->path);
        if ($text === false) {
            $this->logger->error('The received subtitle cannot be read: ' . $key, LogCategory::forClass(self::class));

            return ApiResponder::error('The received subtitle cannot be read.', 500, 'server_error');
        }

        return new Response($this->normalizer->normalize($text), 200, [
            'Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store',
        ]);
    }

    private function file(string $key): SubtitleSourceFile|Response|null
    {
        $located = $this->locator->locate($key)->log($this->resultHandler, __METHOD__);

        return $located->isSuccess() ? $this->reader->file($located->getValue()) : null;
    }

    /**
     * The name a download is saved under: the external file's own name, or the video's name
     * with the track's stream and language for an embedded track, such as `Movie.4.en.ass`.
     */
    private function downloadName(LocatedSubtitleSource $located, SubtitleSourceFile $file): string
    {
        $source = $located->source;
        if ($source->isExternal()) {
            return $source->fileName;
        }

        return implode('.', [
            pathinfo($located->video->fileName(), PATHINFO_FILENAME),
            (string) ($source->streamOrder ?? 0),
            $source->languageCode !== '' ? $source->languageCode : 'und',
            strtolower(TempDirectoryNames::extensionOf($file->path)),
        ]);
    }

    /** A Content-Disposition value that keeps a name outside ASCII, with a plain fallback. */
    private static function attachment(string $name): string
    {
        $fallback = preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $name) ?? 'subtitle';

        return 'attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($name);
    }
}
