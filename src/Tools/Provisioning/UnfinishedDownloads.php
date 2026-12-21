<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Files\FolderListing;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * What an install has downloaded and not installed yet, in `<data root>/tools/.downloads/`.
 *
 * An install that the network, a person, a time limit, or a restart ended leaves its files here,
 * so the next one goes on where it stopped. Each file is named by its package and its pinned
 * SHA-256, as `<package>-<sha256>.part` while it arrives and with the file's own extension once it
 * is whole and checked, so a file that is already whole is not downloaded again, and a new pin
 * never goes on with the bytes of an old one. Nothing that looks for an installed tool reads this
 * folder.
 *
 * One install uses the folder at a time, which a lock on a file in it holds. A second one, such as
 * `bin/install-tool.php` beside the button of the Media Tools page, downloads into its own staging
 * folder instead, as each install would without this folder, so neither waits for the other.
 *
 * {@see UnfinishedDownloadsDuty} deletes what nobody goes on with.
 */
final class UnfinishedDownloads
{
    private const string LOCK_FILE = AppDataRoot::LOCK_SUFFIX;

    private const string PART = '.part';

    /** @param resource|null $lock */
    private function __construct(
        private readonly string $folder,
        private readonly mixed $lock,
    ) {}

    /** Opens the folder for one install, or `$otherwise` while another install uses it. */
    public static function open(string $otherwise): self
    {
        $lock = self::lock();

        return $lock === null ? new self($otherwise, null) : new self(ManagedToolPaths::downloadsRoot(), $lock);
    }

    /** Lets the next install use the folder. */
    public function close(): void
    {
        if (is_resource($this->lock)) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
        }
    }

    /** Where the whole, checked file of a download is. */
    public function path(ToolDownload $download): string
    {
        return self::wholePath($this->folder, $download);
    }

    /**
     * Brings the file of a download whole and checked to {@see path()}, going on with what is here.
     *
     * A file that was continued and fails its check is downloaded once more from the start before
     * the check counts as failed, because the fault is then most often in the bytes of the earlier
     * try rather than in the file upstream.
     *
     * @param \Closure(string): Result<null> $check Checks the size and the SHA-256 of the file at a path.
     * @param null|callable(int, int): void $onProgress
     * @return Result<null>
     */
    public function fetch(ToolDownloader $downloader, ToolDownload $download, \Closure $check, ?callable $onProgress): Result
    {
        $whole = $this->path($download);
        if (is_file($whole)) {
            if ($check($whole)->isSuccess()) {
                if ($onProgress !== null) {
                    $onProgress($download->bytes, $download->bytes);
                }

                return Result::success('');
            }
            @unlink($whole);
        }

        $part = self::partPath($this->folder, $download);
        $checked = null;
        if (self::size($part) === $download->bytes) {
            // It ended between its last byte and its check.
            $checked = $check($part);
            $continued = true;
        } else {
            if (self::size($part) > $download->bytes) {
                @unlink($part);
            }
            $downloaded = $downloader->download($download, $part, $onProgress);
            if ($downloaded->isFailure()) {
                return $downloaded;
            }
            $continued = $downloaded->getValue() === true;
            $checked = $check($part);
        }
        if ($checked->isFailure() && $continued) {
            @unlink($part);
            $downloaded = $downloader->download($download, $part, $onProgress);
            if ($downloaded->isFailure()) {
                return $downloaded;
            }
            $checked = $check($part);
        }
        if ($checked->isFailure()) {
            @unlink($part);

            return $checked;
        }

        return @rename($part, $whole)
            ? Result::success('')
            : Result::fileSystemFailure('Could not move the completed download of ' . $download->package->label() . ' into place.');
    }

    /**
     * Deletes every file of a package except those of the given downloads, so an installed package
     * leaves nothing here and a package with a new pin leaves nothing of the old one.
     *
     * @param list<ToolDownload> $except
     */
    public function keepOnly(ToolPackage $package, array $except = []): void
    {
        $keep = self::names($except);
        foreach (self::entries($this->folder) as $entry) {
            if (str_starts_with($entry, $package->value . '-') && !in_array($entry, $keep, true)) {
                @unlink($this->folder . DIRECTORY_SEPARATOR . $entry);
            }
        }
    }

    /**
     * How many bytes of these downloads are here already.
     *
     * @param list<ToolDownload> $downloads
     */
    public static function bytesOf(array $downloads): int
    {
        $folder = ManagedToolPaths::downloadsRoot();
        $bytes = 0;
        foreach ($downloads as $download) {
            $bytes += min($download->bytes, max(self::size(self::wholePath($folder, $download)), self::size(self::partPath($folder, $download))));
        }

        return $bytes;
    }

    /**
     * Deletes the files that are of none of the pinned downloads and those nobody has gone on with
     * for {@see SettingsRegistry::UNFINISHED_TOOL_DOWNLOAD_KEEP_SECONDS}. It leaves the folder alone
     * while an install uses it.
     *
     * @param list<ToolDownload> $pinned Every download this version installs.
     * @return Result<null>
     */
    public static function sweep(array $pinned, int $now): Result
    {
        $folder = ManagedToolPaths::downloadsRoot();
        $deleted = 0;
        if (self::entries($folder) !== [] && ($lock = self::lock()) !== null) {
            $keep = self::names($pinned);
            foreach (self::entries($folder) as $entry) {
                $path = $folder . DIRECTORY_SEPARATOR . $entry;
                $age = $now - (int) @filemtime($path);
                if ((!in_array($entry, $keep, true) || $age >= SettingsRegistry::UNFINISHED_TOOL_DOWNLOAD_KEEP_SECONDS) && @unlink($path)) {
                    $deleted++;
                }
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return Result::success(
            $deleted === 0 ? '' : 'Deleted ' . CountFormatter::withNoun($deleted, 'unfinished tool download', 'unfinished tool downloads') . ' that no install goes on with.',
            $deleted === 0 ? LogLevel::Debug : LogLevel::Info,
        );
    }

    /** @return resource|null The held lock, or null while another install holds it or the folder cannot be written. */
    private static function lock(): mixed
    {
        $folder = ManagedToolPaths::downloadsRoot();
        if (!is_dir($folder) && !@mkdir($folder, 0o755, true) && !is_dir($folder)) {
            return null;
        }
        $handle = @fopen($folder . DIRECTORY_SEPARATOR . self::LOCK_FILE, 'ce');
        if ($handle === false) {
            return null;
        }
        if (flock($handle, LOCK_EX | LOCK_NB)) {
            return $handle;
        }
        fclose($handle);

        return null;
    }

    /** @return list<string> The names of the files here, without the lock. */
    private static function entries(string $folder): array
    {
        $entries = is_dir($folder) ? @FolderListing::scan($folder) : false;

        return $entries === false ? [] : array_values(array_filter(
            $entries,
            static fn(string $entry): bool => $entry !== '.' && $entry !== '..' && $entry !== self::LOCK_FILE && is_file($folder . DIRECTORY_SEPARATOR . $entry),
        ));
    }

    /**
     * @param list<ToolDownload> $downloads
     * @return list<string>
     */
    private static function names(array $downloads): array
    {
        $names = [];
        foreach ($downloads as $download) {
            $names[] = basename(self::partPath('', $download));
            $names[] = basename(self::wholePath('', $download));
        }

        return $names;
    }

    private static function partPath(string $folder, ToolDownload $download): string
    {
        return $folder . DIRECTORY_SEPARATOR . $download->package->value . '-' . $download->sha256 . self::PART;
    }

    private static function wholePath(string $folder, ToolDownload $download): string
    {
        return $folder . DIRECTORY_SEPARATOR . $download->package->value . '-' . $download->sha256 . '.' . $download->archiveExtension();
    }

    private static function size(string $path): int
    {
        clearstatcache(true, $path);

        return is_file($path) ? (int) @filesize($path) : 0;
    }
}
