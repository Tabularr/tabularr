<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Core\Files\DirectoryWriteAccess;
use App\Core\Files\FileExtension;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandRedactor;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaInfo\Database\MediaInfoRepository;
use App\Streaming\HlsEncodeRun;
use App\Streaming\HlsFfmpegCommandBuilder;
use App\Streaming\HlsFirstSegment;
use App\Streaming\HlsFirstSegmentState;
use App\Streaming\HlsPlaylistBuilder;
use App\Streaming\HlsProcessSupervisor;
use App\Streaming\HlsRoot;
use App\Streaming\HlsSegmentLayout;
use App\Streaming\HlsSessionManager;
use App\Streaming\HlsSessionStopper;
use App\Streaming\HlsVideoMode;
use App\Streaming\KeyframeProber;
use App\Streaming\SourceFacts;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Http\ToolStream;
use App\Web\Security\CsrfService;
use App\Web\Services\Files\PlayableFileLocator;
use App\Web\Services\Files\PlaybackSource;
use App\Web\Services\Files\PlaybackSubjects;

final class FileStreamController
{
    /** What the player says when the stream of a file holds no picture. */
    public const string NO_PICTURE = 'This file cannot be previewed, because its video could not be turned into a stream that a browser can play.';

    /**
     * The header of a segment that is the last one there is, though the playlist names more. The
     * player ends the stream after it, which watchStreamEnd() in app/player-mount does.
     */
    public const string LAST_SEGMENT_HEADER = 'X-Tabularr-Last-Segment';

    /**
     * The header of a segment that holds the newest part of the video there is, which ends well
     * before the time it was asked for, as a click past what has been copied of a file still being
     * copied finds. The player moves back to it, which watchStreamEnd() in app/player-mount does, and
     * the stream goes on, so a later click plays what has been copied by then.
     */
    public const string EARLIER_SEGMENT_HEADER = 'X-Tabularr-Earlier-Segment';

    /** How long a segment that ends near the end of the file waits for ffmpeg to say it is the last. */
    private const float END_WAIT_SECONDS = 1.0;

    /**
     * How far before the time asked for a run must have ended for its segment to be the newest
     * part there is. A restart begins a segment and a keyframe before that time, so a run of a file
     * that holds the time writes up to it, and a run that ended this far before it found no more.
     */
    private const float EARLIER_SECONDS = 30.0;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly LoggerInterface         $logger,
        private readonly ResultHandler           $resultHandler,
        private readonly MediaInfoRepository     $mediainfoRepository,
        private readonly HlsSessionManager       $hlsSessionManager,
        private readonly HlsPlaylistBuilder      $playlistBuilder,
        private readonly HlsFfmpegCommandBuilder $ffmpegCommandBuilder,
        private readonly HlsProcessSupervisor    $processSupervisor,
        private readonly KeyframeProber          $keyframeProber,
        private readonly Config                  $config,
        private readonly PlayableFileLocator     $playableFileLocator,
        private readonly PlaybackSubjects        $subjects,
        private readonly HlsSessionStopper       $stopper,
        private readonly ToolPathResolver $toolPaths,
        private readonly ToolAvailability $toolAvailability,
        private readonly DirectoryWriteAccess $directoryWriteAccess,
        private readonly HlsFirstSegment $firstSegment,
    ) {}

    /**
     * GET /ui/files/{mediaFileId}/hls/{audioTrack}/{asset}, and the same under
     * /ui/staged/{id}/outputs/{index} and /ui/trash-copies/{id}
     *
     * Lazily builds and serves a cached HLS VOD rendition for the requested audio track.
     * `$source` says which kind of file the route names, which {@see PlaybackSubjects} finds.
     */
    public function hlsAsset(Request $request, PlaybackSource $source = PlaybackSource::LibraryFile): Response
    {
        $subjectKey = $this->subjects->keyFor($request, $source);
        $audioTrackIndex = max(0, $request->getIntRoute('audioTrack', 0));
        $asset = trim($request->getStringRoute('asset'));
        $sessionId = preg_replace('/[^a-zA-Z0-9_-]/', '', $request->getStringQuery('sid', 'default'));
        $subtitleTrackIndex = $this->hlsSessionManager->parseSubtitleTrackParam($request->getQueryParam('sub', null));
        $subtitleBurnProfile = $this->hlsSessionManager->parseSubtitleBurnProfile($request->getQueryParam('burn', null));
        $videoMode = $this->hlsSessionManager->parseVideoModeParam(
            $request->getQueryParam('vcodec', null),
            $request->getQueryParam('vres', null),
        );
        if ($sessionId === null || $sessionId === '') {
            $sessionId = 'default';
        }

        if ($subjectKey instanceof Response) {
            return $subjectKey;
        }
        if ($asset === '') {
            $this->logger->notice('hlsAsset invalid_request subject=' . $subjectKey . ' asset=' . $asset, LogCategory::forClass(self::class));
            return ApiResponder::error('Invalid HLS request', 400, 'validation_error');
        }
        if (!preg_match('/^[a-zA-Z0-9._-]+$/', $asset)) {
            $this->logger->notice('hlsAsset invalid_asset_name asset=' . $asset, LogCategory::forClass(self::class));
            return ApiResponder::error('Invalid HLS asset name', 400, 'validation_error');
        }

        // Without ffmpeg an HLS request hangs rather than failing.
        //
        // An HLS session is served by a detached ffmpeg that writes segments into the
        // session directory while the player polls for them. With no ffmpeg there is no
        // process, so no segment appears and the player waits with no failed request to
        // explain why. Refusing here turns that into an answer.
        if (!$this->toolAvailability->isAvailable(ExternalTool::Ffmpeg)) {
            $message = $this->toolAvailability->unavailableMessage(ExternalTool::Ffmpeg);
            $this->logger->notice('hlsAsset refused: ' . $message, LogCategory::forClass(self::class));

            return ApiResponder::error($message, 503, 'tool_unavailable');
        }

        // Without a writable transcode directory an HLS request fails the same way it fails
        // without ffmpeg, which is that it does not fail at all. The mkdir below succeeds on
        // an unwritable parent often enough to be misleading, and where it does not the
        // player gets "Unable to create HLS cache directory", which names neither the
        // directory nor the setting. This says both, once, before the session starts.
        $transcodeDir = $this->config->getTranscodeDir();
        $notWritable = $transcodeDir === '' ? null : $this->directoryWriteAccess->notWritableDetail($transcodeDir);
        if ($notWritable !== null) {
            $message = sprintf(
                'The transcode folder cannot be written: %s%s Playback that needs converting '
                . 'cannot start. Check ownership and permissions on it, or set a different '
                . 'transcode folder in ' . NameMark::of(SettingsPath::MediaTable->value) . '.',
                $transcodeDir,
                $notWritable === '' ? '.' : '. ' . $notWritable . '.',
            );
            $this->logger->warning('hlsAsset refused: ' . $message, LogCategory::forClass(self::class));

            return ApiResponder::error($message, 503, 'directory_not_writable');
        }

        $subject = $this->subjects->resolve($request, $source, 'hlsAsset');
        if ($subject instanceof Response) {
            return $subject;
        }
        $realFilePath = $subject->path;

        $hlsDir = $this->resolveHlsDir($subject->key, $audioTrackIndex, $sessionId, $subtitleTrackIndex, $subtitleBurnProfile, $videoMode);
        $playlistPath = $hlsDir . DIRECTORY_SEPARATOR . 'playlist.m3u8';
        $lockPath = $hlsDir . DIRECTORY_SEPARATOR . '.hls.lock';

        if (!is_dir($hlsDir) && !@mkdir($hlsDir, 0775, true) && !is_dir($hlsDir)) {
            $this->logger->warning('hlsAsset mkdir_failed hls_dir=' . LogText::path($hlsDir), LogCategory::forClass(self::class));
            return ApiResponder::error('Unable to create HLS cache folder', 500, 'server_error');
        }
        if ($this->processSupervisor->isSessionCanceled($hlsDir)) {
            $this->logger->debug('hlsAsset() refused a canceled session subject=' . $subject->key
                . ' track=' . $audioTrackIndex . ' sid=' . $sessionId, LogChannel::HLS);
            return ApiResponder::error('Playback was canceled.', 409, 'hls_canceled');
        }
        @touch($hlsDir . DIRECTORY_SEPARATOR . HlsSessionManager::ALIVE_FILE);

        $this->logger->debug('hlsAsset() hit'
            . ' subject=' . $subject->key . ' track=' . $audioTrackIndex . ' sid=' . $sessionId
            . ' sub=' . ($subtitleTrackIndex ?? 'none')
            . ' burn=' . LogText::path($subtitleBurnProfile)
            . ' asset=' . $asset
            . ' playlist_exists=' . (is_file($playlistPath) ? 'y' : 'n')
            . ' lock_exists=' . (is_file($lockPath) ? 'y' : 'n'), LogChannel::HLS);

        if (!is_file($playlistPath)) {
            $skeletonWritten = $this->hlsSessionManager->prepareHlsSession(
                $subject,
                $audioTrackIndex,
                $sessionId,
                $hlsDir,
                $playlistPath,
                $lockPath,
                $subtitleTrackIndex,
                $subtitleBurnProfile,
                $videoMode,
            );
            $this->logger->debug('hlsAsset() triggered ffmpeg start subject=' . $subject->key
                . ' track=' . $audioTrackIndex . ' sub=' . ($subtitleTrackIndex ?? 'none')
                . ' burn=' . LogText::path($subtitleBurnProfile)
                . ' skeleton=' . ($skeletonWritten ? 'y' : 'n'), LogChannel::HLS);
        }

        $layout = $this->hlsSessionManager->loadSegmentLayout($hlsDir);
        $ffmpegSidecar = $hlsDir . DIRECTORY_SEPARATOR . HlsSessionManager::RUN_LIST_FILE;
        $assetPath = $hlsDir . DIRECTORY_SEPARATOR . basename($asset);
        // A session with a layout wrote its final playlist when it started.
        if ($layout === null && $asset === 'playlist.m3u8' && is_file($playlistPath)) {
            $assetPath = $this->servedPlaylist(
                $hlsDir,
                $playlistPath,
                $this->hlsSessionManager->buildHlsQuerySuffix($sessionId, $subtitleTrackIndex, $subtitleBurnProfile, $videoMode),
                $this->hlsSessionManager->savedDuration($hlsDir) ?? $subject->duration(),
            );
        }

        // How long a missing asset may be waited on below. Raised to 15s for
        // segment requests an active (just-launched) restart is about to
        // produce: answering those with a quick 503 instead froze the player
        // for good, because Shaka v5's cross-boundary reset path swallows
        // the failed request without dispatching an error or retrying.
        $segmentWaitSeconds = 2.0;

        $requestedSegIdx = preg_match('/^seg_(\d+)\.ts$/', $asset, $segMatch) === 1 ? (int) $segMatch[1] : null;
        if ($requestedSegIdx !== null && !is_file($assetPath)) {
            $assetPath = $this->lastSegmentInstead($hlsDir, $layout, $requestedSegIdx) ?? $assetPath;
        }

        if ($requestedSegIdx !== null && !is_file($assetPath)) {
            $run = $this->hlsSessionManager->lastRun($hlsDir);

            // Right after a seek the player fires several segment requests in
            // quick succession, such as segments 281, 282 and 283, and all
            // are missing, because the restarted encode has barely begun.
            // Without this guard each
            // of them killed the ffmpeg the previous request had just
            // launched, so no encode ever survived long enough to produce
            // anything (observed as an endless spinner after seeking). If a
            // restart was launched moments ago and its output range covers
            // this request, fall through to the wait loop below instead.
            $anchorPath = $hlsDir . DIRECTORY_SEPARATOR . HlsSessionManager::RESTART_FILE;
            $recentRestartStartIdx = null;
            $anchor = trim((string) @file_get_contents($anchorPath));
            if ((time() - (int) @filemtime($anchorPath)) <= 30
                && preg_match('/^idx:(\d+)/', $anchor, $anchorMatch) === 1) {
                $recentRestartStartIdx = (int) $anchorMatch[1];
            }
            $justLaunchedRestartCoversRequest = $recentRestartStartIdx !== null
                && $this->runReaches($run, $layout, $recentRestartStartIdx, $requestedSegIdx);

            if ($justLaunchedRestartCoversRequest) {
                $segmentWaitSeconds = 15.0;
                $this->logger->debug('hlsAsset() missing seg ' . $requestedSegIdx
                    . ' covered by just-launched restart at idx=' . $recentRestartStartIdx
                    . ' — waiting instead of restarting again', LogChannel::HLS);
            } elseif ($run->isOver() || $this->playlistBuilder->shouldRestartForMissingSegment($requestedSegIdx, $run->lastIndex)) {
                $sessionLock = $this->processSupervisor->acquireSessionLock($lockPath);
                if (!is_resource($sessionLock)) {
                    $segmentWaitSeconds = 15.0;
                } else {
                    try {
                        if ($this->processSupervisor->isSessionCanceled($hlsDir)) {
                            return ApiResponder::error('Playback was canceled.', 409, 'hls_canceled');
                        }
                        clearstatcache(true, $anchorPath);
                        $latestAnchor = trim((string) @file_get_contents($anchorPath));
                        $coveredByOtherRestart = $latestAnchor !== $anchor
                            && (time() - (int) @filemtime($anchorPath)) <= 30
                            && preg_match('/^idx:(\d+)/', $latestAnchor, $latestAnchorMatch) === 1
                            && $this->runReaches($this->hlsSessionManager->lastRun($hlsDir), $layout, (int) $latestAnchorMatch[1], $requestedSegIdx);
                        if (is_file($assetPath) || $coveredByOtherRestart) {
                            $segmentWaitSeconds = 15.0;
                        } else {
                            $this->logger->debug(
                                'hlsAsset() seek-restart'
                                . ' subject=' . $subject->key . ' track=' . $audioTrackIndex . ' sid=' . $sessionId
                                . ' requested_seg=' . $requestedSegIdx
                                . ' run=' . $run->firstIndex . '..' . $run->lastIndex
                                . ' reached_end=' . ($run->reachedTheEnd ? 'y' : 'n'),
                                LogChannel::HLS,
                            );

                            // The lock this request holds is read through its own handle. Windows
                            // refuses any other read of a locked file, so a pid asked for by the
                            // file's name is never known there, and the old ffmpeg would go on.
                            if ($this->processSupervisor->stopProcessFromLock($lockPath, $sessionLock)) {
                                $this->logger->debug('hlsAsset() stopped the old ffmpeg for seek-restart', LogChannel::HLS);
                                $this->hlsSessionManager->deleteUnfinishedSegment($hlsDir);
                            }

                            $source = $this->hlsSessionManager->loadSourceFacts($hlsDir);
                            $restartPoint = $this->restartPoint($layout, $run, $requestedSegIdx, $hlsDir, $realFilePath, $subtitleTrackIndex, $videoMode, $source);
                            $restartStartIdx = $restartPoint['idx'];
                            $seekTime = $restartPoint['seek'];

                            if ($layout === null) {
                                $this->deleteSegmentsFrom($hlsDir, $restartStartIdx);
                            }
                            // Only clear what is immediately in the way of this
                            // restart's own output, up to the next existing segment at
                            // or after $restartStartIdx. A gap-restart
                            // (landing before an unrelated later range from an earlier,
                            // now-superseded restart) must not sweep everything from
                            // $restartStartIdx onward: that would also delete perfectly
                            // good, already-encoded content far beyond anything this
                            // restart could possibly overlap with.
                            $existingIndexes = [];
                            foreach ((array) glob($hlsDir . DIRECTORY_SEPARATOR . 'seg_*.ts') as $existingSeg) {
                                if (preg_match('/seg_(\d+)\.ts$/', Cast::toString($existingSeg), $sm)) {
                                    $existingIndexes[] = (int) $sm[1];
                                }
                            }
                            $deletionBound = $this->playlistBuilder->findStaleSegmentDeletionBound($restartStartIdx, $existingIndexes);
                            if ($deletionBound !== null) {
                                foreach ((array) glob($hlsDir . DIRECTORY_SEPARATOR . 'seg_*.ts') as $staleSeg) {
                                    if (preg_match('/seg_(\d+)\.ts$/', Cast::toString($staleSeg), $sm)) {
                                        $idx = (int) $sm[1];
                                        if ($idx >= $restartStartIdx && $idx < $deletionBound) {
                                            @unlink(Cast::toString($staleSeg));
                                        }
                                    }
                                }
                            }

                            // The restarted ffmpeg keeps its list of segments in the same
                            // file as the run before it, whose list goes first, so the list
                            // always says what the last run wrote.
                            @unlink($ffmpegSidecar);

                            $ffmpegCmd = $this->ffmpegCommandBuilder->build(
                                $realFilePath,
                                $audioTrackIndex,
                                $hlsDir,
                                $ffmpegSidecar,
                                $subtitleTrackIndex,
                                $subtitleBurnProfile,
                                $restartStartIdx,
                                $seekTime,
                                $videoMode,
                                $layout !== null,
                                $layout?->mp4Run($restartStartIdx),
                                $this->hlsSessionManager->inputFor($realFilePath, $source),
                            );

                            $this->logger->debug('hlsAsset() seek-restart launching ffmpeg cmd=' . CommandRedactor::redact($ffmpegCmd->render()), LogChannel::HLS);

                            $this->hlsSessionManager->stampSource($hlsDir, $realFilePath);
                            $this->processSupervisor->launchDetached($ffmpegCmd, $lockPath, $sessionLock);
                            if (HostPlatform::current()->isPosix()) {
                                $newPid = $this->processSupervisor->readPidFromLock($lockPath);
                                $this->logger->debug('hlsAsset() seek-restart new ffmpeg pid=' . ($newPid ?? 'unknown'), LogChannel::HLS);
                            }

                            // Record where this restart begins so the follow-up segment
                            // requests the player fires right after seeking wait for it
                            // instead of killing it (see the guard above).
                            @file_put_contents($anchorPath, 'idx:' . $restartStartIdx . ' seek:' . number_format($seekTime, 3, '.', ''));

                            // This request's own segment is produced by the restart just
                            // launched, so it gets the long wait too.
                            $segmentWaitSeconds = 15.0;
                        }
                    } finally {
                        $this->processSupervisor->releaseSessionLock($sessionLock);
                    }
                }
            }
        }

        if (!is_file($assetPath)) {
            ignore_user_abort(false);
            $waitUntil = $this->monotonicClock->now() + $segmentWaitSeconds;
            while (!is_file($assetPath) && $this->monotonicClock->now() < $waitUntil) {
                if ($this->processSupervisor->isSessionCanceled($hlsDir)) {
                    $this->logger->debug('hlsAsset() canceled while waiting for asset ' . $asset, LogChannel::HLS);
                    return ApiResponder::error('Playback was canceled.', 409, 'hls_canceled');
                }
                if (connection_aborted()) {
                    $this->logger->debug('hlsAsset() client disconnected while waiting for asset ' . $asset, LogChannel::HLS);
                    return ApiResponder::error('Client disconnected', 499, 'aborted');
                }
                usleep(200000);
                clearstatcache(true, $assetPath);
                if ($requestedSegIdx !== null && !is_file($assetPath)) {
                    $assetPath = $this->lastSegmentInstead($hlsDir, $layout, $requestedSegIdx) ?? $assetPath;
                }
            }
        }

        // A run that began after the last picture of the video wrote sound alone, which no player can
        // open and which would end this one for good, so the player is told to ask again instead.
        if ($requestedSegIdx !== null && $layout === null && is_file($assetPath)
            && $this->hlsSessionManager->lastRun($hlsDir)->isOver() && !HlsFirstSegment::isPlayableFile($assetPath)) {
            $this->logger->debug('hlsAsset() the segment holds no picture asset=' . $asset . ' subject=' . $subject->key, LogChannel::HLS);

            return ApiResponder::error('HLS asset not ready', 503, 'hls_pending');
        }

        if (!is_file($assetPath)) {
            $this->logger->debug('hlsAsset() asset not ready after wait asset=' . $asset . ' subject=' . $subject->key, LogChannel::HLS);
            return ApiResponder::error('HLS asset not ready', 503, 'hls_pending');
        }

        $ext = strtolower(Cast::toString(FileExtension::of($assetPath)));
        $contentType = match ($ext) {
            'm3u8' => 'application/vnd.apple.mpegurl',
            'ts' => 'video/mp2t',
            default => 'application/octet-stream',
        };

        if ($request->isMethod('HEAD')) {
            return new Response('', 200, [
                'Content-Type'  => $contentType,
                'Cache-Control' => 'no-store',
            ]);
        }

        // Every segment request can start ffmpeg, so each carries the token the playlist
        // request did. It is written in as the playlist is served and never stored with it.
        $token = CsrfService::providedToken($request);
        if ($ext === 'm3u8' && $token !== '') {
            $playlist = @file_get_contents($assetPath);
            if ($playlist !== false) {
                return new Response(HlsPlaylistBuilder::withParameterOnEveryUri($playlist, CsrfService::FIELD, $token), 200, [
                    'Content-Type'  => $contentType,
                    'Cache-Control' => 'no-store',
                ]);
            }
        }

        $response = Response::serveFile($assetPath, $contentType, 0, $request->getHeader('range'));

        return match (true) {
            $requestedSegIdx === null => $response,
            $this->isLastSegment($hlsDir, $layout, $requestedSegIdx) => $response->withHeader(self::LAST_SEGMENT_HEADER, '1'),
            $this->isEarlierSegment($hlsDir, $layout, $requestedSegIdx) => $response->withHeader(self::EARLIER_SEGMENT_HEADER, '1'),
            default => $response,
        };
    }

    /**
     * Whether the segment that answers a request holds the newest part of the video there is, and
     * that part ends well before the time asked for: its run wrote it, ended by itself, and wrote
     * nothing within {@see EARLIER_SECONDS} of that time. A file still being copied gives such a
     * segment for a click past what has been copied, which {@see HlsSessionManager::lastRun()} never
     * takes for the end of the file. A run that is still at work is waited for a moment, because
     * ffmpeg ends right after the last segment of what it could read.
     */
    private function isEarlierSegment(string $hlsDir, ?HlsSegmentLayout $layout, int $requestedSegIdx): bool
    {
        if ($layout !== null) {
            return false;
        }
        $asked = $this->askedTime($hlsDir, null, $requestedSegIdx);
        $run = $this->hlsSessionManager->lastRun($hlsDir);
        $behind = static fn(HlsEncodeRun $run): bool => $run->hasSegments() && $requestedSegIdx >= $run->firstIndex
            && $requestedSegIdx <= $run->lastIndex && $run->end < $asked - self::EARLIER_SECONDS;
        if (!$behind($run)) {
            return false;
        }
        $waitUntil = $this->monotonicClock->now() + self::END_WAIT_SECONDS;
        while (!$run->isOver() && $behind($run) && $this->monotonicClock->now() < $waitUntil) {
            usleep(50000);
            $run = $this->hlsSessionManager->lastRun($hlsDir);
        }

        return $run->isOver() && !$run->reachedTheEnd && $behind($run);
    }

    /**
     * The playlist a session without a layout gives its player, which is the same one each time it
     * is asked for, because a player seeks on the times of the first one it read.
     *
     * It names the segments ffmpeg has finished by then with their real lengths, and goes on to the
     * end of the file with a guess of 4 seconds each. When ffmpeg has finished them all, nothing in
     * it is a guess.
     */
    private function servedPlaylist(string $hlsDir, string $playlistPath, string $sidParam, ?float $totalDuration): string
    {
        $served = $hlsDir . DIRECTORY_SEPARATOR . HlsSessionManager::SERVED_PLAYLIST_FILE;
        if (is_file($served)) {
            return $served;
        }
        $written = (string) @file_get_contents($hlsDir . DIRECTORY_SEPARATOR . HlsSessionManager::RUN_LIST_FILE);
        $playlist = $written !== '' && $totalDuration !== null
            ? $this->playlistBuilder->buildClientPlaylist($written, $totalDuration, $sidParam, HlsSegmentLayout::GRID_SECONDS)
            : @file_get_contents($playlistPath);
        if ($playlist === false) {
            return $playlistPath;
        }
        if (!$this->playlistBuilder->listedSegments($playlist)['isFinished']) {
            $playlist = $this->playlistBuilder->withSpareSegments($playlist, $sidParam);
        }

        return @file_put_contents($served, $playlist, LOCK_EX) !== false ? $served : $playlistPath;
    }

    /**
     * The path of the last segment there is, for a request past it that no run can answer: ffmpeg
     * read the file to its end, and the segment is asked for a time at or after the start of the
     * last one it wrote. A playlist of guesses names more segments than the file has, and so does
     * the list of keyframes in a file whose end is missing. Null for any other request, such as a
     * seek back to the middle after ffmpeg has ended, which a restart answers.
     */
    private function lastSegmentInstead(string $hlsDir, ?HlsSegmentLayout $layout, int $requestedSegIdx): ?string
    {
        $run = $this->hlsSessionManager->lastRun($hlsDir);
        if (!$run->reachedTheEnd || !$run->hasSegments() || $requestedSegIdx <= $run->lastIndex
            || $this->askedTime($hlsDir, $layout, $requestedSegIdx) < $run->lastStart) {
            return null;
        }
        $path = $hlsDir . DIRECTORY_SEPARATOR . sprintf('seg_%05d.ts', $run->lastIndex);

        return HlsFirstSegment::isPlayableFile($path) ? $path : null;
    }

    /**
     * Whether the segment that answers a request is the last one there is, though the playlist
     * names more. One that ends near the end of the file waits a moment for ffmpeg to end too,
     * because the player asks for it as soon as it is written.
     */
    private function isLastSegment(string $hlsDir, ?HlsSegmentLayout $layout, int $requestedSegIdx): bool
    {
        $run = $this->hlsSessionManager->lastRun($hlsDir);
        if ($requestedSegIdx < $run->lastIndex || !$run->hasSegments() || ($layout !== null && $run->lastIndex >= $layout->count() - 1)) {
            return false;
        }
        $duration = $this->hlsSessionManager->savedDuration($hlsDir);
        if (!$run->reachedTheEnd && $duration !== null && $run->end >= $duration - HlsSessionManager::NEAR_END_SECONDS) {
            $waitUntil = $this->monotonicClock->now() + self::END_WAIT_SECONDS;
            while (!$run->reachedTheEnd && $requestedSegIdx >= $run->lastIndex && $this->monotonicClock->now() < $waitUntil) {
                usleep(50000);
                $run = $this->hlsSessionManager->lastRun($hlsDir);
            }
        }

        return $run->reachedTheEnd && $requestedSegIdx >= $run->lastIndex;
    }

    /**
     * Whether a restart that has just begun at $firstIndex writes a segment soon, and the right one.
     *
     * With a layout that is true of the next few after its first, unless their keyframes are so far
     * apart that ffmpeg would take longer to get there than a restart of its own. Without one, a
     * segment's number says nothing about its time, so a request further on than the ones a player
     * makes as it plays on is a seek to another place, which a restart answers.
     */
    private function runReaches(HlsEncodeRun $run, ?HlsSegmentLayout $layout, int $firstIndex, int $requestedSegIdx): bool
    {
        if ($run->isOver() || $requestedSegIdx < $firstIndex) {
            return false;
        }

        return $layout !== null
            ? $requestedSegIdx <= $firstIndex + 8
                && $layout->startOf($requestedSegIdx) <= max($run->end, $layout->startOf($firstIndex) + HlsFfmpegCommandBuilder::UNPACED_SECONDS)
            : !$this->playlistBuilder->shouldRestartForMissingSegment($requestedSegIdx, $run->lastIndex);
    }

    /**
     * Deletes the segments from $firstIndex on, before a run without a layout writes its own. The
     * number of such a segment says nothing about the time it holds, so one an earlier run left
     * further on would reach the player in place of the one this run has yet to write, and the
     * video between the two would be skipped.
     */
    private function deleteSegmentsFrom(string $hlsDir, int $firstIndex): void
    {
        foreach ((array) glob($hlsDir . DIRECTORY_SEPARATOR . 'seg_*.ts') as $segment) {
            $path = Cast::toString($segment);
            if (preg_match('/seg_(\d+)\.ts$/', $path, $number) === 1 && (int) $number[1] >= $firstIndex) {
                @unlink($path);
            }
        }
    }

    /** The time in the file the player means by a segment, which the playlist it read gives. */
    private function askedTime(string $hlsDir, ?HlsSegmentLayout $layout, int $requestedSegIdx): float
    {
        if ($layout !== null) {
            return $layout->startOf($requestedSegIdx);
        }
        $served = (string) @file_get_contents($hlsDir . DIRECTORY_SEPARATOR . HlsSessionManager::SERVED_PLAYLIST_FILE);

        return $this->playlistBuilder->playlistDeclaredStartTime($served, $requestedSegIdx, HlsSegmentLayout::GRID_SECONDS);
    }

    /**
     * GET /ui/files/{mediaFileId}/hls/{audioTrack}/probe?sid=..., and the same under
     * /ui/staged/{id}/outputs/{index} and /ui/trash-copies/{id}
     *
     * Starts the session and answers once its first segment holds a picture. A segment that
     * ffmpeg finished without one, or never wrote, is a stream no player can open, so the answer is
     * a sentence the player shows.
     */
    public function hlsProbe(Request $request, PlaybackSource $source = PlaybackSource::LibraryFile): Response
    {
        $audioTrackIndex = max(0, $request->getIntRoute('audioTrack', 0));
        $sessionId = preg_replace('/[^a-zA-Z0-9_-]/', '', $request->getStringQuery('sid', 'default')) ?: 'default';
        $subtitleTrackIndex = $this->hlsSessionManager->parseSubtitleTrackParam($request->getQueryParam('sub', null));
        $subtitleBurnProfile = $this->hlsSessionManager->parseSubtitleBurnProfile($request->getQueryParam('burn', null));
        $videoMode = $this->hlsSessionManager->parseVideoModeParam(
            $request->getQueryParam('vcodec', null),
            $request->getQueryParam('vres', null),
        );

        $subject = $this->subjects->resolve($request, $source, 'hlsProbe');
        if ($subject instanceof Response) {
            return $subject;
        }

        $hlsDir = $this->resolveHlsDir($subject->key, $audioTrackIndex, $sessionId, $subtitleTrackIndex, $subtitleBurnProfile, $videoMode);
        $playlistPath = $hlsDir . DIRECTORY_SEPARATOR . 'playlist.m3u8';
        $lockPath = $hlsDir . DIRECTORY_SEPARATOR . '.hls.lock';
        $firstSeg = $hlsDir . DIRECTORY_SEPARATOR . HlsFirstSegment::FILE;

        if (!is_dir($hlsDir) && !@mkdir($hlsDir, 0775, true) && !is_dir($hlsDir)) {
            $this->logger->warning('hlsProbe mkdir_failed hls_dir=' . LogText::path($hlsDir), LogCategory::forClass(self::class));
            return ApiResponder::error('Unable to create HLS cache folder', 500, 'server_error');
        }
        if ($this->processSupervisor->isSessionCanceled($hlsDir)) {
            $this->logger->debug('hlsProbe() refused a canceled session subject=' . $subject->key
                . ' track=' . $audioTrackIndex . ' sid=' . $sessionId, LogChannel::HLS);
            return ApiResponder::error('Playback was canceled.', 409, 'hls_canceled');
        }

        $this->logger->debug('hlsProbe() hit'
            . ' subject=' . $subject->key . ' track=' . $audioTrackIndex . ' sid=' . $sessionId
            . ' sub=' . ($subtitleTrackIndex ?? 'none')
            . ' burn=' . LogText::path($subtitleBurnProfile)
            . ' playlist_exists=' . (is_file($playlistPath) ? 'y' : 'n')
            . ' lock_exists=' . (is_file($lockPath) ? 'y' : 'n')
            . ' seg0_exists=' . (is_file($firstSeg) ? 'y' : 'n'), LogChannel::HLS);

        if (!is_file($playlistPath)) {
            $this->hlsSessionManager->prepareHlsSession(
                $subject,
                $audioTrackIndex,
                $sessionId,
                $hlsDir,
                $playlistPath,
                $lockPath,
                $subtitleTrackIndex,
                $subtitleBurnProfile,
                $videoMode,
            );
        }

        ignore_user_abort(false);
        $probeStart = $this->monotonicClock->now();
        $deadline = $probeStart + 15.0;
        $state = $this->firstSegment->state($hlsDir);
        while ($state === HlsFirstSegmentState::Waiting && $this->monotonicClock->now() < $deadline) {
            if ($this->processSupervisor->isSessionCanceled($hlsDir)) {
                $this->logger->debug('hlsProbe() canceled while waiting after '
                    . round(($this->monotonicClock->now() - $probeStart) * 1000) . 'ms', LogChannel::HLS);
                return ApiResponder::error('Playback was canceled.', 409, 'hls_canceled');
            }
            if (connection_aborted()) {
                $this->logger->debug('hlsProbe() client disconnected after '
                    . round(($this->monotonicClock->now() - $probeStart) * 1000) . 'ms', LogChannel::HLS);
                return ApiResponder::error('Client disconnected', 499, 'aborted');
            }
            usleep(250000);
            $state = $this->firstSegment->state($hlsDir);
        }

        $elapsed = round(($this->monotonicClock->now() - $probeStart) * 1000);

        // Closing the player ends its ffmpeg too, so the session is asked whether it was canceled
        // before its stream is called one that cannot play.
        if ($state === HlsFirstSegmentState::NoPicture && $this->processSupervisor->isSessionCanceled($hlsDir)) {
            return ApiResponder::error('Playback was canceled.', 409, 'hls_canceled');
        }

        if ($state === HlsFirstSegmentState::NoPicture) {
            $this->processSupervisor->stopProcessFromLock($lockPath);
            $this->logger->notice('hlsProbe first_segment_has_no_picture subject=' . $subject->key
                . ' track=' . $audioTrackIndex . ' video=' . $videoMode->value, LogCategory::forClass(self::class));

            return ApiResponder::error(self::NO_PICTURE, 422, 'no_picture');
        }

        if (!is_file($firstSeg)) {
            $pid = $this->processSupervisor->readPidFromLock($lockPath);
            if ($pid !== null && $this->processSupervisor->isPidRunning($pid)) {
                $this->logger->debug('hlsProbe() timeout after ' . $elapsed . 'ms — killing pid=' . $pid, LogChannel::HLS);
                $this->processSupervisor->stopProcessFromLock($lockPath);
            } else {
                $this->logger->debug('hlsProbe() timeout after ' . $elapsed . 'ms — no running pid found', LogChannel::HLS);
            }
            return ApiResponder::error('Transcode timed out. ffmpeg may have failed for this file.', 503, 'transcode_failed');
        }

        $this->logger->debug('hlsProbe() ready after ' . $elapsed . 'ms'
            . ' subject=' . $subject->key . ' track=' . $audioTrackIndex, LogChannel::HLS);
        return ApiResponder::ok(['ready' => true]);
    }

    /**
     * POST /ui/files/{mediaFileId}/hls/{audioTrack}/stop?sid=..., and the same under
     * /ui/staged/{id}/outputs/{index} and /ui/trash-copies/{id}
     *
     * It names the session by its key alone and never looks for the file, because a player
     * closes after its file is gone too. The segments are deleted once the answer is sent, because
     * the session is over by then and nobody waits for its files to go.
     */
    public function hlsStop(Request $request, PlaybackSource $source = PlaybackSource::LibraryFile): Response
    {
        $hlsDir = $this->namedSessionDir($request, $source);
        if ($hlsDir instanceof Response) {
            return $hlsDir;
        }

        return ApiResponder::ok(['stopped' => $this->stopper->end($hlsDir)])
            ->afterSend(fn() => $this->stopper->deleteSessionFiles($hlsDir));
    }

    /**
     * POST /ui/files/{mediaFileId}/hls/{audioTrack}/alive?sid=..., and the same under
     * /ui/staged/{id}/outputs/{index} and /ui/trash-copies/{id}
     *
     * An open player sends it every minute, paused or not, so its session is not ended as one
     * whose player went away. It only touches the session's marker: a session that was ended
     * stays ended, because the player's next segment request starts a new one.
     */
    public function hlsAlive(Request $request, PlaybackSource $source = PlaybackSource::LibraryFile): Response
    {
        $hlsDir = $this->namedSessionDir($request, $source);
        if ($hlsDir instanceof Response) {
            return $hlsDir;
        }
        $alive = is_dir($hlsDir)
            && !$this->processSupervisor->isSessionCanceled($hlsDir)
            && @touch($hlsDir . DIRECTORY_SEPARATOR . HlsSessionManager::ALIVE_FILE);

        return ApiResponder::ok(['alive' => $alive]);
    }

    /**
     * The folder of the session a stop or a "still here" request names, by its key alone. It
     * never looks for the file, because a player closes after its file is gone too.
     */
    private function namedSessionDir(Request $request, PlaybackSource $source): string|Response
    {
        $subjectKey = $this->subjects->keyFor($request, $source);
        if ($subjectKey instanceof Response) {
            return $subjectKey;
        }
        $sessionId = preg_replace('/[^a-zA-Z0-9_-]/', '', $request->getStringQuery('sid', 'default'));
        if ($sessionId === null || $sessionId === '') {
            $sessionId = 'default';
        }

        return $this->resolveHlsDir(
            $subjectKey,
            max(0, $request->getIntRoute('audioTrack', 0)),
            $sessionId,
            $this->hlsSessionManager->parseSubtitleTrackParam($request->getQueryParam('sub', null)),
            $this->hlsSessionManager->parseSubtitleBurnProfile($request->getQueryParam('burn', null)),
            $this->hlsSessionManager->parseVideoModeParam(
                $request->getQueryParam('vcodec', null),
                $request->getQueryParam('vres', null),
            ),
        );
    }

    /**
     * POST /ui/hls/stop-all cancels every session under the HLS root.
     * This administrative operation requires CSRF protection because it stops every viewer.
     * Preview teardown uses session-specific stop requests.
     */
    public function hlsStopAll(Request $request): Response
    {
        return ApiResponder::ok(['killed' => $this->stopper->stopAll()]);
    }

    /**
     * GET /ui/files/{mediaFileId}/stream?audio_track=N
     */
    public function stream(Request $request): Response
    {
        $mediaFileId = $request->getIntRoute('mediaFileId', 0);
        if ($mediaFileId < 1) {
            $this->logger->notice('stream invalid_request media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return ApiResponder::error('Invalid media_file_id', 400, 'validation_error');
        }

        $located = $this->playableFileLocator->locate($mediaFileId, 'stream');
        if ($located instanceof Response) {
            return $located;
        }
        $realFilePath = $located;

        $audioTrackIndex = max(0, $request->getIntQuery('audio_track', 0));
        $seekSeconds = max(0.0, Cast::toFloat($request->getQueryParam('seek', 0)));
        $isSeekRequest = $seekSeconds > 0.5;

        $audioCodec = 'unknown';
        $audioTrackCount = 0;

        $miResult = $this->mediainfoRepository->findRecordByMediaFileId($mediaFileId)
            ->log($this->resultHandler, __METHOD__);
        if ($miResult->isSuccess()) {
            $miRecord = $miResult->getValue();
            if ($miRecord !== null) {
                $tracks = $miRecord->audioTracks;
                $audioTrackCount = count($tracks);

                $selectedTrack = null;
                foreach ($tracks as $idx => $track) {
                    $streamKindOrder = (int) ($track->streamKindOrder ?? $idx);
                    if ($streamKindOrder === $audioTrackIndex) {
                        $selectedTrack = $track;
                        break;
                    }
                }
                if ($selectedTrack === null && isset($tracks[0])) {
                    $selectedTrack = $tracks[0];
                }

                if ($selectedTrack !== null) {
                    $audioCodec = Cast::toString($selectedTrack->format ?? 'unknown');
                }
            }
        }

        if ($request->isMethod('HEAD')) {
            return new Response('', 200, [
                'Content-Type'      => 'video/mp4',
                'Cache-Control'     => 'no-store',
                'X-Accel-Buffering' => 'no',
            ]);
        }

        // This is checked before the response is committed to a stream.
        //
        // Below, a failed @popen returns from the stream callback, and by then the 200 and
        // its `Content-Type: video/mp4` are on the wire, so a missing ffmpeg reaches the
        // browser as a zero-byte MP4, byte for byte the same as a video that finished
        // instantly. The player shows no error, because as far as HTTP is concerned nothing
        // went wrong.
        //
        // A refusal has to happen here, while a status code is still ours to choose.
        if (!$this->toolAvailability->isAvailable(ExternalTool::Ffmpeg)) {
            $message = $this->toolAvailability->unavailableMessage(ExternalTool::Ffmpeg);
            $this->logger->notice('stream() refused: ' . $message, LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => $message], 503);
        }


        $videoCodecArgs = $isSeekRequest
            ? ['-c:v', 'libx264', '-preset', 'veryfast', '-tune', 'zerolatency',
                '-pix_fmt', 'yuv420p', '-g', '48', '-keyint_min', '48', '-sc_threshold', '0']
            : ['-c:v', 'copy'];

        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-nostdin')
            ->withWhen($isSeekRequest, '-ss', number_format($seekSeconds, 3, '.', ''))
            ->with('-i', WindowsLongPath::forToolArgument($realFilePath))
            ->withWhen($isSeekRequest, '-fflags', '+genpts')
            ->withWhen($isSeekRequest, '-output_ts_offset', number_format($seekSeconds, 3, '.', ''))
            ->with('-map', '0:v?', '-map', '0:a:' . $audioTrackIndex)
            ->withAll($videoCodecArgs)
            ->with('-c:a', 'aac', '-b:a', '192k')
            ->with('-movflags', 'frag_keyframe+empty_moov+default_base_moof')
            ->with('-f', 'mp4', 'pipe:1');

        $this->logger->debug('stream() ffmpeg cmd for media_file_id=' . $mediaFileId
            . ' playback_path=transcode audio_track=' . $audioTrackIndex
            . ' audio_codec=' . $audioCodec . ' seek=' . $seekSeconds
            . ' seek_mode=' . ($isSeekRequest ? 'reencode' : 'copy'), LogCategory::forClass(self::class));

        return Response::withStream(
            static function () use ($command): void {
                ToolStream::send($command, null);
            },
            ['Content-Type' => 'video/mp4', 'Cache-Control' => 'no-store', 'X-Accel-Buffering' => 'no'],
        );
    }

    /**
     * Where a seek restart for segment $requestedSegIdx begins: its first segment index
     * and the source time ffmpeg starts at.
     *
     * It starts one segment of lead-in before the requested position. A session with a
     * layout reads both from the layout, whose starts are the keyframes ffmpeg cuts at.
     *
     * Without a layout, the requested segment is the first one written, and it holds the keyframe
     * before the time it is asked for, so the player finds that time in it. The segment after one
     * that exists goes on from where that one ends, because a player that plays on asks for it.
     *
     * Both are of the clock the session plays, which is the file's own less the shift of $source.
     *
     * @param HlsEncodeRun $run what the run before this restart wrote
     * @return array{idx: int, seek: float}
     */
    private function restartPoint(?HlsSegmentLayout $layout, HlsEncodeRun $run, int $requestedSegIdx, string $hlsDir, string $realFilePath, ?int $subtitleTrackIndex, HlsVideoMode $videoMode, SourceFacts $source): array
    {
        $segSeconds = HlsSegmentLayout::GRID_SECONDS;
        if ($layout !== null) {
            $restartStartIdx = $layout->indexAt(max(0.0, $layout->startOf($requestedSegIdx) - $segSeconds));
            $this->logger->debug('seek-restart from layout requested_seg=' . $requestedSegIdx
                . ' restart_start_idx=' . $restartStartIdx
                . ' seek=' . number_format($layout->startOf($restartStartIdx), 3, '.', ''), LogChannel::HLS);

            return ['idx' => $restartStartIdx, 'seek' => $layout->startOf($restartStartIdx)];
        }

        $before = $hlsDir . DIRECTORY_SEPARATOR . sprintf('seg_%05d.ts', $requestedSegIdx - 1);
        $goesOnFrom = $requestedSegIdx > 0 && is_file($before) ? $this->keyframeProber->lastPacketTime($before) : null;
        if ($run->reachedTheEnd && $run->lastIndex === $requestedSegIdx - 1) {
            // Nothing follows the last segment of the file, so this is a seek back into it.
            $goesOnFrom = null;
        }
        $askedTime = $goesOnFrom ?? $this->askedTime($hlsDir, null, $requestedSegIdx);
        $seekTime = max(0.0, $askedTime - $segSeconds);

        // A copied video can only start at a keyframe, so ffmpeg is sent to the real one before
        // the time. A re-encode starts at any time.
        if ($subtitleTrackIndex === null && !$videoMode->reencodes()) {
            $seekTime = $this->keyframeProber->findPrecedingKeyframeTime($realFilePath, $seekTime, $source->shift(), $source->videoTrack ?? 0) ?? $seekTime;
        }
        $this->logger->debug('seek-restart without a layout requested_seg=' . $requestedSegIdx
            . ' asked_time=' . number_format($askedTime, 3, '.', '')
            . ' goes_on=' . ($goesOnFrom !== null ? 'y' : 'n')
            . ' seek=' . number_format($seekTime, 3, '.', ''), LogChannel::HLS);

        return ['idx' => $requestedSegIdx, 'seek' => $seekTime];
    }

    /**
     * Resolves the HLS session directory for a given file/audio/subtitle combination.
     * Uses the configured transcode_dir when set; falls back to legacy runtime/hls otherwise.
     */
    private function resolveHlsDir(
        string $subjectKey,
        int    $audioTrackIndex,
        string $sessionId,
        ?int   $subtitleTrackIndex,
        string $subtitleBurnProfile,
        HlsVideoMode $videoMode = HlsVideoMode::Copy,
    ): string {
        return $this->resolveHlsRoot()
            . DIRECTORY_SEPARATOR
            . $this->hlsSessionManager->buildHlsSessionKey(
                $subjectKey,
                $audioTrackIndex,
                $sessionId,
                $subtitleTrackIndex,
                $subtitleBurnProfile,
                $videoMode,
            );
    }

    /**
     * Returns the root HLS directory where all session subdirectories live.
     * Prefers Config::getTranscodeHlsDir() and falls back to the legacy runtime/hls path.
     */
    private function resolveHlsRoot(): string
    {
        // Delegated, not duplicated: HlsSessionSweeper deletes what this creates, and the
        // two must never disagree about where that is. See HlsRoot.
        return HlsRoot::path($this->config);
    }

}
