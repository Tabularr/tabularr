<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Core\Files\DirectoryWriteAccess;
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
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaInfo\Database\MediaInfoRepository;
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
                . 'transcode folder in ' . SettingsPath::MediaTable->value . '.',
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

        // Refresh the client-facing playlist from ffmpeg's in-progress
        // sidecar: swap in real, keyframe-accurate durations for whatever
        // it has finished. ffmpeg's own segment filenames are bare, so this
        // also rewrites them with the session's ?sid=... query suffix,
        // because relative URL resolution drops it and points segment
        // requests at the wrong session directory. It pads the rest
        // with a rough guess until encoding catches up. -c:v copy runs many
        // times faster than realtime, so this is normally fully accurate
        // within moments. See HlsSessionManager::buildClientPlaylist().
        // A session with a segment layout served its final playlist from the start, so it
        // skips the merge.
        $layout = $this->hlsSessionManager->loadSegmentLayout($hlsDir);
        $ffmpegSidecar = $hlsDir . DIRECTORY_SEPARATOR . '.ffmpeg_out.m3u8';
        if ($layout === null && !is_file($ffmpegSidecar)) {
            // TEMP diagnostic (tag: [sync-debug]): the merge never firing
            // leaves the whole playlist on the naive uniform-4s guess, so
            // segment selection after a seek is off by however far real
            // keyframe-aligned durations have drifted from the grid. Find
            // out which guard is skipping it.
            $this->logger->debug('sidecar merge skipped: no file at ' . $ffmpegSidecar, LogChannel::HLS);
        } elseif ($layout === null) {
            $sidecarContent = @file_get_contents($ffmpegSidecar);
            if ($sidecarContent === false || $sidecarContent === '') {
                $this->logger->debug('sidecar merge skipped: unreadable/empty'
                    . ' read=' . ($sidecarContent === false ? 'failed' : 'empty')
                    . ' size=' . (int) @filesize($ffmpegSidecar), LogChannel::HLS);
            } else {
                $totalDuration = $this->hlsSessionManager->savedDuration($hlsDir) ?? $subject->duration();
                if ($totalDuration === null) {
                    $this->logger->debug('sidecar merge skipped: no usable duration subject=' . $subject->key, LogChannel::HLS);
                } else {
                    $sidParam = $this->hlsSessionManager->buildHlsQuerySuffix($sessionId, $subtitleTrackIndex, $subtitleBurnProfile, $videoMode);
                    $isComplete = str_contains($sidecarContent, '#EXT-X-ENDLIST');
                    // Carry forward whatever was last served. A seek-restart's
                    // sidecar covers segments from its restart point on, and
                    // without this its first merge drops the accurate prefix
                    // the player has already reconciled against. See
                    // buildClientPlaylist().
                    $priorPlaylistContent = is_file($playlistPath) ? @file_get_contents($playlistPath) : null;
                    // The restart anchor (first index + true media start time
                    // of the most recent seek-restart) lets the merge stretch
                    // the gap fillers so declared time == segment PTS for the
                    // whole restart region. See buildClientPlaylist().
                    $restartAnchor = null;
                    $anchorFile = $hlsDir . DIRECTORY_SEPARATOR . '.restart_anchor';
                    if (is_file($anchorFile)
                        && preg_match('/^idx:(\d+) seek:([0-9.]+)/', trim((string) @file_get_contents($anchorFile)), $anchorParts) === 1) {
                        $restartAnchor = ['idx' => (int) $anchorParts[1], 'seek' => (float) $anchorParts[2]];
                    }
                    // Ground truth for which playlist durations are real:
                    // the served playlist enumerates every index (skeleton +
                    // previously-baked fillers), so only the segment files
                    // on disk can tell guesses from encoded reality.
                    $onDiskIndexes = [];
                    foreach ((array) glob($hlsDir . DIRECTORY_SEPARATOR . 'seg_*.ts') as $segFile) {
                        if (preg_match('/seg_(\d+)\.ts$/', Cast::toString($segFile), $segIdxMatch)) {
                            $onDiskIndexes[] = (int) $segIdxMatch[1];
                        }
                    }
                    $clientPlaylist = $this->playlistBuilder->buildClientPlaylist(
                        $sidecarContent,
                        $totalDuration,
                        $sidParam,
                        4,
                        $priorPlaylistContent !== false ? $priorPlaylistContent : null,
                        $restartAnchor,
                        $onDiskIndexes,
                    );
                    if (@file_put_contents($playlistPath, $clientPlaylist) !== false) {
                        if ($isComplete) {
                            @unlink($ffmpegSidecar);
                        }
                        // TEMP diagnostic (tag: [sync-debug]): which segment
                        // range the current encode's sidecar really covers,
                        // and where the merged playlist now places its first
                        // segment. After a seek-restart, compare this against
                        // the "actual_seek" logged at restart time. If the
                        // merged declared start drifts from it, the playlist
                        // is (re)placing the restart's content at the wrong
                        // position relative to the subtitle timeline.
                        $sidecarDebugInfo = '';
                        if (preg_match_all('/seg_(\d+)\.ts/', $sidecarContent, $dbgMatches) > 0 && $dbgMatches[1] !== []) {
                            $dbgIndexes = array_map('intval', $dbgMatches[1]);
                            $dbgFirstIdx = min($dbgIndexes);
                            $sidecarDebugInfo = ' [sync-debug] sidecar_range=' . $dbgFirstIdx . '..' . max($dbgIndexes)
                                . ' merged_declared_start_of_first=' . number_format(
                                    $this->playlistBuilder->playlistDeclaredStartTime($clientPlaylist, $dbgFirstIdx),
                                    3,
                                    '.',
                                    '',
                                );
                        }
                        $this->logger->debug('hlsAsset() refreshed playlist from ffmpeg sidecar'
                            . ' subject=' . $subject->key . ' track=' . $audioTrackIndex
                            . ' complete=' . ($isComplete ? 'y' : 'n')
                            . $sidecarDebugInfo, LogChannel::HLS);
                    } else {
                        $this->logger->debug('sidecar merge skipped: playlist write failed at ' . LogText::path($playlistPath), LogChannel::HLS);
                    }
                }
            }
        }

        $assetPath = $hlsDir . DIRECTORY_SEPARATOR . basename($asset);

        // How long a missing asset may be waited on below. Raised to 15s for
        // segment requests an active (just-launched) restart is about to
        // produce: answering those with a quick 503 instead froze the player
        // for good, because Shaka v5's cross-boundary reset path swallows
        // the failed request without dispatching an error or retrying.
        $segmentWaitSeconds = 2.0;

        if (!is_file($assetPath) && preg_match('/^seg_(\d+)\.ts$/', $asset, $segMatch)) {
            $requestedSegIdx = (int) $segMatch[1];
            $firstExistingIdx = PHP_INT_MAX;
            $lastExistingIdx = -1;
            foreach ((array) glob($hlsDir . DIRECTORY_SEPARATOR . 'seg_*.ts') as $existingSeg) {
                if (preg_match('/seg_(\d+)\.ts$/', Cast::toString($existingSeg), $em)) {
                    $idx = (int) $em[1];
                    $firstExistingIdx = min($firstExistingIdx, $idx);
                    $lastExistingIdx = max($lastExistingIdx, $idx);
                }
            }
            if ($firstExistingIdx === PHP_INT_MAX) {
                $firstExistingIdx = -1;
            }

            // Right after a seek the player fires several segment requests in
            // quick succession, such as segments 281, 282 and 283, and all
            // are missing, because the restarted encode has barely begun.
            // Without this guard each
            // of them killed the ffmpeg the previous request had just
            // launched, so no encode ever survived long enough to produce
            // anything (observed as an endless spinner after seeking). If a
            // restart was launched moments ago and its output range covers
            // this request, fall through to the wait loop below instead.
            $anchorPath = $hlsDir . DIRECTORY_SEPARATOR . '.restart_anchor';
            $recentRestartStartIdx = null;
            if (is_file($anchorPath)
                && (time() - (int) @filemtime($anchorPath)) <= 30
                && preg_match('/^idx:(\d+)/', trim((string) @file_get_contents($anchorPath)), $anchorMatch) === 1) {
                $recentRestartStartIdx = (int) $anchorMatch[1];
            }
            $justLaunchedRestartCoversRequest = $recentRestartStartIdx !== null
                && $requestedSegIdx >= $recentRestartStartIdx
                && $requestedSegIdx <= $recentRestartStartIdx + 8;

            if ($justLaunchedRestartCoversRequest) {
                $segmentWaitSeconds = 15.0;
                $this->logger->debug('hlsAsset() missing seg ' . $requestedSegIdx
                    . ' covered by just-launched restart at idx=' . $recentRestartStartIdx
                    . ' — waiting instead of restarting again', LogChannel::HLS);
            } elseif ($this->playlistBuilder->shouldRestartForMissingSegment($requestedSegIdx, $lastExistingIdx)) {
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
                        $coveredByOtherRestart = is_file($anchorPath)
                            && (time() - (int) @filemtime($anchorPath)) <= 30
                            && preg_match('/^idx:(\d+)/', $latestAnchor, $latestAnchorMatch) === 1
                            && $requestedSegIdx >= (int) $latestAnchorMatch[1]
                            && $requestedSegIdx <= (int) $latestAnchorMatch[1] + 8;
                        if (is_file($assetPath) || $coveredByOtherRestart) {
                            $segmentWaitSeconds = 15.0;
                        } else {
                            $direction = $requestedSegIdx > $lastExistingIdx
                                ? 'forward'
                                : (($firstExistingIdx >= 0 && $requestedSegIdx < $firstExistingIdx) ? 'behind' : 'gap');
                            $this->logger->debug(
                                'hlsAsset() seek-restart'
                                . ' subject=' . $subject->key . ' track=' . $audioTrackIndex . ' sid=' . $sessionId
                                . ' requested_seg=' . $requestedSegIdx
                                . ' first_existing=' . $firstExistingIdx
                                . ' last_existing=' . $lastExistingIdx
                                . ' direction=' . $direction,
                                LogChannel::HLS,
                            );

                            $pid = $this->processSupervisor->readPidFromLock($lockPath);
                            if ($pid !== null && $this->processSupervisor->isPidRunning($pid)) {
                                $this->logger->debug('hlsAsset() killing old ffmpeg pid=' . $pid . ' for seek-restart', LogChannel::HLS);
                                $this->processSupervisor->stopProcessFromLock($lockPath, $sessionLock);
                            }

                            $restartPoint = $this->restartPoint($layout, $requestedSegIdx, $playlistPath, $realFilePath, $subtitleTrackIndex, $videoMode);
                            $restartStartIdx = $restartPoint['idx'];
                            $seekTime = $restartPoint['seek'];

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

                            // Point the restarted ffmpeg at the shared sidecar path rather
                            // than playlist.m3u8 directly, and leave playlist.m3u8 as-is:
                            // it's the last-known-accurate playlist the player already
                            // reconciled against, and the merge logic above uses it as
                            // the "prior" to carry the already-accurate prefix forward
                            // instead of the player seeing its live manifest suddenly
                            // renumber itself out from under it. Clear any stale sidecar
                            // left over from the killed process first.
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
                            );

                            $this->logger->debug('hlsAsset() seek-restart launching ffmpeg cmd=' . CommandRedactor::redact($ffmpegCmd->render()), LogChannel::HLS);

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
            }
        }

        if (!is_file($assetPath)) {
            $this->logger->debug('hlsAsset() asset not ready after wait asset=' . $asset . ' subject=' . $subject->key, LogChannel::HLS);
            return ApiResponder::error('HLS asset not ready', 503, 'hls_pending');
        }

        $ext = strtolower(Cast::toString(pathinfo($assetPath, PATHINFO_EXTENSION)));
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

        return Response::serveFile($assetPath, $contentType, 0, $request->getHeader('range'));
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
     * closes after its file is gone too.
     */
    public function hlsStop(Request $request, PlaybackSource $source = PlaybackSource::LibraryFile): Response
    {
        $hlsDir = $this->namedSessionDir($request, $source);
        if ($hlsDir instanceof Response) {
            return $hlsDir;
        }

        return ApiResponder::ok(['stopped' => $this->stopper->stop($hlsDir)]);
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
     * @return array{idx: int, seek: float}
     */
    private function restartPoint(?HlsSegmentLayout $layout, int $requestedSegIdx, string $playlistPath, string $realFilePath, ?int $subtitleTrackIndex, HlsVideoMode $videoMode): array
    {
        $segSeconds = HlsSegmentLayout::GRID_SECONDS;
        if ($layout !== null) {
            $restartStartIdx = $layout->indexAt(max(0.0, $layout->startOf($requestedSegIdx) - $segSeconds));
            $this->logger->debug('seek-restart from layout requested_seg=' . $requestedSegIdx
                . ' restart_start_idx=' . $restartStartIdx
                . ' seek=' . number_format($layout->startOf($restartStartIdx), 3, '.', ''), LogChannel::HLS);

            return ['idx' => $restartStartIdx, 'seek' => $layout->startOf($restartStartIdx)];
        }

        // Resolve the requested index to a time via the playlist the
        // player navigates by rather than the naive idx*4 grid.
        // Once real keyframe-aligned durations are merged in, the
        // playlist's cumulative time drifts arbitrarily far from the
        // grid, and a grid-based restart lands nowhere near what the
        // player asked for.
        $priorPlaylistContent = is_file($playlistPath) ? @file_get_contents($playlistPath) : false;
        $havePriorPlaylist = $priorPlaylistContent !== false && $priorPlaylistContent !== '';
        $requestedStartTime = $havePriorPlaylist
            ? $this->playlistBuilder->playlistDeclaredStartTime($priorPlaylistContent, $requestedSegIdx, $segSeconds)
            : (float) ($requestedSegIdx * $segSeconds);
        // One segment of lead-in before the requested position, like
        // the old grid math had.
        $naiveSeekTime = max(0.0, $requestedStartTime - $segSeconds);

        // -c:v copy (the non-burn-in path) can only start output at a
        // real keyframe rather than an arbitrary point. The naive
        // estimate above is usually a few seconds off from where the
        // new encode lands, which leaves the new segment overlapping
        // content the retained old segment already covers. Ask
        // ffprobe for the real keyframe
        // so both the seek time and the retained/deleted segment
        // range agree with reality. Burn-in mode fully re-encodes
        // video, so it can trim to the exact target and doesn't need
        // this, because the naive estimate is already exact for it.
        $seekTime = $naiveSeekTime;
        if ($subtitleTrackIndex === null && !$videoMode->reencodes()) {
            $realKeyframeTime = $this->keyframeProber->findPrecedingKeyframeTime($realFilePath, $naiveSeekTime);
            if ($realKeyframeTime !== null) {
                $seekTime = $realKeyframeTime;
            }
        }
        $restartStartIdx = $havePriorPlaylist
            ? $this->playlistBuilder->playlistIndexForTime($priorPlaylistContent, $seekTime, $segSeconds)
            : (int) floor($seekTime / $segSeconds);

        // TEMP diagnostic (tag: [sync-debug]): the restarted encode's
        // first frame lands at $seekTime (real keyframe), but the
        // player maps seg_$restartStartIdx to the cumulative EXTINF
        // sum of the playlist it last saw. Any difference between the
        // two is the predicted offset by which video content will
        // lead/lag the absolute-timestamped subtitles after this
        // seek. Compare against the client's "segment idx=... DELTA"
        // log for the same segment index.
        if ($havePriorPlaylist) {
            $declaredStart = $this->playlistBuilder->playlistDeclaredStartTime($priorPlaylistContent, $restartStartIdx, $segSeconds);
            $this->logger->debug('seek-restart timeline map'
                . ' requested_seg=' . $requestedSegIdx
                . ' naive_seek=' . number_format($naiveSeekTime, 3, '.', '')
                . ' actual_seek=' . number_format($seekTime, 3, '.', '')
                . ' restart_start_idx=' . $restartStartIdx
                . ' playlist_declared_start=' . number_format($declaredStart, 3, '.', '')
                . ' predicted_subtitle_offset=' . number_format($declaredStart - $seekTime, 3, '.', ''), LogChannel::HLS);
        }

        return ['idx' => $restartStartIdx, 'seek' => $seekTime];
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
