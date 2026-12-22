<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCache;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCueReader;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextState;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use App\Realtime\Mercure\MercureTopics;
use App\Streaming\MpegTsPesUnwrapper;
use App\Tasks\Staging\StagedOutputRepository;
use App\Web\Http\ApiResponder;
use App\Web\Http\OpenedFile;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Http\ToolStream;
use App\Web\Services\Files\PlayableFileLocator;
use App\Web\Services\Files\PlaybackSource;
use App\Web\Services\Files\PlaybackSubjects;
use App\Web\Services\Files\SubtitleVttConverter;

final class FileSubtitleController
{
    /** The subtitle formats the player reads as a separate file, which a staged row may hold beside its video. */
    private const array SUBTITLE_FILE_EXTENSIONS = ['srt', 'ass', 'ssa', 'vtt'];

    public function __construct(
        private readonly MediaFileRepository       $mediaFileRepository,
        private readonly LoggerInterface            $logger,
        private readonly SubtitleVttConverter      $subtitleVttConverter,
        private readonly SubtitleTextNormalizer    $subtitleTextNormalizer,
        private readonly LanguageUtils             $langUtils,
        private readonly PlayableFileLocator      $playableFileLocator,
        private readonly PlaybackSubjects         $subjects,
        private readonly StagedOutputRepository   $stagedOutputs,
        private readonly ToolPathResolver $toolPaths,
        private readonly EmbeddedTextCache $embeddedTextCache,
        private readonly EmbeddedTextCueReader $embeddedTextCueReader,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * GET /ui/subtitles/cues?media_file_id=N&unique_id=U, or `stream_order=S` for a track
     * with no UID.
     *
     * Answers for an embedded track without waiting on the video. `state` is `pending` while
     * the tracks are extracted, with a 202 status, and the end is published on `topic`. It is
     * `failed` with a `reason`, or `ready` with the track and its cues as {@see Cue} fields.
     * A PGS track's cues carry timing and empty text, and a track the cache cannot read has none.
     */
    public function cues(Request $request): Response
    {
        $mediaFileId = $request->getIntQuery('media_file_id', 0);
        $uniqueId = trim($request->getStringQuery('unique_id', ''));
        $streamOrder = $request->getIntQueryOrNull('stream_order');
        if ($mediaFileId < 1 || ($uniqueId === '' && ($streamOrder === null || $streamOrder < 0))) {
            $this->logger->notice('cues invalid request media_file_id=' . $mediaFileId . ' unique_id=' . $uniqueId . ' stream_order=' . ($streamOrder ?? 'none'), LogCategory::forClass(self::class));
            return ApiResponder::error('A media_file_id and a unique_id or stream_order are required', 400, 'validation_error');
        }

        $located = $this->playableFileLocator->locate($mediaFileId, 'subtitleCues');
        if ($located instanceof Response) {
            return $located;
        }

        $lookup = $this->embeddedTextCache->lookup($mediaFileId, $located);
        $topic = MercureTopics::embeddedText($mediaFileId);
        if ($lookup->state === EmbeddedTextState::Pending) {
            return ApiResponder::ok(['state' => 'pending', 'topic' => $topic], 202);
        }
        if ($lookup->manifest === null) {
            return ApiResponder::ok(['state' => 'failed', 'reason' => $lookup->reason, 'topic' => $topic]);
        }

        $track = $lookup->manifest->findTrack($uniqueId !== '' ? $uniqueId : null, $streamOrder);
        if ($track === null) {
            $this->logger->notice('cues no such track media_file_id=' . $mediaFileId . ' unique_id=' . $uniqueId . ' stream_order=' . ($streamOrder ?? 'none'), LogCategory::forClass(self::class));
            return ApiResponder::error('The video has no such subtitle track', 404, 'not_found');
        }

        $trackData = [
            'stream_order' => $track->streamOrder,
            'unique_id'    => $track->uniqueId,
            'codec'        => $track->codec,
            'kind'         => $track->kind->value,
            'format'       => $track->format,
        ];
        if ($track->kind === EmbeddedTextTrackKind::Unsupported) {
            return ApiResponder::ok(['state' => 'ready', 'topic' => $topic, 'track' => $trackData, 'cues' => []]);
        }

        $cues = $this->embeddedTextCueReader->read($track, $this->embeddedTextCache->trackPath($lookup->manifest, $track));
        if ($cues->isFailure()) {
            $this->logger->error('cues unreadable media_file_id=' . $mediaFileId . ' stream_order=' . $track->streamOrder . ': ' . $cues->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error('The subtitle track cannot be read', 500, 'server_error');
        }

        $rows = array_map(static fn(Cue $cue): array => [
            'index'             => $cue->index,
            'start_ms'          => $cue->startMs,
            'end_ms'            => $cue->endMs,
            'text'              => $cue->text,
            'markup'            => $cue->markup,
            'italic'            => $cue->italic,
            'sound_description' => $cue->soundDescription,
            'lyrics'            => $cue->lyrics,
        ], $cues->getValue()->cues);

        return ApiResponder::ok(['state' => 'ready', 'topic' => $topic, 'track' => $trackData, 'cues' => $rows]);
    }

    /** GET /ui/files/{mediaFileId}/subtitles */
    public function subtitles(Request $request): Response
    {
        $mediaFileId = $request->getIntRoute('mediaFileId', 0);
        if ($mediaFileId < 1) {
            $this->logger->notice('subtitles invalid media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return ApiResponder::error('Invalid media_file_id', 400, 'validation_error');
        }

        $read = $this->mediaFileRepository->findFileById($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($read), 503, 'db_error');
        }
        $file = $read->getValue();
        if ($file === null || $file->deletedAt !== null) {
            $this->logger->notice('subtitles file not found media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return ApiResponder::error('File not found', 404, 'not_found');
        }


        $filePath = $file->filePath;
        if ($filePath === '') {
            return ApiResponder::ok(['subtitles' => []]);
        }

        $siblings = $this->mediaFileRepository->findSubtitleSiblings($filePath);
        $result = [];
        foreach ($siblings as $sibling) {
            $label = $this->buildSubtitleLabel($sibling['filename'], $sibling['file_extension']);
            $result[] = [
                'media_file_id' => $sibling['id'],
                'filename'      => $sibling['filename'],
                'ext'           => $sibling['file_extension'],
                'label'         => $label,
            ];
        }

        return ApiResponder::ok(['subtitles' => $result]);
    }

    /** GET /ui/files/{mediaFileId}/subtitle-vtt */
    public function subtitleVtt(Request $request): Response
    {
        $mediaFileId = $request->getIntRoute('mediaFileId', 0);
        if ($mediaFileId < 1) {
            $this->logger->notice('subtitleVtt invalid media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return ApiResponder::error('Invalid media_file_id', 400, 'validation_error');
        }

        $read = $this->mediaFileRepository->findFileById($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($read), 503, 'db_error');
        }
        $file = $read->getValue();
        if ($file === null || $file->deletedAt !== null) {
            $this->logger->notice('subtitleVtt file not found media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return ApiResponder::error('File not found', 404, 'not_found');
        }

        // The locator holds the library-scope rule, so a row whose path sits outside every
        // library is refused here as it is for streaming and embedded extraction.
        $located = $this->playableFileLocator->locate($mediaFileId, 'subtitleVtt', allowTrashedCopy: false);
        if ($located instanceof Response) {
            return $located;
        }
        $filePath = $located;

        $ext = strtolower(ltrim($file->fileExtension !== '' ? $file->fileExtension : TempDirectoryNames::extensionOf($filePath), '.'));

        return $this->vttResponse($filePath, $ext);
    }

    /**
     * GET /ui/staged/{id}/outputs/{index}/subtitles
     *
     * The subtitle outputs a staged row holds beside its video output, which the Staged Files
     * player offers in its Subs menu as the Media page's player offers a library file's
     * subtitle files. A subtitle belongs to the video whose final name it starts with, as a
     * library's subtitle file belongs to the video beside it, so each part of a split offers
     * the subtitle cut for that part and not another part's.
     */
    public function stagedSubtitles(Request $request): Response
    {
        $stagedId = $request->getIntRoute('id', 0);
        $index = $request->getIntRoute('index', -1);
        $found = $stagedId > 0 && $index >= 0 ? $this->stagedOutputs->find($stagedId)->log($this->resultHandler, __METHOD__) : null;
        if ($found !== null && $found->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($found), 503, 'db_error');
        }
        $row = $found?->getValue();
        $video = $row?->files[$index] ?? null;
        if ($row === null || $video === null || !$video->role->holdsTemp() || self::isSubtitleFile($video->finalPath)) {
            return ApiResponder::ok(['subtitles' => []]);
        }

        $stem = strtolower(pathinfo($video->finalPath, PATHINFO_FILENAME)) . '.';
        $folder = strtolower(dirname($video->finalPath));
        $result = [];
        foreach ($row->files as $sibling => $file) {
            $name = basename($file->finalPath);
            if ($sibling === $index || !$file->role->holdsTemp() || !self::isSubtitleFile($name)
                || strtolower(dirname($file->finalPath)) !== $folder || !str_starts_with(strtolower($name), $stem)) {
                continue;
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $base = '/ui/staged/' . $stagedId . '/outputs/' . $sibling;
            $result[] = [
                'filename' => $name,
                'ext'      => $ext,
                'label'    => $this->buildSubtitleLabel($name, $ext),
                'vtt_url'  => $base . '/subtitle-vtt',
                'raw_url'  => $base . '/serve',
            ];
        }

        return ApiResponder::ok(['subtitles' => $result]);
    }

    /**
     * GET /ui/staged/{id}/outputs/{index}/subtitle-vtt
     *
     * A staged subtitle output as WebVTT for the player, found as the staged serve route finds
     * it. An output that is not a subtitle file is not sent, because the conversion reads the
     * whole file.
     */
    public function stagedSubtitleVtt(Request $request): Response
    {
        $subject = $this->subjects->resolve($request, PlaybackSource::StagedOutput, 'stagedSubtitleVtt');
        if ($subject instanceof Response) {
            return $subject;
        }
        if (!self::isSubtitleFile($subject->path)) {
            $this->logger->notice('stagedSubtitleVtt refused an output that is no subtitle file: ' . LogText::path($subject->path), LogCategory::forClass(self::class));

            return ApiResponder::error('This staged output is not a subtitle file.', 404, 'not_found');
        }

        return $this->vttResponse($subject->path, strtolower(TempDirectoryNames::extensionOf($subject->path)));
    }

    private static function isSubtitleFile(string $path): bool
    {
        return in_array(strtolower(TempDirectoryNames::extensionOf($path)), self::SUBTITLE_FILE_EXTENSIONS, true);
    }

    /** A subtitle file the caller has checked, read once and sent as WebVTT. */
    private function vttResponse(string $filePath, string $ext): Response
    {
        $raw = OpenedFile::contentsOf(WindowsLongPath::forPhp($filePath), true, SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES + 1);
        if ($raw === false) {
            $this->logger->notice('subtitleVtt cannot read ' . LogText::path($filePath) . ' as the file it checked', LogCategory::forClass(self::class));

            return ApiResponder::error('The subtitle file changed or cannot be read, so it was not sent.', 404, 'not_found');
        }
        if (strlen($raw) > SettingsRegistry::SUBTITLE_PREVIEW_MAX_FILE_BYTES) {
            return ApiResponder::error('The subtitle file is larger than 16 MB, which the player does not read.', 413, 'too_large');
        }
        $raw = $this->subtitleTextNormalizer->normalize($raw, basename($filePath));

        $vtt = match ($ext) {
            'vtt' => $raw,
            'srt' => $this->subtitleVttConverter->srtToVtt($raw),
            'ass' => $this->subtitleVttConverter->assToVtt($raw),
            default => "WEBVTT\n\n" . $raw,
        };

        return new Response($vtt, 200, [
            'Content-Type'  => 'text/vtt; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * GET /ui/files/{mediaFileId}/embedded-subtitle?track=N&format=vtt|srt|ass|sup|pes|mks, and the
     * same under /ui/staged/{id}/outputs/{index} and /ui/trash-copies/{id}
     *
     * `srt` is the text a subtitle track a run wrote holds, which the task monitor and Staged
     * Files show in the text preview.
     *
     * `sup`, `pes`, and `mks` copy a bitmap track's packets unchanged. `sup` is for PGS alone,
     * because FFmpeg's sup muxer refuses every other codec. `pes` is for DVB, which libbitsub reads
     * only from MPEG PES packets: FFmpeg copies the track into MPEG-TS with no mux delay, because
     * the delay would move every cue 1.4 s later, and {@see MpegTsPesUnwrapper} sends the PES
     * packets the transport packets carry. `mks` puts VobSub or any other bitmap codec in a
     * Matroska file that the browser renderer reads.
     *
     * A library file's trashed copy is included: the preview modal offers the same track list
     * for a trashed file as for a live one, so refusing it left every one of those tracks
     * pointing at a 404. A staged output and a trash copy are found as their serve routes find
     * them, which {@see PlaybackSubjects} does.
     */
    public function embeddedSubtitle(Request $request, PlaybackSource $source = PlaybackSource::LibraryFile): Response
    {
        $subject = $this->subjects->resolve($request, $source, 'embeddedSubtitle');
        if ($subject instanceof Response) {
            return $subject;
        }
        $realFilePath = $subject->path;
        $trackIndex = max(0, $request->getIntQuery('track', 0));

        $format = strtolower($request->getStringQuery('format', 'vtt'));
        $format = in_array($format, ['vtt', 'srt', 'ass', 'sup', 'pes', 'mks'], true) ? $format : 'vtt';
        $isBitmap = $format === 'sup' || $format === 'pes' || $format === 'mks';
        $asPes = $format === 'pes';

        $outputFormat = match ($format) {
            'ass' => 'ass',
            'srt' => 'srt',
            'sup' => 'sup',
            'pes' => 'mpegts',
            'mks' => 'matroska',
            default => 'webvtt',
        };
        $contentType = match (true) {
            $format === 'ass' => 'text/x-ssa; charset=UTF-8',
            $format === 'srt' => 'application/x-subrip; charset=UTF-8',
            $isBitmap => 'application/octet-stream',
            default => 'text/vtt; charset=UTF-8',
        };

        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-nostdin')
            ->with('-i', WindowsLongPath::forToolArgument($realFilePath))
            ->with('-map', '0:s:' . $trackIndex)
            ->withWhen($isBitmap, '-c:s', 'copy')
            ->withWhen($asPes, '-muxdelay', '0', '-muxpreload', '0')
            // ffmpeg ends at the size itself, because on Windows it writes ahead of a browser that reads slowly.
            ->with('-fs', (string) SettingsRegistry::EMBEDDED_SUBTITLE_STREAM_MAX_BYTES)
            ->with('-f', $outputFormat, 'pipe:1');

        $this->logger->debug('embeddedSubtitle() ffmpeg cmd subject=' . $subject->key . ' track=' . $trackIndex . ' format=' . $outputFormat, LogCategory::forClass(self::class));

        return Response::withStream(
            static function () use ($command, $asPes): void {
                $unwrapper = $asPes ? new MpegTsPesUnwrapper() : null;
                ToolStream::send(
                    $command,
                    SettingsRegistry::EMBEDDED_SUBTITLE_STREAM_MAX_BYTES,
                    $unwrapper === null ? null : $unwrapper->push(...),
                );
            },
            ['Content-Type' => $contentType, 'Cache-Control' => 'no-store'],
        );
    }

    /** Builds a human-readable label for a subtitle file from its filename. */
    private function buildSubtitleLabel(string $filename, string $ext): string
    {
        $base = pathinfo($filename, PATHINFO_FILENAME);
        $forced = false;
        if (stripos($base, '.forced') !== false || stripos($base, '_forced') !== false) {
            $forced = true;
            $base = preg_replace('/[._]forced/i', '', $base) ?? $base;
        }

        $parts = explode('.', $base);
        $lang = '';
        if (count($parts) > 1) {
            $last = strtolower(end($parts));
            if (preg_match('/^[a-z]{2,3}$/', $last)) {
                $lang = $last;
            }
        }

        if ($lang !== '') {
            $label = $this->langUtils->getNameFromIso2($lang) ?? strtoupper($lang);
        } else {
            $label = $base;
        }

        if ($forced) {
            $label .= ' [Forced]';
        }

        return $label . ' [' . strtoupper($ext) . ']';
    }
}
