<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * Which file extensions the in-app preview modal can actually open, server-side.
 *
 * The browser modal knows the same set, as `PREVIEW_VIDEO_EXTS` and its siblings in
 * `web/assets/js/app/preview-modals.js`, and this is the PHP-side counterpart, so a view
 * can decide whether to render a preview control at all instead of offering one that opens
 * a "no preview available" panel. The two lists answer the same question on either side of
 * the wire and are kept in step.
 *
 * The decision is on the extension alone. It is about which control to draw rather than
 * whether the bytes decode, and a view must not stat or probe a file to draw a button.
 */
final class PreviewableMedia
{
    /**
     * The containers the preview modal opens, which is a short list rather than every
     * video container that exists.
     *
     * `openPreviewModal()` dispatches on the extension before it looks at anything else, so
     * an extension missing from its `PREVIEW_VIDEO_EXTS` falls through to the "no preview
     * available" panel however confidently this class answers. The HLS path cannot rescue
     * it either: ffmpeg stream-copies the video track with `-c:v copy` and re-encodes only
     * audio, so an MPEG-2 VOB or a RealMedia file stays undecodable by the browser whichever
     * route it takes.
     *
     * Adding a container here without adding it to the JS set draws a play control that
     * dead-ends in that panel, so PreviewableMediaTest fails the build when the two sides
     * disagree.
     *
     * @var list<string>
     */
    private const array VIDEO = ['mkv', 'mp4', 'm4v', 'mov', 'avi', 'webm'];

    /** @var list<string> */
    private const array AUDIO = [
        'mp3', 'flac', 'aac', 'ogg', 'opus', 'wav', 'aiff', 'aif', 'alac', 'm4a',
        'wma', 'mka', 'oga', 'ra', 'dts', 'ac3', 'eac3', 'truehd',
    ];

    /**
     * `sub` is absent. A VobSub `.sub` is a binary bitmap stream paired with an `.idx`, so
     * the text preview would render a screenful of mojibake. `.ssa` is plain text like
     * `.ass` and is listed on both sides of the wire.
     *
     * @var list<string>
     */
    private const array TEXT = ['srt', 'vtt', 'ass', 'ssa', 'txt', 'nfo', 'json', 'xml', 'log'];

    /** @var list<string> */
    private const array IMAGE = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'avif'];

    /** True for video or audio, which are the families that get a play control. */
    public static function isPlayable(string $extension): bool
    {
        $ext = self::normalize($extension);

        return in_array($ext, self::VIDEO, true) || in_array($ext, self::AUDIO, true);
    }

    /** True for anything the preview modal renders, whether it plays, reads or views it. */
    public static function isPreviewable(string $extension): bool
    {
        $ext = self::normalize($extension);

        return self::isPlayable($ext)
            || in_array($ext, self::TEXT, true)
            || in_array($ext, self::IMAGE, true);
    }

    private static function normalize(string $extension): string
    {
        return strtolower(ltrim(trim($extension), '.'));
    }
}
