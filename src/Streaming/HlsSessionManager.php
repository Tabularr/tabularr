<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandRedactor;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;

/**
 * Orchestrates background ffmpeg HLS streaming sessions.
 *
 * It owns session identity, meaning the directory key and query suffix that scope a
 * session and the query-param parsing that produces them, plus the start sequence that
 * ties the collaborators together. Each collaborator has one concern:
 *
 * - HlsPlaylistBuilder says what the m3u8 text contains.
 * - HlsFfmpegCommandBuilder says what the encode command is.
 * - HlsProcessSupervisor owns the detached process and its lock file.
 * - KeyframeProber reads ground truth from the media itself.
 *
 * Those four are injected into FileStreamController directly as well, which uses most
 * of them without going through this class. The manager is not a facade over them and
 * does not grow into one. MatroskaKeyframeIndex and Mp4KeyframeIndex, which list a file's
 * keyframes for {@see planSegmentLayout()}, are not injected into FileStreamController. Two
 * check tasks read the first one too.
 */
final class HlsSessionManager
{
    /** The session file holding the {@see HlsSegmentLayout} its playlist was built from. */
    public const string LAYOUT_FILE = '.segment_layout';

    /**
     * The session file holding the source's length in seconds, written when the session
     * starts, so a later playlist merge does not ask for it again. A trash copy's length comes
     * from running MediaInfo on it, which a merge on every segment request would repeat.
     */
    public const string DURATION_FILE = '.duration';

    /**
     * The session file whose time says when a player last asked for the session. Every playlist
     * and segment request touches it, and so does the "still here" request an open player sends
     * every minute while it is paused, so {@see HlsIdleSessionDuty} ends a session whose player
     * went away without saying so.
     */
    public const string ALIVE_FILE = '.hls.alive';

    /** The session file ffmpeg lists the segments of its current run in, as it finishes each. */
    public const string RUN_LIST_FILE = '.ffmpeg_out.m3u8';

    /** The session file that says which segment the last restart began at, and where in the file that is. */
    public const string RESTART_FILE = '.restart_anchor';

    /**
     * The session file holding the playlist a player was given, in a session without a layout. The
     * player reads the playlist once, so the times it asks by are the ones in here for as long as
     * the session lasts, whatever ffmpeg has written since.
     */
    public const string SERVED_PLAYLIST_FILE = '.served.m3u8';

    /**
     * The session file holding the {@see SourceFacts} ffprobe gave when the session started, so a
     * restart plays the same video track on the same clock without asking again.
     */
    public const string SOURCE_FILE = '.source';

    /** The session file holding the path of the file the session reads, so a move of that file ends this session and no other. */
    public const string SOURCE_PATH_FILE = '.source_path';

    /**
     * The session file holding the size and the modified time the source had when the last run
     * started, which {@see lastRun()} compares with the file's own to tell a file still being
     * copied, whose end is not final while it grows.
     */
    public const string SOURCE_STAMP_FILE = '.source_stamp';

    /** How close to the length of the file a run that read it to its end stops, in seconds. */
    public const float NEAR_END_SECONDS = 15.0;

    /**
     * The longest part of a file a restart writes when it was sent to look for the end, in seconds.
     * It starts at the last keyframe there is, and few videos have keyframes further apart.
     */
    private const float SEARCH_FOR_END_SECONDS = 300.0;

    /** Cues that average closer together than this are not a list of keyframes. */
    private const float MIN_AVERAGE_CUE_SPACING_SECONDS = 1.0;

    public function __construct(
        private readonly LoggerInterface         $logger,
        private readonly ResultHandler           $resultHandler,
        private readonly HlsPlaylistBuilder      $playlistBuilder,
        private readonly HlsFfmpegCommandBuilder $ffmpegCommandBuilder,
        private readonly HlsProcessSupervisor    $processSupervisor,
        private readonly MatroskaKeyframeIndex   $keyframeIndex,
        private readonly Mp4KeyframeIndex        $mp4KeyframeIndex,
        private readonly SourceProbe             $sourceProbe,
        private readonly MatroskaKeyframeFrames  $keyframeFrames,
        private readonly UnreachableRootGuard    $rootGuard,
    ) {}

    /**
     * Writes the session's VOD playlist and launches ffmpeg in the background. Both
     * hlsAsset(), for a first start, and hlsProbe(), for a warm-up, call it. Returns
     * true when the playlist was written.
     *
     * The playlist follows a {@see HlsSegmentLayout} when {@see planSegmentLayout()}
     * finds one, and is the guessed skeleton otherwise. The subject's length is asked only
     * once the session is known to start, and is kept in {@see DURATION_FILE}.
     */
    public function prepareHlsSession(
        HlsSubject $subject,
        int    $audioTrackIndex,
        string $sessionId,
        string $hlsDir,
        string $playlistPath,
        string $lockPath,
        ?int   $subtitleTrackIndex,
        string $subtitleBurnProfile,
        HlsVideoMode $videoMode = HlsVideoMode::Copy,
    ): bool {
        $realFilePath = $subject->path;
        $lockHandle = $this->processSupervisor->acquireSessionLock($lockPath);
        if (!is_resource($lockHandle)) {
            return false;
        }

        try {
            if ($this->processSupervisor->isSessionCanceled($hlsDir) || is_file($playlistPath)) {
                return false;
            }
            $pid = $this->processSupervisor->readPidFromLock($lockPath);
            if ($pid !== null && $this->processSupervisor->isPidRunning($pid)) {
                return false;
            }
            @ftruncate($lockHandle, 0);
            @rewind($lockHandle);
            @fwrite($lockHandle, 'ts:' . time());
            @fflush($lockHandle);

            // Clean any leftover files from a prior session.
            foreach ((array) glob($hlsDir . DIRECTORY_SEPARATOR . '*') as $oldFile) {
                if ($oldFile !== false
                    && is_file($oldFile)
                    && basename($oldFile) !== HlsProcessSupervisor::CANCELLATION_FILE
                    && basename($oldFile) !== '.hls.lock'
                ) {
                    @unlink($oldFile);
                }
            }

            // The playlist covers the full duration so the player shows the complete
            // seekable range immediately. The glob above skips dot files, so a layout and a
            // length from an earlier session go here.
            $layoutPath = $hlsDir . DIRECTORY_SEPARATOR . self::LAYOUT_FILE;
            $durationPath = $hlsDir . DIRECTORY_SEPARATOR . self::DURATION_FILE;
            @unlink($layoutPath);
            @unlink($durationPath);
            foreach ([self::RUN_LIST_FILE, self::RESTART_FILE, self::SERVED_PLAYLIST_FILE, self::SOURCE_FILE, self::SOURCE_STAMP_FILE] as $name) {
                @unlink($hlsDir . DIRECTORY_SEPARATOR . $name);
            }
            @file_put_contents(
                $hlsDir . DIRECTORY_SEPARATOR . HlsOutputDuty::LIMIT_FILE,
                (string) HlsOutputDuty::limitFor((int) @filesize(WindowsLongPath::forPhp($realFilePath))),
            );
            $layout = null;
            $skeletonWritten = false;
            // Written before ffprobe reads the file, so a move that comes now ends this session too.
            @file_put_contents($hlsDir . DIRECTORY_SEPARATOR . self::SOURCE_PATH_FILE, $realFilePath);
            $source = $this->sourceProbe->read($realFilePath);
            @file_put_contents($hlsDir . DIRECTORY_SEPARATOR . self::SOURCE_FILE, $source->serialize());
            $totalDuration = $this->lengthOnTheClock($subject->duration(), $realFilePath, $source);
            if ($totalDuration !== null) {
                @file_put_contents($durationPath, number_format($totalDuration, 6, '.', ''));
                $sidParam = $this->buildHlsQuerySuffix($sessionId, $subtitleTrackIndex, $subtitleBurnProfile, $videoMode);
                $layout = $this->planSegmentLayout($realFilePath, $totalDuration, $subtitleTrackIndex, $videoMode, $source);
                if ($layout !== null && @file_put_contents($layoutPath, $layout->serialize()) === false) {
                    $layout = null;
                }
                $playlist = $layout !== null
                    ? $this->playlistBuilder->buildLayoutPlaylist($layout, $sidParam)
                    : $this->playlistBuilder->buildSkeletonPlaylist($totalDuration, $sidParam);
                $skeletonWritten = (bool) @file_put_contents($playlistPath, $playlist);
            }

            // Launch ffmpeg in the background.
            $ffmpegSidecar = $hlsDir . DIRECTORY_SEPARATOR . self::RUN_LIST_FILE;
            $ffmpegCmd = $this->ffmpegCommandBuilder->build(
                $realFilePath,
                $audioTrackIndex,
                $hlsDir,
                $ffmpegSidecar,
                $subtitleTrackIndex,
                $subtitleBurnProfile,
                0,
                null,
                $videoMode,
                $layout !== null,
                $layout?->mp4Run(0),
                $this->inputFor($realFilePath, $source),
            );

            $this->logger->debug('prepareHlsSession() launching ffmpeg'
                . ' subject=' . $subject->key . ' track=' . $audioTrackIndex . ' sid=' . $sessionId
                . ' sub=' . ($subtitleTrackIndex ?? 'none')
                . ' burn=' . LogText::path($subtitleBurnProfile)
                . ' video=' . $videoMode->value
                . ' source=' . $source->serialize()
                . ' skeleton=' . ($skeletonWritten ? 'y' : 'n')
                . ' layout_segments=' . ($layout?->count() ?? 'none')
                . ' cmd=' . CommandRedactor::redact($ffmpegCmd->render()), LogChannel::HLS);

            $this->stampSource($hlsDir, $realFilePath);
            $this->processSupervisor->launchDetached($ffmpegCmd, $lockPath, $lockHandle);
            if (HostPlatform::current()->isPosix()) {
                $writtenPid = $this->processSupervisor->readPidFromLock($lockPath);
                $this->logger->debug('prepareHlsSession() ffmpeg pid=' . ($writtenPid ?? 'unknown (lock not yet updated)'), LogChannel::HLS);
            }

            return $skeletonWritten;
        } finally {
            $this->processSupervisor->releaseSessionLock($lockHandle);
        }
    }

    /**
     * Decides where every segment of a new session starts, or null when that is unknown.
     *
     * A re-encode forces its keyframes onto the grid. A stream copy cuts at the source's
     * keyframes, which a Matroska index and an MP4's moov box list without reading the whole
     * file. A file of another kind, a list that cannot be read, or Matroska cues that sit on most
     * frames leave the layout unknown.
     *
     * The layout's times are those of the clock the session plays, so a Matroska file's cues lose
     * the shift of $source. An MP4 lists the keyframes of the video track that plays, which a still
     * picture before the film is not, and one whose list has a single keyframe has none. A
     * Matroska file's cues are of its first video track, so one that plays another, and an MP4 whose
     * clock is shifted, whose list follows its edit list, leave the layout unknown too.
     */
    public function planSegmentLayout(string $realFilePath, float $totalDuration, ?int $subtitleTrackIndex, HlsVideoMode $videoMode, ?SourceFacts $source = null): ?HlsSegmentLayout
    {
        if ($subtitleTrackIndex !== null || $videoMode->reencodes()) {
            return HlsSegmentLayout::grid($totalDuration);
        }
        $source ??= SourceFacts::unknown();
        if ($source->videoTrack === null) {
            return null;
        }
        $shift = $source->shift();
        $read = $this->keyframeIndex->videoIndex($realFilePath)->log($this->resultHandler, __METHOD__);
        $index = $read->isSuccess() ? $read->getValue() : null;

        if ($index === null) {
            return $read->isSuccess() && $shift === 0.0 ? $this->planMp4Layout($realFilePath, $totalDuration, $source->trackInFile() ?? 0) : null;
        }
        if ($source->videoTrack !== 0) {
            return null;
        }
        $cues = array_map(static fn(float $cue): float => $cue - $shift, $index->cueSeconds());
        if ($this->cuesAreDenserThanKeyframes($cues)) {
            $this->logger->debug('planSegmentLayout() ignores an index of ' . count($cues) . ' cues as not a keyframe list', LogChannel::HLS);

            return null;
        }

        return HlsSegmentLayout::fromKeyframes($cues, $totalDuration);
    }

    /** The layout of a stream-copied MP4, or null for a file that is none or that lists no keyframes. */
    private function planMp4Layout(string $realFilePath, float $totalDuration, int $videoTrack): ?HlsSegmentLayout
    {
        $read = $this->mp4KeyframeIndex->videoKeyframes($realFilePath, $videoTrack)->log($this->resultHandler, __METHOD__);
        $keyframes = $read->isSuccess() ? $read->getValue() : null;

        return $keyframes === null || ($videoTrack > 0 && count($keyframes->times) < 2) ? null : HlsSegmentLayout::fromMp4($keyframes, $totalDuration);
    }

    /**
     * Says whether a file's cues average under a second apart, as `--cues 0:all` writes.
     *
     * ffmpeg writes one segment per real keyframe. A layout with one segment per frame
     * numbers segments ffmpeg never reaches, so a seek waits on one until the player gives up.
     *
     * @param list<float> $cues ascending cue times in seconds
     */
    private function cuesAreDenserThanKeyframes(array $cues): bool
    {
        $gaps = count($cues) - 1;

        return $gaps > 0 && ($cues[$gaps] - $cues[0]) / $gaps < self::MIN_AVERAGE_CUE_SPACING_SECONDS;
    }

    /**
     * What {@see HlsFfmpegCommandBuilder::build()} is told of a file: whether it is an MKV or a
     * WebM, the time its first keyframe is shown, and the clock and the video track of $source.
     * The Cues name the first keyframe's time, a file without Cues names it by the time of its first
     * video block, and a file whose video cannot be read gives 0.0, which is where nearly every
     * video starts.
     */
    public function inputFor(string $realFilePath, SourceFacts $source): HlsInput
    {
        $isMatroska = $this->keyframeIndex->isMatroska($realFilePath);
        $read = $isMatroska ? $this->keyframeIndex->videoIndex($realFilePath) : null;
        $cues = $read?->isSuccess() === true ? $read->getValue()?->cueSeconds() ?? [] : [];
        $first = $cues[0] ?? ($isMatroska ? $this->firstVideoBlock($realFilePath) : null);

        return new HlsInput($isMatroska, $first !== null ? $first - $source->shift() : 0.0, $source->shift(), $source->videoTrack, $source->parametersApart);
    }

    /** The time in seconds of a Matroska file's first video block, or null when no video block can be read. */
    private function firstVideoBlock(string $realFilePath): ?float
    {
        $track = $this->keyframeIndex->videoTrack($realFilePath);
        $index = $track->isSuccess() ? $track->getValue() : null;
        $first = $index === null ? null : $this->keyframeFrames->firstVideoTicks($realFilePath, $index);

        return $index !== null && $first !== null && $first->isSuccess() && $first->getValue() !== null ? $index->seconds($first->getValue()) : null;
    }

    /**
     * How long a file plays on the clock the session plays, from the length its MediaInfo or its
     * probe gives.
     *
     * A Matroska file's Duration counts from 0 of its own clock, so an MKV cut out of a longer
     * recording, whose clock starts at 10 minutes, says 30 minutes for 20 of film, and its length
     * is that less the shift. A muxer that wrote the length itself is told apart by its cues, whose
     * last one then lies past the Duration, and so is a length {@see \App\MediaInfo\LateClockLength}
     * already took the shift off when MediaInfo read it. MediaInfo counts the Duration of an MP4
     * whose edit list starts late from 0 too, and gives its start only as its tracks' source delays,
     * which {@see \App\MediaInfo\LateClockLength} reads to take the shift off the Duration, so such
     * an MP4 plays for the length ffprobe gives it, which runs from its first picture or sound, and
     * never for more than its Duration, which it plays for where ffprobe gives none. Every other
     * container gives the time from its first picture or sound to its last.
     */
    private function lengthOnTheClock(?float $duration, string $realFilePath, SourceFacts $source): ?float
    {
        $shift = $source->shift();
        if ($duration === null || $shift <= 0.0 || $duration <= $shift) {
            return $duration;
        }
        if ($this->mp4KeyframeIndex->isMp4($realFilePath)) {
            return $source->length !== null ? min($duration, $source->length) : $duration;
        }
        if (!$this->keyframeIndex->isMatroska($realFilePath)) {
            return $duration;
        }
        $read = $this->keyframeIndex->videoIndex($realFilePath);
        $cues = $read->isSuccess() ? $read->getValue()?->cueSeconds() ?? [] : [];

        return $cues !== [] && end($cues) > $duration ? $duration : $duration - $shift;
    }

    /**
     * The facts the session in $hlsDir started with, or those of a file ffprobe could not read for
     * a session that kept none, which then goes on as it started.
     */
    public function loadSourceFacts(string $hlsDir): SourceFacts
    {
        $text = @file_get_contents($hlsDir . DIRECTORY_SEPARATOR . self::SOURCE_FILE);

        return ($text === false ? null : SourceFacts::parse($text)) ?? SourceFacts::unknown();
    }

    /**
     * What ffmpeg's last run in this session wrote, read from the list it keeps while it works.
     *
     * A run has reached the end when ffmpeg ended by itself and closed that list. A run that was
     * stopped, that failed before it closed the list, or that a newer restart replaced has not,
     * because the restart removes the list before it starts its own ffmpeg.
     *
     * ffmpeg closes the list when anything ends it politely too, such as a restart of Tabularr's
     * service. So a run that stopped well short of the file's length is believed only when it was a
     * restart that wrote little, which is what one does that was sent on from there and found no
     * more. The file of such a session is cut short.
     *
     * A file still being copied ends where the copy had got to when ffmpeg read it, which is not
     * the end of the file. So a run of a file whose size or modified time has changed since the run
     * started has not reached the end either, and a request past it starts a run that plays what
     * has been copied by then. A file that stops growing ends as any other, at the first run that
     * starts after its last change.
     */
    public function lastRun(string $hlsDir): HlsEncodeRun
    {
        // Asked before the list is read, so a list finished between the two is not missed.
        $ended = $this->processSupervisor->endedByItself($hlsDir . DIRECTORY_SEPARATOR . '.hls.lock');
        $first = 0;
        $start = 0.0;
        $restart = trim((string) @file_get_contents($hlsDir . DIRECTORY_SEPARATOR . self::RESTART_FILE));
        if (preg_match('/^idx:(\d+) seek:([0-9.]+)/', $restart, $parts) === 1) {
            $first = (int) $parts[1];
            $start = (float) $parts[2];
        }
        $list = $this->playlistBuilder->listedSegments((string) @file_get_contents($hlsDir . DIRECTORY_SEPARATOR . self::RUN_LIST_FILE));
        $last = $first - 1;
        $lastStart = $end = $start;
        while (isset($list['durations'][$last + 1])) {
            $last++;
            $lastStart = $end;
            $end += $list['durations'][$last];
        }

        $length = $this->savedDuration($hlsDir);
        $isTheEnd = $length === null || $end >= $length - self::NEAR_END_SECONDS
            || ($first > 0 && $end - $start <= self::SEARCH_FOR_END_SECONDS);

        $isClosed = $ended && $list['isFinished'];
        // Asked only of a run that has ended, so a run at work never waits on the disk.
        $isFinal = $isClosed && $isTheEnd && !$this->sourceChangedSinceTheRun($hlsDir);

        return new HlsEncodeRun($first, $last, $lastStart, $end, $isFinal, $isClosed && !$isFinal);
    }

    /**
     * Notes the size and the modified time the source has as a run starts, which
     * {@see lastRun()} compares with the file's own once the run has ended. The disk is asked
     * through {@see UnreachableRootGuard}, so a share that went silent costs no wait, and a file
     * that gives no answer keeps no note, which leaves the run's end as final as before.
     */
    public function stampSource(string $hlsDir, string $realFilePath): void
    {
        $path = $hlsDir . DIRECTORY_SEPARATOR . self::SOURCE_STAMP_FILE;
        $stat = $this->rootGuard->stat($realFilePath);
        $stamp = is_array($stat) ? Json::encodeStored(['path' => $realFilePath, 'size' => $stat['size'], 'mtime' => $stat['mtime']]) : null;
        if ($stamp === null || @file_put_contents($path, $stamp) === false) {
            @unlink($path);
        }
    }

    /**
     * Whether the source has a size or a modified time other than the one it had when the last run
     * started, as a file still being copied has. A file that is gone, or that gives no answer, is
     * taken for unchanged.
     */
    private function sourceChangedSinceTheRun(string $hlsDir): bool
    {
        $text = @file_get_contents($hlsDir . DIRECTORY_SEPARATOR . self::SOURCE_STAMP_FILE);
        $stamp = $text === false ? [] : Json::decodeArrayOrEmpty($text);
        if (!is_string($stamp['path'] ?? null) || !is_int($stamp['size'] ?? null) || !is_int($stamp['mtime'] ?? null)) {
            return false;
        }
        $now = $this->rootGuard->stat($stamp['path']);

        return is_array($now) && ($now['size'] !== $stamp['size'] || $now['mtime'] !== $stamp['mtime']);
    }

    /**
     * Deletes the segment a stopped ffmpeg was in the middle of.
     *
     * Asked to stop, ffmpeg writes out what it has of that segment and closes its list, and a
     * killed one can leave a file that the list does not name. Either is shorter than the
     * playlist says, so a player that got it would skip the rest of it.
     */
    public function deleteUnfinishedSegment(string $hlsDir): void
    {
        $run = $this->lastRun($hlsDir);
        $list = $this->playlistBuilder->listedSegments((string) @file_get_contents($hlsDir . DIRECTORY_SEPARATOR . self::RUN_LIST_FILE));
        $unfinished = $list['isFinished'] ? $run->lastIndex : $run->lastIndex + 1;
        if ($unfinished >= $run->firstIndex) {
            @unlink($hlsDir . DIRECTORY_SEPARATOR . sprintf('seg_%05d.ts', $unfinished));
        }
    }

    /** The layout the session in $hlsDir was started with, or null for a skeleton session. */
    public function loadSegmentLayout(string $hlsDir): ?HlsSegmentLayout
    {
        $text = @file_get_contents($hlsDir . DIRECTORY_SEPARATOR . self::LAYOUT_FILE);

        return $text === false ? null : HlsSegmentLayout::parse($text);
    }

    /**
     * Returns a stable HLS directory key scoped by media/audio/session, the optional
     * subtitle burn track, and what the session does with video.
     *
     * The video part appends nothing for {@see HlsVideoMode::Copy}, so only a
     * re-encoding session gets its own directory. It needs one, because its segments
     * differ.
     */
    public function buildHlsSessionKey(
        string $subjectKey,
        int    $audioTrackIndex,
        string $sessionId,
        ?int   $subtitleTrackIndex,
        string $subtitleBurnProfile,
        HlsVideoMode $videoMode = HlsVideoMode::Copy,
    ): string {
        $subKey = $subtitleTrackIndex === null ? 'snone' : ('s' . $subtitleTrackIndex);
        $videoKey = $videoMode->reencodes() ? ('_v' . $videoMode->value) : '';

        return $subjectKey . '_' . $audioTrackIndex . '_' . $sessionId . '_' . $subKey
            . '_b' . $subtitleBurnProfile . $videoKey;
    }

    /** Whether a folder's name is one {@see buildHlsSessionKey()} gives. */
    public static function isSessionName(string $name): bool
    {
        return preg_match('/^' . HlsSubject::KEY_PATTERN . '_\d+_[A-Za-z0-9_-]+_s(?:none|\d+)_b[a-z]+(?:_v.+)?$/', $name) === 1;
    }

    /**
     * The length a session saved when it started, or null when it saved none, so a playlist
     * merge asks the subject only for a session that started without one.
     */
    public function savedDuration(string $hlsDir): ?float
    {
        $text = @file_get_contents($hlsDir . DIRECTORY_SEPARATOR . self::DURATION_FILE);
        if ($text === false || !is_numeric(trim($text))) {
            return null;
        }
        $seconds = (float) trim($text);

        return $seconds > 0 ? $seconds : null;
    }

    /** Parses optional subtitle burn-in track index from query param. */
    public function parseSubtitleTrackParam(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_numeric($raw)) {
            return null;
        }
        $idx = (int) $raw;
        return $idx >= 0 ? $idx : null;
    }

    /** Parses optional subtitle burn profile from query param. */
    public function parseSubtitleBurnProfile(mixed $raw): string
    {
        $mode = strtolower(trim(Cast::toString($raw ?? '')));
        return $mode === HlsFfmpegCommandBuilder::BITMAP_BURN_PREVIEW
            ? HlsFfmpegCommandBuilder::BITMAP_BURN_PREVIEW
            : HlsFfmpegCommandBuilder::BITMAP_BURN_FULL;
    }

    /**
     * Builds the query suffix used in HLS playlist segment URIs.
     *
     * Every parameter that scopes a session directory appears here, or the segment
     * requests the playlist generates land in a different directory than the playlist
     * itself came from. `vcodec` is omitted for the default {@see HlsVideoMode::Copy},
     * so a copy session's playlist carries no video parameter.
     */
    public function buildHlsQuerySuffix(
        string $sessionId,
        ?int $subtitleTrackIndex,
        string $subtitleBurnProfile,
        HlsVideoMode $videoMode = HlsVideoMode::Copy,
    ): string {
        $parts = ['sid=' . rawurlencode($sessionId)];
        if ($subtitleTrackIndex !== null) {
            $parts[] = 'sub=' . rawurlencode((string) $subtitleTrackIndex);
            $parts[] = 'burn=' . rawurlencode($subtitleBurnProfile);
        }
        if ($videoMode->reencodes()) {
            $parts[] = 'vcodec=' . rawurlencode($videoMode->value);
        }

        return '?' . implode('&', $parts);
    }

    /**
     * Parses the optional video-mode query parameters the client sends.
     *
     * Two shapes reach this, and both mean the same thing:
     *
     *  - `vcodec=h264` with `vres=720p` is what the player sends. It knows only the
     *    preference string in {@see \App\Config\SettingsRegistry}
     *    `ui.player_transcode_resolution`, and holds no copy of the mapping to a mode.
     *  - `vcodec=h264_720` is what this app's own playlist URIs carry, because
     *    {@see buildHlsQuerySuffix()} writes the resolved mode as one value.
     *
     * A `vcodec` that already names a size is therefore authoritative and `vres` is
     * ignored. Without that guard every segment URI in a downscaled playlist parses back
     * as full-size, which names a different session directory than the playlist that
     * generated it and answers 404 per segment.
     */
    public function parseVideoModeParam(mixed $raw, mixed $resolution = null): HlsVideoMode
    {
        $mode = HlsVideoMode::fromRequestValue($raw);
        if ($mode !== HlsVideoMode::H264) {
            return $mode;
        }

        return HlsVideoMode::h264For($resolution);
    }
}
