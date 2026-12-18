<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

/**
 * One file a package needs beside its archive, such as a model its programs read, pinned as
 * an archive is: an immutable URL, its size, and the SHA-256 of its bytes.
 *
 * {@see ToolInstaller} downloads and verifies it after the archive is unpacked, and puts it at
 * `$path` inside the package folder before the package is activated, so an install either has
 * every file or nothing.
 */
final readonly class ToolDownloadFile
{
    /**
     * @param non-empty-string $url Immutable and version-pinned, as an archive's is.
     * @param string $sha256 Lower-case hex.
     * @param string $path Where the file goes, relative to the package folder, with `/` between folders.
     */
    public function __construct(
        public string $url,
        public string $sha256,
        public int $bytes,
        public string $path,
    ) {}
}
