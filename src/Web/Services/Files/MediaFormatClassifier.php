<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

/**
 * Classifies audio/subtitle formats for browser compatibility.
 *
 * Stateless, and registered as a DI singleton.
 */
final class MediaFormatClassifier
{
    /**
     * Audio codecs that browsers can typically play directly.
     *
     * @var list<string>
     */
    public const array ALLOWED_AUDIO_CODECS = ['AAC', 'MP3', 'MPEG Audio', 'Opus', 'Vorbis', 'FLAC', 'PCM'];

    /**
     * Subtitle format substrings ffmpeg can extract and convert to VTT for browser
     * playback. Any format matching none of these is treated as bitmap-based, such as
     * PGS or VobSub, and marked unsupported.
     *
     * @var list<string>
     */
    public const array TEXT_SUBTITLE_FORMATS = [
        'SRT',
        'ASS',
        'SSA',
        'WebVTT',
        'VTT',
        'SubRip',
        'SubStation Alpha',
        'UTF-8',
        'Timed Text', // MP4 tx3g/mov_text style subtitles
        'tx3g',
        'mov_text',
    ];

    /** Returns true if the given audio format string requires server-side transcoding. */
    public function isIncompatibleAudioFormat(string $fmt): bool
    {
        foreach (self::ALLOWED_AUDIO_CODECS as $allowed) {
            if (stripos($fmt, $allowed) !== false) {
                return false;
            }
        }
        return true;
    }

    /** Returns true if the given subtitle format string is text-based and can be converted to VTT. */
    public function isTextSubtitleFormat(string $fmt): bool
    {
        foreach (self::TEXT_SUBTITLE_FORMATS as $allowed) {
            if (stripos($fmt, $allowed) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * An RFC 6381 media type the client puts to `MediaSource.isTypeSupported()` to find
     * out whether this browser, on this machine, can decode the file's video.
     *
     * The server cannot answer that itself. The same x265 file plays on a desktop with a
     * GPU and fails inside a VM running the identical browser build, because HEVC
     * decoding is a hardware capability there. The server's job is to name the codec
     * precisely enough for the question to mean something.
     *
     * The type names `video/mp4` rather than the `video/mp2t` the HLS segments are. No
     * browser implements MPEG-TS in Media Source Extensions, so the player transmuxes
     * segments to fragmented MP4 and the MP4 form is what has to be decodable. Testing
     * the TS form would report "no" for every codec.
     *
     * Bit depth is part of the answer. Main and Main 10 are separate HEVC profiles with
     * separate hardware support, and this library is mostly 10-bit, so a probe asking
     * about 8-bit Main would answer "supported" on a machine that can play no file in it.
     *
     * Returns null for a format this cannot name, meaning an empty string or something
     * neither the list below nor a reader would recognize. Null means no opinion, not a
     * claim that playback will fail, and a caller reading it changes nothing.
     *
     * A codec that is known and known to be undecodable gets a type rather than a null.
     * MPEG-4 Visual, MPEG-1 and MPEG-2 video and VC-1 have no Media Source Extensions
     * support in any browser, so naming them gets a truthful "no" from the probe and the
     * file is re-encoded, which is the only way it plays. Left as null they would be
     * stream-copied into the `Shaka Error 4032` this method exists to prevent.
     */
    public function browserVideoMimeType(?string $format, ?string $formatProfile = null, ?int $bitDepth = null): ?string
    {
        $fmt = strtoupper(trim((string) $format));
        if ($fmt === '') {
            return null;
        }

        // "Main 10" in the profile is the authority when present, and bit depth is the
        // fallback, because many records carry one without the other.
        $isTenBit = ($bitDepth !== null && $bitDepth >= 10)
            || stripos((string) $formatProfile, '10') !== false;

        if (str_contains($fmt, 'HEVC') || str_contains($fmt, 'H.265') || str_contains($fmt, 'H265')) {
            // Main 10 at L4.0 and Main at L3.1 are representative levels. A decoder
            // that refuses the level but supports the profile is rare next to one that
            // has no HEVC at all, which is the case this exists for.
            return $isTenBit
                ? 'video/mp4; codecs="hvc1.2.4.L120.B0"'
                : 'video/mp4; codecs="hvc1.1.6.L93.B0"';
        }

        if (str_contains($fmt, 'AVC') || str_contains($fmt, 'H.264') || str_contains($fmt, 'H264')) {
            // High 10 is a different answer from High. Browsers decode 8-bit H.264
            // universally and 10-bit almost never.
            return $isTenBit
                ? 'video/mp4; codecs="avc1.6E0028"'
                : 'video/mp4; codecs="avc1.640028"';
        }

        if (str_contains($fmt, 'AV1')) {
            return $isTenBit
                ? 'video/mp4; codecs="av01.0.05M.10"'
                : 'video/mp4; codecs="av01.0.05M.08"';
        }

        if (str_contains($fmt, 'VP9')) {
            return $isTenBit
                ? 'video/mp4; codecs="vp09.02.10.10"'
                : 'video/mp4; codecs="vp09.00.10.08"';
        }

        if (str_contains($fmt, 'VP8')) {
            return 'video/webm; codecs="vp8"';
        }

        // Known, and known to be undecodable in Media Source Extensions. Every browser
        // answers "no" to these, and that truthful no is what routes the file through
        // the H.264 re-encode instead of a stream copy the player cannot use.
        //
        // MPEG-4 Visual is checked first because "MPEG" alone would swallow it.
        if (str_contains($fmt, 'MPEG-4 VISUAL') || str_contains($fmt, 'XVID') || str_contains($fmt, 'DIVX')) {
            // Object type 0x20, Simple Profile. The shape of the string matters more
            // than the profile digits, because nothing decodes any of them.
            return 'video/mp4; codecs="mp4v.20.9"';
        }

        if (str_contains($fmt, 'MPEG VIDEO') || str_contains($fmt, 'MPEG-1') || str_contains($fmt, 'MPEG-2')) {
            // Object type 0x61, MPEG-2 Main Profile. mediainfo spells both MPEG-1 and
            // MPEG-2 as "MPEG Video" and distinguishes them only in the profile.
            return 'video/mp4; codecs="mp4v.61"';
        }

        if (str_contains($fmt, 'VC-1') || str_contains($fmt, 'VC1')) {
            return 'video/mp4; codecs="vc-1"';
        }

        // Chrome and Edge 157 play an Ogg Theora file's sound with no picture, and Firefox
        // 160 refuses Ogg video. HLS cannot carry Theora either, so only the H.264
        // conversion shows it.
        if (str_contains($fmt, 'THEORA')) {
            return 'video/ogg; codecs="theora"';
        }

        // Anything else is unknown, including a raw container codec ID such as
        // `V_QUICKTIME` that reached here in place of a format name. Guessing at those
        // would spend an encode on files that may play fine.
        return null;
    }
}
