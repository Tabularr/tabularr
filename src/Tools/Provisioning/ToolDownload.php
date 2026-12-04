<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Process\ExternalTool;

/**
 * One pinned upstream artifact: what to fetch, how to prove it, how to unpack it.
 *
 * Immutable and inert. It describes a download and does not perform one. Everything the
 * installer needs to go from a checked FFmpeg checkbox to a runnable ffmpeg.exe is here,
 * which lets {@see ToolDownloadCatalog} be the one file to edit when a version is bumped.
 *
 * `$sha256` is the trust anchor. The file arrives over the network from a host this app
 * does not control, so it is verified before anything is unpacked; see
 * {@see ToolInstaller}. A moved, truncated or tampered artifact installs nothing.
 */
final readonly class ToolDownload
{
    /**
     * @param string $version   Upstream's version string, recorded in the install marker
     *                          so "is this current?" is answerable without a network call.
     * @param non-empty-string $url
     *                          Immutable and version-pinned. A "latest" alias would change
     *                          content under a fixed hash and fail every install the day
     *                          upstream ships a release. Non-empty because cURL's signature
     *                          says so, and an empty one could only be a catalog typo.
     * @param string $sha256    Lower-case hex.
     * @param int    $bytes     Expected size; a cheap early mismatch signal and the number
     *                          the UI shows before asking the user to wait for it.
     * @param string $stripPrefix
     *                          The single wrapper directory inside the archive, with a
     *                          trailing slash, or `''` when entries sit at the root. FFmpeg
     *                          wraps in a version-named directory, MKVToolNix in an
     *                          unversioned one and MediaInfo in none, so it is data.
     * @param array<string, string> $executables
     *                          {@see ExternalTool} case value => path relative to the
     *                          installed package directory (after stripping). This is what
     *                          discovery reads; every tool in {@see ToolPackage::tools()}
     *                          must appear, which
     *                          {@see \Tests\Unit\Tools\Provisioning\ToolCatalogIntegrityTest}
     *                          enforces.
     */
    public function __construct(
        public ToolPackage $package,
        public string $version,
        public string $url,
        public string $sha256,
        public int $bytes,
        public string $stripPrefix,
        public array $executables,
    ) {}

    /**
     * Where this package's copy of a tool lands, relative to the package directory.
     *
     * Null when the tool is not part of this package. A caller asking for mkvmerge from the
     * FFmpeg download is a bug, and a null is easier to notice than a plausible path.
     */
    public function executablePath(ExternalTool $tool): ?string
    {
        return $this->executables[$tool->value] ?? null;
    }

    /**
     * The archive's own extension (`7z`, `zip`), lower-case.
     *
     * Taken from the URL rather than stored separately, because two fields that must agree
     * can disagree. Query strings are not expected on these hosts but are stripped anyway.
     */
    public function archiveExtension(): string
    {
        $path = (string) (parse_url($this->url, PHP_URL_PATH) ?? '');

        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }
}
