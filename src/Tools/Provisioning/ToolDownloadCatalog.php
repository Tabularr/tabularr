<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

/**
 * The pinned set of upstream artifacts this app knows how to install, Windows x64 only.
 *
 * Each entry names an immutable, version-specific URL and the SHA-256 of the bytes at it.
 * FFmpeg's hash matches the GitHub release asset's own `digest` field, and MKVToolNix's
 * matches upstream's published `.sha256` sidecar. MediaArea publishes no checksum file
 * for the MediaInfo CLI zip, so that hash is first-party: it proves the bytes have not
 * changed since they were reviewed, not that a third party vouches for them.
 *
 * A "latest" alias such as `ffmpeg-release-essentials.zip` may not be used here. Its
 * content changes under a fixed name, so a pinned hash against one fails every install the
 * day upstream ships a release. Bumping a version is an edit to this file: change the
 * version, the URL, the size and the hash together, then re-run the layout check, because
 * a wrapper directory carrying a version moves with it.
 *
 * Two deployment scripts restate parts of this file in other languages, and neither is
 * reachable from PHP. `tabularr.iss` advertises each download's size in its checkbox
 * description, and `verify-install.ps1` runs each executable path after an install, so a
 * binary that moved inside the archive stops being verified.
 * `Tests\Unit\Deployment\ExternalToolDeploymentVocabularyTest` fails the build when either
 * drifts.
 *
 * FFmpeg and MKVToolNix are taken as `.7z` where upstream offers both: 37 MB and 32 MB
 * against 111 MB and 89 MB for the same content zipped. MediaInfo publishes zip only, so
 * {@see SevenZipExtractor} handles both formats.
 *
 * Linux installs these from apt, where the distro patches them. macOS and ARM are out of
 * scope, and nothing here is consulted on those platforms.
 *
 * The class is not final so a test that needs to watch a successful install can subclass it
 * to answer one fixture {@see ToolDownload}, since no fake can satisfy a real pinned hash.
 * The pinning lives in the method body below, not in the class modifier. Nothing in `src/`
 * extends it.
 */
class ToolDownloadCatalog
{
    /**
     * Every pinned artifact, keyed by package.
     *
     * Built per call rather than held in a static. This is read once per install, the
     * objects are small, and a memoized array on a long-lived FrankenPHP worker is one more
     * thing to invalidate.
     *
     * @return array<string, ToolDownload>
     */
    public function all(): array
    {
        $downloads = [];
        foreach (ToolPackage::cases() as $package) {
            $downloads[$package->value] = $this->for($package);
        }

        return $downloads;
    }

    public function for(ToolPackage $package): ToolDownload
    {
        return match ($package) {
            // GyanD/codexffmpeg is gyan.dev's own release repository, serving the same
            // Windows builds the FFmpeg site links to from immutable release assets with a
            // digest, which the gyan.dev "latest" alias URLs are not. The archive wraps
            // everything in a version-named directory and puts the binaries in bin/.
            // ffplay.exe comes along and is never referenced.
            ToolPackage::Ffmpeg => new ToolDownload(
                package: $package,
                version: '9.1',
                url: 'https://github.com/GyanD/codexffmpeg/releases/download/9.1/ffmpeg-9.1-essentials_build.7z',
                sha256: '835b9a733445ba7a56a37a26cf7bde84e2f3ce7da2a8ec984276bb2abb1b922c',
                bytes: 36_671_021,
                stripPrefix: 'ffmpeg-9.1-essentials_build/',
                executables: [
                    'ffmpeg'  => 'bin/ffmpeg.exe',
                    'ffprobe' => 'bin/ffprobe.exe',
                ],
            ),

            // No wrapper directory: entries sit at the archive root, so nothing is stripped.
            // The binary is spelled `MediaInfo.exe` with capitals, which is the archive's
            // spelling and must not be corrected here. LIBCURL.DLL sits beside it and is
            // required, because the exe alone produces a binary that dies on load and reads
            // as a corrupt download rather than a packaging mistake.
            ToolPackage::MediaInfo => new ToolDownload(
                package: $package,
                version: '26.10',
                url: 'https://mediaarea.net/download/binary/mediainfo/26.10/MediaInfo_CLI_26.10_Windows_x64.zip',
                sha256: '4cc94bd272903914c04f4f9a9f53a6c94b5ea6c6454cf738d29fa182c41e8a29',
                bytes: 4_186_111,
                stripPrefix: '',
                executables: [
                    'mediainfo' => 'MediaInfo.exe',
                ],
            ),

            // The wrapper directory is `mkvtoolnix/` with no version in it, so the strip
            // prefix does not move when the version does. The portable build carries its Qt
            // DLLs beside the executables and they must stay together, so the package
            // directory is never flattened into a shared bin/.
            ToolPackage::MkvToolNix => new ToolDownload(
                package: $package,
                version: '104.0',
                url: 'https://mkvtoolnix.download/windows/releases/104.0/mkvtoolnix-64-bit-104.0.7z',
                sha256: '4d14b615819d2e106893d68114e45f7bbe8092dcb4c7c3599a0c0a52313321a9',
                bytes: 31_729_854,
                stripPrefix: 'mkvtoolnix/',
                executables: [
                    'mkvmerge'    => 'mkvmerge.exe',
                    'mkvextract'  => 'mkvextract.exe',
                    'mkvpropedit' => 'mkvpropedit.exe',
                ],
            ),
        };
    }
}
