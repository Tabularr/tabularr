<?php

declare(strict_types=1);

namespace App\Library\FileUse;

/**
 * What inspecting a media file's tail established about the file itself, where
 * {@see FileUseVerdict} answers whether someone is using it.
 *
 * It is the one piece of evidence in the file-use stack that comes from the artifact rather
 * than its metadata. Every other probe reads a timestamp, a sibling filename or a remote queue
 * and infers, and this one decodes the last second.
 *
 * `Unknown` carries weight, because a probe that cannot run for want of ffmpeg, on a non-media
 * file, after a timeout or with the per-run cap spent is not a probe that ran and found the
 * file whole.
 */
enum CompletenessVerdict
{
    /**
     * The end of the file decoded, so its tail is present and readable.
     *
     * It is returned only on positive evidence, meaning bytes came out of the decoder, and
     * never on the absence of an error, because silence from ffmpeg is also what a probe that
     * never ran looks like.
     */
    case Complete;

    /**
     * The declared end of the file is not there. The usual shape is a copy still in flight,
     * whose header is a byte-perfect copy of a finished file's header, with the same duration
     * and a clean parse, while the bytes it promises are still arriving.
     */
    case Incomplete;

    /**
     * The probe could not answer, because the file is not a media container, ffmpeg was
     * unavailable or failed for an unrelated reason such as an exotic codec, the probe timed
     * out, or the run has spent its budget. The caller falls back to what it would have
     * concluded without a probe.
     */
    case Unknown;
}
