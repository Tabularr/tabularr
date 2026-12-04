<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Core\Utils\Cast;

/**
 * What an HLS session does with the source's video stream.
 *
 * The default is {@see self::Copy}, which remuxes the video untouched and lets the
 * browser decode it. That is free, and it is right whenever the browser can decode what
 * the file contains.
 *
 * It is not always right. A library of x265 files handed to a browser with no HEVC
 * decoder produces `Shaka Error 4032`, CONTENT_UNSUPPORTED_BY_BROWSER, on every title,
 * because the player discards every variant as unplayable before it decodes a frame.
 * Nothing in the logs looks wrong, since ffmpeg starts and segments are written and
 * served. Measured on a Windows VM whose browser plays H.264 and has no HEVC decoder.
 *
 * The `H264*` cases answer that, and the decision belongs to the client, because only
 * the browser knows what it can decode and the same file is playable on one machine and
 * not on the next. It arrives as `?vcodec=…` and is part of the session's identity, so
 * two browsers watching the same file do not share a directory when one of them asked
 * for a re-encode or for a different size of one.
 *
 * The size is part of the mode rather than a second parameter. A 4K HEVC film re-encoded
 * at source resolution is the most expensive thing this app can be asked to do, and on a
 * NAS the encoder falls behind playback and the session dies of its own timeouts.
 * Capping the height is what makes that file watchable, and it is the same trade the PGS
 * burn-in offers in {@see HlsFfmpegCommandBuilder::BITMAP_BURN_PREVIEW}. The cap rides in
 * the enum because the segments on disk differ, so the directory and the playlist URIs
 * differ too, and everything that keys a session already derives from
 * {@see self::urlValue()}.
 */
enum HlsVideoMode: string
{
    /** Remux the source video stream untouched. Free, and the default. */
    case Copy = 'copy';

    /** Re-encode video to H.264 at the source's own resolution. */
    case H264 = 'h264';

    /** Re-encode to H.264, capped at 1080 lines. */
    case H264At1080 = 'h264_1080';

    /** Re-encode to H.264, capped at 720 lines. */
    case H264At720 = 'h264_720';

    /** Re-encode to H.264, capped at 480 lines, the cheapest mode that still plays. */
    case H264At480 = 'h264_480';

    /**
     * The mode a `vcodec` query parameter asks for.
     *
     * Anything unrecognized falls back to {@see self::Copy}, because a typo must not
     * commit the server to an expensive encode.
     */
    public static function fromRequestValue(mixed $raw): self
    {
        return self::tryFrom(strtolower(trim(Cast::toString($raw ?? '')))) ?? self::Copy;
    }

    /**
     * The re-encoding mode that caps output at the given resolution preference:
     * `source`, `1080p`, `720p` or `480p` as stored in `ui.player_transcode_resolution`.
     *
     * An unrecognized preference means "do not shrink it" rather than a guessed size. A
     * wrong guess would degrade every conversion on the install with nothing on screen
     * to say why.
     */
    public static function h264For(mixed $resolutionPreference): self
    {
        return match (strtolower(trim(Cast::toString($resolutionPreference ?? '')))) {
            '1080p' => self::H264At1080,
            '720p'  => self::H264At720,
            '480p'  => self::H264At480,
            default => self::H264,
        };
    }

    /** Whether the video stream is re-encoded rather than passed through. */
    public function reencodes(): bool
    {
        return $this !== self::Copy;
    }

    /**
     * The height the output is capped at, or null for "leave the resolution alone".
     *
     * A cap, not a target. A 480p source asked for at most 720 lines is not upscaled.
     */
    public function maxHeight(): ?int
    {
        return match ($this) {
            self::H264At1080 => 1080,
            self::H264At720  => 720,
            self::H264At480  => 480,
            default          => null,
        };
    }

    /**
     * The part this mode contributes to a session key and to segment URIs. It is empty
     * for {@see self::Copy}, so a copy session's path and playlist carry no mode
     * segment.
     */
    public function urlValue(): string
    {
        return $this->reencodes() ? $this->value : '';
    }
}
