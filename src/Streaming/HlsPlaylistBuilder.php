<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * Generates and parses the m3u8 playlists an HLS session serves.
 *
 * It is string and number math over playlist text, with no filesystem, no processes and
 * no state. HlsSessionManager reads the sidecar and writes the result, and this decides
 * what the text says.
 *
 * Two timelines meet here. Segments carry the source's real absolute timestamps under
 * -copyts, while the playlist declares durations whose cumulative sum is the timeline the
 * player seeks on. The player reads the playlist once, because `EXT-X-PLAYLIST-TYPE:VOD`
 * makes Shaka treat it as finished. buildLayoutPlaylist() makes the two timelines agree
 * from the start. The skeleton and buildClientPlaylist() serve a file without a
 * {@see HlsSegmentLayout}, where the player keeps the skeleton's guesses.
 */
final class HlsPlaylistBuilder
{
    /**
     * How many segments {@see withSpareSegments()} names past the end. A restart begins at the
     * keyframe before the time it is asked for, so this many segments of 4 seconds leave room for
     * keyframes more than six minutes apart.
     */
    private const int SPARE_SEGMENTS = 100;

    /** How long each of them is said to play, which is too short for a person to see in the length. */
    private const float SPARE_SECONDS = 0.001;

    /**
     * `$playlist` with `$name=$value` added to the query of every URI line. A tag line, which
     * starts with `#`, and a blank line are left as they are, and so is each line's ending.
     */
    public static function withParameterOnEveryUri(string $playlist, string $name, string $value): string
    {
        $pair = rawurlencode($name) . '=' . rawurlencode($value);
        $lines = explode("\n", $playlist);
        foreach ($lines as $index => $line) {
            $uri = rtrim($line, "\r");
            if (trim($uri) === '' || str_starts_with(ltrim($uri), '#')) {
                continue;
            }
            $lines[$index] = $uri . (str_contains($uri, '?') ? '&' : '?') . $pair . substr($line, strlen($uri));
        }

        return implode("\n", $lines);
    }

    /**
     * Builds the finished VOD playlist of a session whose segment starts are known.
     *
     * Every EXTINF is the gap to the next segment start, so the cumulative time of each
     * segment is the source time its first keyframe carries.
     */
    public function buildLayoutPlaylist(HlsSegmentLayout $layout, string $sidParam): string
    {
        $segments = [];
        $longest = 0.0;
        for ($i = 0; $i < $layout->count(); $i++) {
            $duration = $layout->durationOf($i);
            $longest = max($longest, $duration);
            $segments[] = sprintf('#EXTINF:%.6f,', $duration);
            $segments[] = sprintf('seg_%05d.ts%s', $i, $sidParam);
        }
        $lines = [
            '#EXTM3U',
            '#EXT-X-VERSION:3',
            '#EXT-X-TARGETDURATION:' . max(1, (int) ceil($longest)),
            '#EXT-X-PLAYLIST-TYPE:VOD',
            '#EXT-X-MEDIA-SEQUENCE:0',
            ...$segments,
            '#EXT-X-ENDLIST',
        ];

        return implode("\n", $lines) . "\n";
    }

    /**
     * Builds the skeleton VOD playlist written when a session starts, a uniform
     * $segSeconds grid covering the whole file.
     *
     * Every duration here is a guess. It is the timeline the player seeks on for the
     * whole session, because the player reads the playlist once. ffmpeg cuts a
     * stream-copied video at keyframes, so a guessed segment can start seconds or minutes
     * away from its real content.
     */
    public function buildSkeletonPlaylist(float $totalDuration, string $sidParam, int $segSeconds = 4): string
    {
        $numSegments = (int) ceil($totalDuration / $segSeconds);
        $lastDuration = $totalDuration - ($numSegments - 1) * $segSeconds;
        $lines = [
            '#EXTM3U', '#EXT-X-VERSION:3',
            '#EXT-X-TARGETDURATION:' . $segSeconds,
            '#EXT-X-PLAYLIST-TYPE:VOD',
            '#EXT-X-MEDIA-SEQUENCE:0',
        ];
        for ($i = 0; $i < $numSegments; $i++) {
            $dur = ($i === $numSegments - 1) ? $lastDuration : (float) $segSeconds;
            $lines[] = sprintf('#EXTINF:%.6f,', $dur);
            $lines[] = sprintf('seg_%05d.ts%s', $i, $sidParam);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Rewrites ffmpeg's in-progress sidecar playlist into the client-facing one.
     *
     * It appends the session's ?sid=...&sub=...&burn=... query suffix to every segment
     * URI. ffmpeg emits bare filenames, and relative URL resolution drops the manifest's
     * own query string, so those would resolve to the wrong session directory once
     * served. When the encode is unfinished it pads the remaining duration with a naive
     * uniform guess, so the player still shows the full seekable range.
     *
     * When $priorPlaylistContent holds the playlist last served to the player, its
     * segments are merged in for any index the sidecar does not cover, and the sidecar's
     * entries win where both carry the same index. A seek-restart launches a new ffmpeg
     * process whose sidecar covers only segments from the restart point onward, and a
     * live manifest that renumbers itself rather than extending what the player already
     * reconciled is a discontinuity most players mishandle. Carrying the accurate prefix
     * forward keeps the playlist one continuous growing timeline.
     *
     * -c:v copy runs many times faster than realtime, so ffmpeg's sidecar already carries
     * real keyframe-accurate durations for whatever it has finished, usually most or all
     * of the file within moments of playback starting. Both playlists are tiny, so
     * calling this on every request improves accuracy as encoding progresses without ever
     * blocking on a dedicated full-file probe.
     *
     * @param array{idx: int, seek: float}|null $restartAnchor Where the most recent
     *   seek-restart begins: its first segment index and that segment's true media start
     *   time. It makes the declared timeline agree with the segments' real timestamps.
     * @param list<int>|null $onDiskIndexes Segment indices whose .ts files exist, which
     *   is the ground truth for which declared durations are real and which are guesses.
     *   The anchor absorption may rewrite a guess and never rewrites a real duration.
     */
    public function buildClientPlaylist(string $sidecarContent, float $totalDuration, string $sidParam, int $segSeconds, ?string $priorPlaylistContent = null, ?array $restartAnchor = null, ?array $onDiskIndexes = null): string
    {
        $sidecar = $this->parsePlaylistSegments($sidecarContent);

        /** @var array<int, float> $byIndex */
        $byIndex = [];
        if ($priorPlaylistContent !== null) {
            foreach ($this->parsePlaylistSegments($priorPlaylistContent)['segments'] as $idx => $duration) {
                $byIndex[$idx] = $duration;
            }
        }
        // Sidecar entries are authoritative for any index they cover. A restart's fresh
        // encode supersedes whatever a prior entry said about that index, guessed or
        // stale.
        foreach ($sidecar['segments'] as $idx => $duration) {
            $byIndex[$idx] = $duration;
        }

        $maxRealIndex = $byIndex === [] ? -1 : max(array_keys($byIndex));

        // Which indices are guesses rather than real encoded durations. The playlist
        // cannot tell, because a naive filler comes back through $priorPlaylistContent
        // looking like a real entry. The segment files on disk are the ground truth: an
        // index with no file was never encoded, so its declared duration is safe to
        // rewrite. Without $onDiskIndexes the fallback is absence from the merged map.
        $onDisk = $onDiskIndexes !== null ? array_flip($onDiskIndexes) : null;
        $isGuess = static function (int $i) use ($onDisk, $byIndex): bool {
            return $onDisk !== null ? !isset($onDisk[$i]) : !isset($byIndex[$i]);
        };

        // Provisional durations, merged real values where known and a naive grid guess
        // elsewhere.
        /** @var array<int, float> $durations */
        $durations = [];
        $hasGap = false;
        for ($i = 0; $i <= $maxRealIndex; $i++) {
            $durations[$i] = $byIndex[$i] ?? (float) $segSeconds;
            if ($isGuess($i)) {
                $hasGap = true;
            }
        }

        // Restart-anchor gap absorption. A seek-restart's first segment carries real
        // source timestamps under -copyts, starting at the keyframe it seeked to, while
        // its declared start is the cumulative sum of everything before it, including
        // the guesses filling the never-encoded gap. A mismatch of up to several seconds
        // leaves an appended segment not covering its declared window, which wedges
        // Shaka's fetch bookkeeping: playback stops at the buffered end and no further
        // segment is requested. The anchor records where the restart begins, and the
        // guess run directly before it is stretched or shrunk so the cumulative time at
        // the anchor index equals its true start. Declared time then equals PTS for the
        // whole restart region.
        $anchorIdx = $restartAnchor !== null ? $restartAnchor['idx'] : null;
        if ($anchorIdx !== null && $anchorIdx > 0 && $anchorIdx <= $maxRealIndex && $isGuess($anchorIdx - 1)) {
            $gapStart = $anchorIdx - 1;
            while ($gapStart > 0 && $isGuess($gapStart - 1)) {
                $gapStart--;
            }
            $beforeGap = 0.0;
            for ($i = 0; $i < $gapStart; $i++) {
                $beforeGap += $durations[$i];
            }
            $gapTotal = ($restartAnchor['seek'] ?? 0.0) - $beforeGap;
            if ($gapTotal > 0.0) {
                $gapFillDuration = $gapTotal / ($anchorIdx - $gapStart);
                for ($i = $gapStart; $i < $anchorIdx; $i++) {
                    $durations[$i] = $gapFillDuration;
                }
            }
        }

        // A large forward seek-restart lands well past whatever the original sequential
        // encode had reached, so a gap between the retained prefix and the restart's
        // segments is the common case. Filling the gap with a guess, rather than stopping
        // at it, lets the restart's own segments, the ones the player is about to watch,
        // carry their real durations instead of losing that accuracy whenever anything
        // unencoded precedes them.
        $segLines = [];
        $coveredDuration = 0.0;
        $maxEmittedDuration = (float) $segSeconds;
        for ($i = 0; $i <= $maxRealIndex; $i++) {
            $duration = $durations[$i];
            $maxEmittedDuration = max($maxEmittedDuration, $duration);
            $segLines[] = sprintf('#EXTINF:%.6f,', $duration);
            $segLines[] = sprintf('seg_%05d.ts%s', $i, $sidParam);
            $coveredDuration += $duration;
        }

        // Always emit a canonical header rather than reusing the sidecar's. A
        // seek-restart's sidecar carries the restart's own numbering, such as
        // #EXT-X-MEDIA-SEQUENCE:328, and its EVENT playlist type. Copying that in front
        // of a merged list still beginning at seg_00000 renumbers the whole timeline
        // under the player mid-playback. TARGETDURATION must be at least the largest
        // EXTINF emitted, and a keyframe-aligned segment of a long-GOP source or a
        // stretched gap filler can far exceed the nominal grid.
        $lines = [
            '#EXTM3U',
            '#EXT-X-VERSION:3',
            '#EXT-X-TARGETDURATION:' . max($segSeconds, (int) ceil($maxEmittedDuration)),
            '#EXT-X-PLAYLIST-TYPE:VOD',
            '#EXT-X-MEDIA-SEQUENCE:0',
        ];
        foreach ($segLines as $segLine) {
            $lines[] = $segLine;
        }

        if ($sidecar['isComplete']) {
            // The current encode run reached the end of the file, so everything from
            // its first segment onward is accurate. ENDLIST claims the whole file is
            // done, so it is emitted only when no gap precedes that segment. An earlier
            // stretch is still a guess a later request may need to fix.
            if (!$hasGap) {
                $lines[] = '#EXT-X-ENDLIST';
            }
        } else {
            $remaining = $totalDuration - $coveredDuration;
            if ($remaining > 0) {
                $nextIndex = $maxRealIndex + 1;
                $numTailSegments = (int) ceil($remaining / $segSeconds);
                for ($i = 0; $i < $numTailSegments; $i++) {
                    $dur = ($i === $numTailSegments - 1)
                        ? ($remaining - ($numTailSegments - 1) * $segSeconds)
                        : (float) $segSeconds;
                    $lines[] = sprintf('#EXTINF:%.6f,', $dur);
                    $lines[] = sprintf('seg_%05d.ts%s', $nextIndex + $i, $sidParam);
                }
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * A guessed playlist with spare segments after its last one.
     *
     * A restart numbers its segments from the one that was asked for, but it begins at the keyframe
     * before that one's time. So close to the end of the file it can write more segments than the
     * guess still has names for, and a player that has taken the last name ends the video there,
     * before its real end. The server marks the real last segment, so the rest is never asked for.
     */
    public function withSpareSegments(string $playlist, string $sidParam): string
    {
        $segments = $this->parsePlaylistSegments($playlist)['segments'];
        $next = $segments === [] ? 0 : max(array_keys($segments)) + 1;
        $lines = [];
        for ($i = $next; $i < $next + self::SPARE_SEGMENTS; $i++) {
            $lines[] = sprintf('#EXTINF:%.6f,', self::SPARE_SECONDS);
            $lines[] = sprintf('seg_%05d.ts%s', $i, $sidParam);
        }

        return rtrim($playlist, "\n") . "\n" . implode("\n", $lines) . "\n";
    }

    /**
     * The segments a playlist lists, each with how long it plays, and whether the list is finished.
     *
     * @return array{durations: array<int, float>, isFinished: bool}
     */
    public function listedSegments(string $playlistContent): array
    {
        $parsed = $this->parsePlaylistSegments($playlistContent);

        return ['durations' => $parsed['segments'], 'isFinished' => $parsed['isComplete']];
    }

    /**
     * Diagnostic helper tagged [sync-debug]. Returns the cumulative start time a playlist
     * declares for $segIdx, the sum of every EXTINF before it, with a missing index
     * assumed to be the naive $segSeconds grid guess as buildClientPlaylist() assumes.
     *
     * That is the position the player maps seg_$segIdx to. Comparing it against the real
     * keyframe time a seek-restart encodes from measures the offset by which video leads
     * or lags the absolute-timestamped subtitle cues.
     */
    public function playlistDeclaredStartTime(string $playlistContent, int $segIdx, int $segSeconds = 4): float
    {
        $segments = $this->parsePlaylistSegments($playlistContent)['segments'];
        $start = 0.0;
        for ($i = 0; $i < $segIdx; $i++) {
            $start += $segments[$i] ?? (float) $segSeconds;
        }
        return $start;
    }

    /**
     * The inverse of playlistDeclaredStartTime(). Returns the segment index whose
     * declared [start, start+duration) window contains $time on the playlist's
     * cumulative-EXTINF timeline. An index the playlist does not cover is assumed to be
     * the naive $segSeconds grid guess, as buildClientPlaylist() assumes.
     *
     * A seek-restart resolves index against time through this timeline, the one the
     * player navigates by, and not through the naive idx*4 grid. Once real
     * keyframe-aligned durations are merged in the two drift apart without bound,
     * measured at 31 s on a long-GOP source, which puts a grid-based restart half a
     * minute from what the player asked for.
     */
    public function playlistIndexForTime(string $playlistContent, float $time, int $segSeconds = 4): int
    {
        if ($time <= 0) {
            return 0;
        }
        $segments = $this->parsePlaylistSegments($playlistContent)['segments'];
        $start = 0.0;
        for ($i = 0; $i < 100000; $i++) {
            $duration = $segments[$i] ?? (float) $segSeconds;
            if ($time < $start + $duration) {
                return $i;
            }
            $start += $duration;
        }
        return (int) floor($time / $segSeconds);
    }

    /**
     * Decides whether a missing segment request needs a fresh encode restart at that
     * position, or whether the running ffmpeg process reaches it if given more time.
     *
     * Only a request just beyond the last segment on disk is one the active process
     * reaches by itself. Everything else needs a restart, because nothing running will
     * produce it: a request before the earliest retained segment, one well beyond the
     * active encode's reach, or one inside a gap between two disjoint ranges that both
     * exist, which happens because a restart's segments can start well past where a
     * superseded encode had reached.
     */
    public function shouldRestartForMissingSegment(int $requestedSegIdx, int $lastExistingIdx): bool
    {
        $closeToActiveEncode = $requestedSegIdx > $lastExistingIdx && $requestedSegIdx <= $lastExistingIdx + 3;
        return !$closeToActiveEncode;
    }

    /**
     * Finds how far a seek-restart may clear stale segments from $restartStartIdx, up to
     * but excluding the next existing segment at or after it.
     *
     * A restart landing before an unrelated later range must not sweep everything from
     * $restartStartIdx onward. A gap-restart can land before segments an earlier,
     * superseded restart produced, and that range is real content the new restart never
     * overlaps, so deleting it would force needless re-encoding.
     *
     * Returns null when nothing at or after $restartStartIdx exists, because nothing
     * needs clearing.
     *
     * @param list<int> $existingIndexes
     */
    public function findStaleSegmentDeletionBound(int $restartStartIdx, array $existingIndexes): ?int
    {
        $bound = null;
        foreach ($existingIndexes as $idx) {
            if ($idx >= $restartStartIdx && ($bound === null || $idx < $bound)) {
                $bound = $idx;
            }
        }
        return $bound;
    }

    /**
     * Parses an m3u8 playlist, either ffmpeg's sidecar output or a previously served
     * client playlist, into its header lines and a segment-index to duration map. A
     * query suffix on a segment filename is stripped, so re-merging does not double it.
     *
     * @return array{headerLines: list<string>, segments: array<int, float>, isComplete: bool}
     */
    private function parsePlaylistSegments(string $content): array
    {
        $rawLines = preg_split('/\r?\n/', trim($content)) ?: [];
        $isComplete = false;
        $headerLines = [];
        $segments = [];
        $pendingDuration = null;

        foreach ($rawLines as $line) {
            if ($line === '#EXT-X-ENDLIST') {
                $isComplete = true;
                continue;
            }
            if (str_starts_with($line, '#EXTINF:')) {
                if (preg_match('/^#EXTINF:([0-9.]+),/', $line, $m)) {
                    $pendingDuration = (float) $m[1];
                }
                continue;
            }
            if ($pendingDuration !== null && $line !== '' && !str_starts_with($line, '#')) {
                if (preg_match('/seg_(\d+)\.ts/', $line, $im)) {
                    $segments[(int) $im[1]] = $pendingDuration;
                }
                $pendingDuration = null;
                continue;
            }
            if ($line !== '' && str_starts_with($line, '#')) {
                $headerLines[] = $line;
            }
        }

        return ['headerLines' => $headerLines, 'segments' => $segments, 'isComplete' => $isComplete];
    }
}
