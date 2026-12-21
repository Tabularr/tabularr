<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\AppDataRoot;
use App\Core\Utils\Json;

/**
 * The folders a library scan refused at once because their share was already marked as not
 * answering, one small file per share, so the share is scanned once it answers again.
 *
 * {@see LibraryRootWait} writes a folder here when it refuses it, and
 * {@see \App\Tasks\System\RefusedShareScanDuty} in the background runner asks the share again and
 * queues a scan of its folders once it answers. A record lives under the data root's runtime
 * directory, because the scan runs in a task worker and the duty in the background runner, and
 * the record outlives both. A record that cannot be read or written leaves the folder for the
 * next scan a person or a schedule starts, which is what a refused scan left before.
 */
class RefusedShareScans
{
    /** The folder under the data root's runtime directory that holds the records. */
    public const string DIRECTORY = AppDataRoot::REFUSED_SHARE_SCANS_FOLDER;

    public function __construct(private readonly string $directory) {}

    /** Records that a scan of `$folder` was refused while the share `$root` held its mark. */
    public function owe(string $root, string $folder): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            return;
        }
        $handle = @fopen($this->pathOf($root), 'c+b');
        if ($handle === false) {
            return;
        }
        try {
            if (!@flock($handle, LOCK_EX)) {
                return;
            }
            $folders = self::foldersIn((string) stream_get_contents($handle));
            if (in_array($folder, $folders, true)) {
                return;
            }
            $folders[] = $folder;
            self::rewrite($handle, $root, $folders);
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /**
     * Every share with the folders a scan owes it, in the order they were refused.
     *
     * @return array<string, list<string>>
     */
    public function all(): array
    {
        $owed = [];
        foreach (glob($this->directory . '/*.json') ?: [] as $file) {
            $contents = (string) @file_get_contents($file);
            $root = Json::decodeStoredArrayOrEmpty($contents)['root'] ?? null;
            $folders = self::foldersIn($contents);
            if (is_string($root) && $root !== '' && $folders !== []) {
                $owed[$root] = $folders;
            }
        }

        return $owed;
    }

    /**
     * Forgets the folders of `$root` that a queued scan now covers. A folder refused again since
     * they were read stays, so its own scan is still owed.
     *
     * @param list<string> $folders
     */
    public function settle(string $root, array $folders): void
    {
        $handle = @fopen($this->pathOf($root), 'c+b');
        if ($handle === false) {
            return;
        }
        $empty = false;
        try {
            if (!@flock($handle, LOCK_EX)) {
                return;
            }
            $left = array_values(array_diff(self::foldersIn((string) stream_get_contents($handle)), $folders));
            self::rewrite($handle, $root, $left);
            $empty = $left === [];
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
        if ($empty) {
            @unlink($this->pathOf($root));
        }
    }

    /** @return list<string> */
    private static function foldersIn(string $contents): array
    {
        $folders = Json::decodeStoredArrayOrEmpty($contents)['folders'] ?? [];

        return is_array($folders) ? array_values(array_filter($folders, static fn(mixed $folder): bool => is_string($folder) && $folder !== '')) : [];
    }

    /**
     * @param resource $handle
     * @param list<string> $folders
     */
    private static function rewrite($handle, string $root, array $folders): void
    {
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, Json::encodeStored(['root' => $root, 'folders' => $folders]) ?? '{}');
        fflush($handle);
    }

    private function pathOf(string $root): string
    {
        return $this->directory . '/' . sha1($root) . '.json';
    }
}
