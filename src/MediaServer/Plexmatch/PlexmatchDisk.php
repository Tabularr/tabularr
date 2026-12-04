<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Config\SettingsRegistry;
use App\Core\Files\FilesystemLink;
use App\Core\Files\FileTransfer;
use App\Core\Files\FolderListing;
use App\Core\Files\PhpErrorMessage;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Library\Extensions\FileTypeService;

/** Reads and changes the one `.plexmatch` in a series folder. Every change goes through {@see FileTransfer}. */
class PlexmatchDisk
{
    private const string LABEL = 'plexmatch';

    /** How many folders below a series folder are read. */
    private const int LEVELS = 6;

    public function __construct(private readonly FileTransfer $files) {}

    public static function path(string $titlePath): string
    {
        return rtrim($titlePath, '/\\') . '/' . PlexmatchText::FILE_NAME;
    }

    /**
     * Whose the file is. One whose bytes are not those the app wrote is someone else's, and so is a
     * link, a folder, and a file too large to be the app's.
     *
     * @return Result<PlexmatchOwner>
     */
    public function owner(string $titlePath, ?PlexmatchRecord $record): Result
    {
        $path = WindowsLongPath::forPhp(self::path($titlePath));
        clearstatcache(true, $path);
        if (!is_link($path) && !file_exists($path)) {
            return Result::successWithObject(PlexmatchOwner::Nobody, '', LogLevel::Debug);
        }
        $size = @filesize($path);
        if ($record === null || is_link($path) || !is_file($path) || ($size !== false && $size > SettingsRegistry::PLEXMATCH_MAX_BYTES)) {
            return Result::successWithObject(PlexmatchOwner::SomeoneElse, '', LogLevel::Debug);
        }
        $hash = $this->hash($titlePath);

        return $hash->isFailure()
            ? $hash
            : Result::successWithObject($record->wrote($hash->getValue()) ? PlexmatchOwner::App : PlexmatchOwner::SomeoneElse, '', LogLevel::Debug);
    }

    /**
     * The hash of the whole file, '' for a link, a folder, and a file too large to be the app's.
     *
     * @return Result<string>
     */
    public function hash(string $titlePath): Result
    {
        $path = WindowsLongPath::forPhp(self::path($titlePath));
        clearstatcache(true, $path);
        $size = @filesize($path);
        if (is_link($path) || !is_file($path) || ($size !== false && $size > SettingsRegistry::PLEXMATCH_MAX_BYTES)) {
            return Result::successWithString('', '', LogLevel::Debug);
        }
        error_clear_last();
        $contents = @file_get_contents($path, length: SettingsRegistry::PLEXMATCH_MAX_BYTES);

        return $contents === false
            ? Result::fileSystemFailure(sprintf("The file could not be read\n%s: %s", self::path($titlePath), PhpErrorMessage::last('the system gave no reason')))
                ->withCategory(LogCategory::forClass(self::class))
            : Result::successWithString(PlexmatchText::hash($contents), '', LogLevel::Debug);
    }

    /**
     * Whether a video lies in a folder or below it. A folder that could not be read is taken to hold
     * one, and so is one nested deeper than a library is, and a link that leads nowhere now.
     */
    public function holdsVideo(string $folder, int $levels = self::LEVELS): bool
    {
        $entries = @FolderListing::scan(WindowsLongPath::forPhp($folder));
        if ($entries === false) {
            return true;
        }
        foreach (array_diff($entries, ['.', '..']) as $entry) {
            $path = PathNormalizer::join($folder, $entry);
            if (FilesystemLink::isLink($path) && !file_exists(WindowsLongPath::forPhp($path))) {
                return true;
            }
            if (is_dir(WindowsLongPath::forPhp($path))) {
                if ($levels < 1 || $this->holdsVideo($path, $levels - 1)) {
                    return true;
                }
            } elseif (FileTypeService::getCategory(strtolower(pathinfo($entry, PATHINFO_EXTENSION))) === FileTypeService::CATEGORY_VIDEO) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a folder is known to hold its `.plexmatch` no more, with the folder itself gone or not.
     * A folder that is gone with the one above it, or from an empty one, may be on a disk that is away.
     */
    public function knownWithoutFile(string $folder): bool
    {
        $file = WindowsLongPath::forPhp(self::path($folder));
        clearstatcache(true, $file);
        if (is_link($file) || file_exists($file)) {
            return false;
        }
        if (is_dir(WindowsLongPath::forPhp($folder))) {
            return array_diff(@FolderListing::scan(WindowsLongPath::forPhp($folder)) ?: [], ['.', '..']) !== [] || $this->standsAmongOthers($folder);
        }

        return $this->standsAmongOthers($folder);
    }

    public function isMissing(string $folder): bool
    {
        return !file_exists(WindowsLongPath::forPhp($folder)) && !FilesystemLink::isLink($folder);
    }

    /** Whether the folder above holds anything beside this one. */
    private function standsAmongOthers(string $folder): bool
    {
        return array_diff(@FolderListing::scan(WindowsLongPath::forPhp(dirname($folder))) ?: [], ['.', '..', basename($folder)]) !== [];
    }

    /**
     * The folder, made where it is missing, with the missing parents that were made.
     *
     * @return Result<list<string>>
     */
    public function makeFolder(string $titlePath): Result
    {
        return $this->files->createDirectory($titlePath);
    }

    /** Takes away a folder that was made and holds nothing. */
    public function dropEmptyFolder(string $folder): void
    {
        @rmdir(WindowsLongPath::forPhp($folder));
    }

    /** @return Result<\App\Core\Files\TransferReport> */
    public function write(string $titlePath, string $contents): Result
    {
        return $this->files->writeFile(self::path($titlePath), $contents, new TransferOptions(overwrite: true, label: self::LABEL));
    }

    /**
     * Deletes the emptied file.
     *
     * @return Result<null>
     */
    public function deleteEmptied(string $titlePath): Result
    {
        return $this->files->removeEmptyFile(self::path($titlePath), TransferOptions::labeled(self::LABEL));
    }
}
