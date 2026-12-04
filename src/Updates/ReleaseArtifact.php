<?php

declare(strict_types=1);

namespace App\Updates;

/**
 * One downloadable installer named by the update feed: where it is, how big it should be,
 * and the hash that proves it is the file the publisher meant.
 *
 * It is immutable and inert, describing a download rather than performing one. It
 * deliberately takes the same shape as {@see \App\Tools\Provisioning\ToolDownload}, because
 * the trust model is identical: bytes arrive from a host the app does not control and are
 * verified against a hash from a signed feed before anything is executed.
 *
 * The stakes here are higher than for a tool download, which is why the parser refuses a
 * malformed one rather than filling in a default. What runs at the end of this chain is an
 * elevated installer, on the user's machine, unattended.
 */
final readonly class ReleaseArtifact
{
    /**
     * @param string $url    HTTPS alone, enforced at download time. A release asset URL is
     *                       immutable per version by construction, because a new release is
     *                       a new file.
     * @param string $sha256 Lower-case hex, 64 characters. The parser rejects anything else
     *                       rather than accepting a truncated or placeholder value that
     *                       fails at the far end of a 45 MB download.
     * @param int    $bytes  The expected size, shown before asking the user to wait for it,
     *                       and a cheap early mismatch signal.
     */
    public function __construct(
        public string $url,
        public string $sha256,
        public int $bytes,
    ) {}
}
