<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Core\Process\CommandLine;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;

/**
 * Builds the ffmpeg command line that drives an HLS session's background encode.
 *
 * It is a pure function of its arguments and the probed ffmpeg capabilities, with no
 * filesystem, no processes and no state. HlsSessionManager decides when to encode, and
 * this decides how.
 *
 * Option order is part of the contract, because -ss before -i is input seeking and after
 * it is output seeking. The tests freeze the command as an exact argv rather than
 * sampling it with substring assertions. The comments in build() give the reason for
 * each option.
 *
 * Returns a {@see CommandLine} rather than a string, because the segment-filename
 * template `seg_%05d.ts` has to keep a literal `%`, and so does any media path holding
 * one. An argv element needs no quoting for that.
 */
final class HlsFfmpegCommandBuilder
{
    public const string BITMAP_BURN_FULL = 'full';
    public const string BITMAP_BURN_PREVIEW = 'preview';

    /** How many seconds of the file a run writes at full speed before it slows down to its paced rate. */
    public const int UNPACED_SECONDS = 40;

    /**
     * The height {@see self::BITMAP_BURN_PREVIEW} caps its output at.
     *
     * The preview profile exists to make a burn-in cheap enough to scrub through, and
     * most of that saving is in the pixel count rather than in the preset, so the cap is
     * the profile rather than a decoration on it.
     */
    private const int BURN_PREVIEW_MAX_HEIGHT = 480;

    /**
     * How far past a keyframe a stream-copy restart of a Matroska file puts `-ss`.
     *
     * ffmpeg seeks 3/23 s before `-ss` when the video has B-frames, which lands on the
     * keyframe before the one the restart names and shifts every segment number by one.
     */
    private const float MATROSKA_SEEK_MARGIN = 0.131;

    /**
     * A run of a Matroska file whose first keyframe is shown before this many seconds can hold a
     * picture that is decoded before 0, because B-frames move decoding ahead of showing by a few
     * frames. A run that starts later gets no `setts` filter, because ffmpeg 5.1 gives the first
     * picture of such a run a wrong time when the filter is there.
     */
    public const float EARLY_START_SECONDS = 0.25;

    /** The least decode time the {@see trueTimeOptions()} filter gives a packet, in ticks. */
    private const string LEAST_DECODE_TICKS = 'N*ceil(1/(90000*TB))';

    /** How long the pictures of a lead-in take, as a part of the time they span. */
    private const float LEAD_IN_SHARE = 0.005;

    /** The shortest time a lead-in takes, which holds a few seconds of pictures. */
    private const float LEAD_IN_LEAST_SECONDS = 0.02;

    /**
     * The `-hls_time` that cuts at every keyframe.
     *
     * The muxer cuts at a keyframe once the time since the first packet reaches this value
     * times the segment count. Any real keyframe gap exceeds it.
     */
    private const string EVERY_KEYFRAME_HLS_TIME = '0.01';

    /**
     * Puts the decoding parameters of an H.264 track that holds them apart before each keyframe.
     *
     * ffmpeg puts them before an IDR picture alone, but an encoder that uses open GOPs, as many a
     * broadcast and disc does, writes few of those. A segment that starts at another keyframe then
     * holds no parameters, and the player stops there, because it packages each segment on its own.
     */
    private const string PARAMETERS_AT_KEYFRAMES = 'h264_mp4toannexb,dump_extra=freq=keyframe';

    public function __construct(
        private readonly FfmpegCapabilities $ffmpegCapabilities,
        private readonly ToolPathResolver $toolPaths,
    ) {}

    /**
     * Builds the ffmpeg command used by HLS background workers. A given subtitle track
     * is burned into the video, whether it is bitmap or text.
     *
     * Every time here is one of the clock the session plays, which is the file's own clock less
     * $input's shift. With $followsLayout the session serves a {@see HlsSegmentLayout}. The encode
     * cuts at every keyframe, and a re-encode places its keyframes on the layout's grid. A
     * stream-copy restart's $seekTime names the keyframe it starts at. An MP4's session gives its
     * {@see HlsMp4Run} as well, which says where to seek and where to cut. $input says what else
     * is known of the file: whether it is an MKV or a WebM, where its clock starts, and which video
     * track is played.
     */
    public function build(
        string $realFilePath,
        int    $audioTrackIndex,
        string $hlsDir,
        string $playlistPath,
        ?int   $subtitleTrackIndex,
        string $subtitleBurnProfile,
        int    $startNumber = 0,
        ?float $seekTime = null,
        HlsVideoMode $videoMode = HlsVideoMode::Copy,
        bool $followsLayout = false,
        ?HlsMp4Run $mp4Run = null,
        HlsInput $input = new HlsInput(),
    ): CommandLine {
        $reencodes = $subtitleTrackIndex !== null || $videoMode->reencodes();
        $shift = $input->shift;
        // A run that starts at the file's first second can hold a picture whose decode time is
        // below 0, which the true-time filters keep at its own time.
        $startsEarly = ($seekTime ?? $input->firstKeyframe) < self::EARLY_START_SECONDS;
        // ffmpeg opens a file at a time by its first video track, so it opens a file whose first
        // video track is a still picture at that picture's one frame, which is shown at 0. Such a
        // run reads the file from its start at full speed and drops what comes before the time.
        $outputSeek = $seekTime !== null && $seekTime >= self::EARLY_START_SECONDS && ($input->videoTrack ?? 0) > 0
            ? ($reencodes ? $seekTime : $mp4Run->decode ?? $seekTime - self::EARLY_START_SECONDS)
            : null;
        $parts = ['-nostdin'];
        // Pace the encode at a bounded multiple of realtime rather than flat out.
        // Unthrottled, -c:v copy runs at about 100x realtime and saturates the media
        // array for the whole encode. Every filesystem touch blocks during that window,
        // so every segment request does too, the player's request timeouts expire, and
        // playback dies with a network error. 8x realtime keeps the buffer ahead of
        // playback at negligible IO.
        $burst = $this->ffmpegCapabilities->supportsReadrateInitialBurst();
        if ($outputSeek === null || $burst) {
            $parts[] = '-readrate';
            $parts[] = '8.0';
        }
        if ($burst) {
            // Encode the first 40 seconds of content unthrottled, so a fresh start or
            // restart fills the player's buffer within a second or two before settling
            // into the paced rate. Without it a long-GOP source needs several seconds
            // per segment after a seek, longer than the player and the segment-wait
            // loop tolerate.
            $parts[] = '-readrate_initial_burst';
            $parts[] = $outputSeek === null ? (string) self::UNPACED_SECONDS : number_format($outputSeek + self::UNPACED_SECONDS, 3, '.', '');
        }
        if ($seekTime !== null && $seekTime > 0 && $outputSeek === null) {
            if (!$reencodes) {
                // Without -noaccurate_seek, ffmpeg trims the decoded audio stream
                // forward to the exact requested timestamp while the stream-copied
                // video track can only start at the preceding keyframe. The gap
                // between the two, up to a full GOP length, plays out as video leading
                // audio after every seek. Disabling accurate seek lands both streams on
                // the same real position.
                //
                // Only the -c:v copy path below needs it. When the video is re-encoded,
                // for a burned-in subtitle or for a codec the browser cannot decode,
                // accurate seek already trims both streams to the same timestamp.
                $parts[] = '-noaccurate_seek';
                // -ss counts from the first time in the file unless this option makes it a time
                // of the file. A keyframe's time is one, and a file's first time can be above 0,
                // as in a transport stream, or just below it, as the sound of many an MKV is. So
                // the shift goes back onto the keyframe's time.
                $parts[] = '-seek_timestamp';
                $parts[] = '1';
            }
            // A re-encode's -ss counts from the first time in the file, which is where a shifted
            // clock starts, so it needs no shift added.
            $parts[] = '-ss';
            $parts[] = match (true) {
                $reencodes              => number_format($seekTime, 3, '.', ''),
                $mp4Run?->seek !== null => number_format($mp4Run->seek, 6, '.', ''),
                $input->isMatroska      => number_format($seekTime + $shift + self::MATROSKA_SEEK_MARGIN, 3, '.', ''),
                default                 => number_format($seekTime + $shift, 3, '.', ''),
            };
        }
        // ffmpeg seeks the file by its first video track, and a still picture before the film has
        // a single keyframe at 0, so the tracks before the one that plays are left out of the input.
        for ($track = 0; $track < ($input->videoTrack ?? 0); $track++) {
            $parts[] = '-discard:v:' . $track;
            $parts[] = 'all';
        }
        $parts[] = '-i';
        $parts[] = WindowsLongPath::forToolArgument($realFilePath);
        if ($outputSeek !== null) {
            // A copied video starts at the first keyframe decoded at or after the time, which is the
            // keyframe the run starts at, and the offset puts back the time the seek takes off, so
            // the run keeps the session's clock.
            $time = number_format($outputSeek, 6, '.', '');
            array_push($parts, '-ss', $time, '-output_ts_offset', $time);
        }

        if ($subtitleTrackIndex !== null) {
            // Burn the selected subtitle stream onto the video, which is what makes a
            // bitmap subtitle displayable.
            $parts[] = '-filter_complex';
            $overlayFilter = '[0:v:' . ($input->videoTrack ?? 0) . '][0:s:' . $subtitleTrackIndex . ']overlay';
            // The video mode's cap applies here as well as on the pass-through branch
            // below. Burning subtitles already re-encodes the video, so without the cap
            // a session that asked for 720p and then turned a PGS track on gets a
            // full-size encode under a directory name promising otherwise. That is the
            // most expensive thing this app can do, on the HEVC-with-PGS files most
            // likely to need burning.
            $burnMaxHeight = $this->effectiveMaxHeight(
                $subtitleBurnProfile === self::BITMAP_BURN_PREVIEW,
                $videoMode,
            );
            if ($burnMaxHeight !== null) {
                // The comma before `scale` separates two filters and stays bare. The
                // one inside `min()` is an argument and has to be escaped, or the
                // filtergraph parser splits the expression in half.
                $overlayFilter .= ',' . $this->scaleFilter($burnMaxHeight);
            }
            $parts[] = $overlayFilter . '[vsub]';
            $parts[] = '-map';
            $parts[] = '[vsub]';
            $parts[] = '-map';
            $parts[] = self::audioMap($audioTrackIndex);
            $parts[] = '-c:v';
            $parts[] = 'libx264';
            $parts[] = '-preset';
            $parts[] = $subtitleBurnProfile === self::BITMAP_BURN_PREVIEW ? 'superfast' : 'veryfast';
            $parts[] = '-crf';
            $parts[] = $subtitleBurnProfile === self::BITMAP_BURN_PREVIEW ? '29' : '23';
            $parts[] = '-pix_fmt';
            $parts[] = 'yuv420p';
            if ($followsLayout) {
                array_push($parts, ...$this->gridKeyframeOptions());
            }
            if ($startsEarly) {
                array_push($parts, ...$this->encodedTrueTimeOptions());
            }
            $parts[] = '-c:a';
            $parts[] = 'aac';
            $parts[] = '-b:a';
            $parts[] = '192k';
            $parts[] = '-ac';
            $parts[] = '2';
        } else {
            // The film's own track, which a file with a picture before it does not hold first. A
            // file whose video tracks are all pictures plays its sound alone.
            if ($input->videoTrack !== null) {
                $parts[] = '-map';
                $parts[] = '0:v:' . $input->videoTrack . '?';
            }
            $parts[] = '-map';
            $parts[] = self::audioMap($audioTrackIndex);
            if ($videoMode->reencodes()) {
                // The browser reported that it cannot decode the source codec. See
                // HlsVideoMode. The encoder settings match the burn-in branch above for
                // the same reasons: veryfast keeps a 1080p encode near realtime, and
                // yuv420p is what browsers decode. This path exists mostly for 10-bit
                // HEVC, and H.264 High 10 is no more playable than HEVC was, so the
                // pixel format matters here rather than being incidental.
                //
                // Color is left alone. A 10-bit HDR source flattened to 8-bit SDR looks
                // washed out, and tone mapping costs more than the encode itself.
                $maxHeight = $this->effectiveMaxHeight(false, $videoMode);
                if ($maxHeight !== null) {
                    $parts[] = '-vf';
                    $parts[] = $this->scaleFilter($maxHeight);
                }
                $parts[] = '-c:v';
                $parts[] = 'libx264';
                $parts[] = '-preset';
                $parts[] = 'veryfast';
                $parts[] = '-crf';
                $parts[] = '23';
                $parts[] = '-pix_fmt';
                $parts[] = 'yuv420p';
                if ($followsLayout) {
                    array_push($parts, ...$this->gridKeyframeOptions());
                }
                if ($startsEarly && $input->videoTrack !== null) {
                    array_push($parts, ...$this->encodedTrueTimeOptions());
                }
            } else {
                $parts[] = '-c:v';
                $parts[] = 'copy';
                // A shifted file's first second is 0 too, so any container gets the filters there.
                $first = $input->parametersApart ? self::PARAMETERS_AT_KEYFRAMES : '';
                if ($mp4Run !== null) {
                    array_push($parts, ...self::trueTimeOptions($mp4Run->startsEarly, $mp4Run->leadIn, $mp4Run->start, $first));
                } elseif (($input->isMatroska || $shift !== 0.0) && $startsEarly) {
                    array_push($parts, ...self::trueTimeOptions($input->videoTrack !== null, 0.0, 0.0, $first));
                } elseif ($first !== '') {
                    array_push($parts, '-bsf:v', $first);
                }
            }
            $parts[] = '-c:a';
            $parts[] = 'aac';
            $parts[] = '-b:a';
            $parts[] = '192k';
            $parts[] = '-ac';
            $parts[] = '2';
            $parts[] = '-sn';
        }

        // -copyts preserves the source's absolute timestamps in the output segments,
        // and dropping the mpegts muxer's default 1.4 s mux delay makes segment PTS
        // equal source time. That holds for the initial encode, which starts near 0, and
        // for a seek restart, which starts at the seeked-to keyframe's real position.
        // Subtitle cues live on the source's absolute timeline and the player runs with
        // hls.sequenceMode=false, so MSE places content by these PTS and the media
        // timestamps rather than playlist EXTINF arithmetic are the authority for sync.
        //
        // Without -copyts, `-ss` before `-i` rebases output to near 0, which pins a
        // seek-restarted encode's content to the playlist's naive 4 s grid position. That
        // is up to a GOP away from the real keyframe landing point, and the subtitles
        // desync after a seek.
        //
        // A file whose clock starts far from 0 is played from 0, as every player shows it and as
        // ffmpeg reads out its subtitles: -start_at_zero takes the file's first time off every time.
        $parts[] = '-copyts';
        if ($shift !== 0.0) {
            $parts[] = '-start_at_zero';
        }
        $parts[] = '-muxdelay';
        $parts[] = '0';
        $parts[] = '-muxpreload';
        $parts[] = '0';
        $parts[] = '-af';
        $parts[] = 'aresample=async=1';
        $parts[] = '-f';
        $parts[] = 'hls';
        // A session with a layout cuts at every keyframe, which are the layout's starts.
        // Without one the muxer groups keyframes into segments of at least 4 s.
        $parts[] = '-hls_time';
        $parts[] = match (true) {
            $mp4Run !== null && !$reencodes => $mp4Run->cutSeconds,
            $followsLayout                  => self::EVERY_KEYFRAME_HLS_TIME,
            default                         => '4',
        };
        $parts[] = '-hls_list_size';
        $parts[] = '0';
        $parts[] = '-hls_flags';
        $parts[] = 'independent_segments';
        // An event playlist rather than a vod one. ffmpeg writes a vod-type playlist
        // only when the encode finishes, so the sidecar does not exist while encoding
        // and the merge that swaps the naive uniform 4 s duration guesses for real
        // keyframe-aligned ones never runs. An event-type playlist is appended after
        // every completed segment and ends with ENDLIST, which is what the per-request
        // merge needs.
        $parts[] = '-hls_playlist_type';
        $parts[] = 'event';
        if ($startNumber > 0) {
            $parts[] = '-start_number';
            $parts[] = (string) $startNumber;
        }
        $parts[] = '-hls_segment_filename';
        $parts[] = $hlsDir . DIRECTORY_SEPARATOR . 'seg_%05d.ts';
        $parts[] = $playlistPath;

        return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->withAll($parts);
    }

    /**
     * The filters that keep copied segments at the times the file gives their pictures and sound.
     *
     * A muxer takes no time below 0, so ffmpeg moves the whole run later when it meets one, which
     * a run from the start of the file always does: the first picture of a video with B-frames is
     * decoded before 0, and the first AAC packet holds a little silence from before it. The first
     * filter raises a decode time to the number of its packet, in ticks no shorter than those of
     * a segment's 90 kHz clock, so no two of them come out the same. The second one drops the
     * sound before the run's start, so the muxer also counts its cuts from the video.
     *
     * A lead-in is the pictures before 0 that the first shown one is decoded from. They keep their
     * order and share a moment at the start, which {@see LEAD_IN_SHARE} and
     * {@see LEAD_IN_LEAST_SECONDS} set, and the picture that belongs at 0 comes right after them.
     *
     * Only a run whose first picture can be decoded before 0 gets the first filter, and the filter
     * keeps the clock of the file. ffmpeg 5.1 can change the clock of an MP4's stream after the
     * first packet, which the filter holds back, and it takes the filter's `time_base` option for
     * the packets and not for the muxer. Either puts pictures at wrong times. An AVI never gets the
     * filter, because its packets carry no display time for it to keep.
     *
     * @param bool $startsEarly whether the run's first picture can be decoded before 0
     * @param float $leadIn how long before 0 the first picture is, which an MP4's edit list hides
     * @param float $start the time of the run's first segment, before which no sound is kept
     * @param string $first the filter the video's packets pass before these, or '' for none
     * @return list<string>
     */
    private static function trueTimeOptions(bool $startsEarly, float $leadIn, float $start, string $first = ''): array
    {
        $least = self::LEAST_DECODE_TICKS;
        $time = 'PTS';
        if ($leadIn > 0.0) {
            $share = max(self::LEAD_IN_LEAST_SECONDS, self::LEAD_IN_SHARE * $leadIn);
            // A tenth of the moment stays free for the order the pictures are decoded in.
            $time = sprintf('if(lt(PTS\,0)\,(0.1*%1$.6f+(PTS-STARTPTS)*TB*%2$.6f)/TB\,max(PTS\,%1$.6f/TB))', $share, 0.9 * $share / $leadIn);
        }

        $filters = array_filter([$first, $startsEarly ? 'setts=pts=max(' . $time . '\,' . $least . '):dts=max(DTS\,' . $least . ')' : '']);

        return [
            ...($filters !== [] ? ['-bsf:v', implode(',', $filters)] : []),
            '-bsf:a',
            'noise=drop=lt(pts*tb\,' . sprintf('%.6f', $start) . ')',
        ];
    }

    /**
     * The filters that keep an encoded run at the times of its source, for a run from the file's
     * first second.
     *
     * The B-frames of libx264 put the decode time of its first pictures below 0 as a copied
     * video's do, and the AAC encoder's first packet holds a little silence from before 0, so
     * ffmpeg would move the whole run later by two or three frames. The encoder counts in ticks of
     * a segment's 90 kHz clock rather than in frames, so that the least decode time the filter
     * gives a packet is one such tick, as for a copied video, and not a frame, which would put a
     * decode time after the time its picture is shown. Each frame keeps its own time, because
     * ffmpeg would otherwise fill that clock with 90,000 frames a second.
     *
     * @return list<string>
     */
    private function encodedTrueTimeOptions(): array
    {
        return [
            '-enc_time_base:v', '1:90000',
            $this->ffmpegCapabilities->supportsFpsMode() ? '-fps_mode:v' : '-vsync', 'passthrough',
            ...self::trueTimeOptions(true, 0.0, 0.0),
        ];
    }

    /**
     * The audio track a session plays. The first one is optional, because a video without sound has
     * none and plays without it. A later one is asked for by a person who saw it, so a file that no
     * longer holds it fails rather than plays without sound.
     */
    private static function audioMap(int $audioTrackIndex): string
    {
        return '0:a:' . $audioTrackIndex . ($audioTrackIndex === 0 ? '?' : '');
    }

    /**
     * The encoder options that put a keyframe on the first frame of each grid step and
     * nowhere else, so the cuts land on {@see HlsSegmentLayout::grid()}.
     *
     * The expression reads the absolute frame time, so a restart keeps the same grid.
     *
     * @return list<string>
     */
    private function gridKeyframeOptions(): array
    {
        $step = HlsSegmentLayout::GRID_SECONDS;

        return [
            '-force_key_frames',
            'expr:if(isnan(prev_forced_t),1,gte(t,' . $step . '*floor(prev_forced_t/' . $step . ')+' . $step . '))',
            '-sc_threshold',
            '0',
            '-g',
            '100000',
        ];
    }

    /**
     * The height this encode's output is capped at, or null for "leave the resolution
     * alone".
     *
     * A cap, never a target. `min(ih,N)` leaves anything already smaller alone, so a
     * 360p source asked for at 480 is not upscaled into something that looks worse than
     * it started.
     *
     * Two caps can be in force at once, the burn-in preview profile's and the one the
     * viewer chose for the conversion, and the tighter of them wins. Both exist to spend
     * less, so the smaller agrees with both, while the larger would overrule whichever
     * one the person was looking at when they chose it.
     */
    private function effectiveMaxHeight(bool $burnsPreviewProfile, HlsVideoMode $videoMode): ?int
    {
        $caps = array_filter(
            [$burnsPreviewProfile ? self::BURN_PREVIEW_MAX_HEIGHT : null, $videoMode->maxHeight()],
            static fn(?int $cap): bool => $cap !== null,
        );

        return $caps === [] ? null : min($caps);
    }

    /**
     * The scale filter that caps output height, shared by the burn-in filtergraph and
     * the plain `-vf` path so the expression exists once.
     *
     * `-2` keeps the width even, which H.264 chroma requires, while holding the aspect
     * ratio. The comma inside `min()` is escaped because a filtergraph is split on
     * commas before its filters are parsed.
     */
    private function scaleFilter(int $maxHeight): string
    {
        return 'scale=-2:min(ih\,' . $maxHeight . ')';
    }
}
