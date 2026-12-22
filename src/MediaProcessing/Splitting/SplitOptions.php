<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * Per-run options for a split.
 *
 * The options are passed per call rather than set on the splitter, which holds no run
 * state. A fluent setter on a shared, long-lived instance leaks one job's
 * --debug into every later job the worker drains.
 */
final readonly class SplitOptions
{
    /** The shortest black stretch, in seconds, that counts as a cut candidate. */
    public const float DEFAULT_BLACK_MIN_SECONDS = 0.08;

    /** The share of a frame's pixels that must be dark for the frame to count as black. */
    public const float DEFAULT_BLACK_PICTURE_RATIO = 0.98;

    /** The luminance, from 0 to 1, at or below which a pixel counts as dark. */
    public const float DEFAULT_BLACK_PIXEL_LUMINANCE = 0.12;

    /**
     * @param bool $debug Log each ffmpeg command line before running it.
     * @param float $blackMinDuration blackdetect `d`, in seconds.
     * @param float $blackPictureRatio blackdetect `pic_th`.
     * @param float $blackPixelLuminance blackdetect `pix_th`.
     * @param ExactCutPlan|null $exact The exact cuts the split makes, or null for a split that
     *        copies the streams and starts each part on a keyframe.
     */
    public function __construct(
        public bool $debug = false,
        public float $blackMinDuration = self::DEFAULT_BLACK_MIN_SECONDS,
        public float $blackPictureRatio = self::DEFAULT_BLACK_PICTURE_RATIO,
        public float $blackPixelLuminance = self::DEFAULT_BLACK_PIXEL_LUMINANCE,
        public ?ExactCutPlan $exact = null,
    ) {}
}
