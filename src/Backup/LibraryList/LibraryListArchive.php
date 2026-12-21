<?php

declare(strict_types=1);

namespace App\Backup\LibraryList;

use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;

/**
 * The library lists already written: one folder each in the Library List Folder, newest first.
 *
 * A folder counts when its name has the export shape and its manifest reads, so a folder a
 * person made there is never listed, pruned or served. Pruning deletes only the files a
 * manifest names and the manifest, and leaves a folder that still holds anything else.
 */
class LibraryListArchive
{
    /** An export folder's name prefix, followed by its UTC time of writing. */
    public const string FOLDER_PREFIX = 'library-list-';

    /** The shape of an export folder's name, with a counter when two share a second. */
    private const string FOLDER_PATTERN = '/^library-list-\d{8}-\d{6}(?:-\d{1,3})?$/';

    public function __construct(
        private readonly LibraryListFolder $folder,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Every export in the folder, newest first. A missing folder holds none.
     *
     * @return list<LibraryListExport>
     */
    public function exports(): array
    {
        $dir = $this->folder->path();
        $names = is_dir($dir) ? @FolderListing::scan($dir, SCANDIR_SORT_DESCENDING) : false;
        if ($names === false) {
            return [];
        }

        $exports = [];
        foreach ($names as $name) {
            $export = $this->read($dir, $name);
            if ($export !== null) {
                $exports[] = $export;
            }
        }

        return $exports;
    }

    /** The export in the folder named `$folderName`, or null when there is none. */
    public function find(string $folderName): ?LibraryListExport
    {
        return $this->read($this->folder->path(), $folderName);
    }

    /**
     * The path of one file an export offers for download, or null when it offers none by that name.
     *
     * Both names come from a request, so each must match what the manifest lists exactly.
     */
    public function downloadPath(string $folderName, string $fileName): ?string
    {
        $export = $this->find($folderName);
        if ($export === null || !in_array($fileName, $export->fileNames, true)) {
            return null;
        }
        $path = $export->path . '/' . $fileName;

        return is_file($path) ? $path : null;
    }

    /**
     * Deletes the oldest exports beyond `$keep`, and returns how many it deleted. 0 keeps every one.
     */
    public function prune(int $keep): int
    {
        if ($keep <= 0) {
            return 0;
        }

        $deleted = 0;
        foreach (array_slice($this->exports(), $keep) as $export) {
            if ($this->delete($export)) {
                $deleted++;
            }
        }
        if ($deleted > 0) {
            $this->logger->info('Deleted ' . CountFormatter::withNoun($deleted, 'older library list', 'older library lists') . ', keeping ' . $keep . '.', LogCategory::forClass(self::class));
        }

        return $deleted;
    }

    private function read(string $dir, string $name): ?LibraryListExport
    {
        if (preg_match(self::FOLDER_PATTERN, $name) !== 1) {
            return null;
        }
        $path = $dir . '/' . $name;
        $text = @file_get_contents($path . '/' . LibraryListExport::MANIFEST);
        if ($text === false) {
            return null;
        }
        $manifest = Json::decodeValue($text, $error);
        if (!is_array($manifest)) {
            $this->logger->notice('Skipped the library list in ' . LogText::path($path) . ': its manifest does not read. ' . $error, LogCategory::forClass(self::class));
            return null;
        }

        return LibraryListExport::fromManifest($name, $path, $manifest);
    }

    private function delete(LibraryListExport $export): bool
    {
        foreach ([...$export->fileNames, LibraryListExport::MANIFEST] as $fileName) {
            $file = $export->path . '/' . $fileName;
            if (is_file($file) && !@unlink($file)) {
                $this->logger->notice('Could not delete ' . LogText::path($file) . ' while pruning library lists.', LogCategory::forClass(self::class));
                return false;
            }
        }
        // Another export's pruning may have deleted the same folder a moment earlier.
        if (!@rmdir($export->path) && is_dir($export->path)) {
            $this->logger->notice('Left ' . LogText::path($export->path) . ' in place, because it holds files the export did not write.', LogCategory::forClass(self::class));
            return false;
        }

        return true;
    }
}
