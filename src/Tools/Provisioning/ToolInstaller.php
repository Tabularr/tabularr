<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use FilesystemIterator;

/**
 * Installs a pinned upstream tool package into the data root, idempotently.
 *
 * The sequence is fixed, and the order of the first two steps is the security property:
 *
 *   1. download the archive and each pinned file beside it, never into the activated directory,
 *      going on with what an earlier try left in {@see UnfinishedDownloads}
 *   2. verify the size and SHA-256 of each, before a single entry is unpacked
 *   3. extract into staging, keep only what the package runs, and move the pinned files in
 *   4. check that the executables the catalog promised are there
 *   5. activate by `rename()`, so a reader sees the old tree or the new one
 *   6. write the marker last, so a marker always describes a complete install
 *   7. sweep staging, and delete the downloaded files
 *
 * Verification precedes extraction because extraction is the step that writes
 * attacker-influenced names to disk.
 *
 * Writing the marker last makes every caller safe to run concurrently and repeatedly. An
 * install interrupted at any point leaves either no package directory or the previous one,
 * never a marker claiming something that is not there. The installer checkbox, the in-app
 * button and the command line therefore need no locking between them.
 */
final class ToolInstaller
{
    /**
     * The catalog is not injected. This class installs a {@see ToolDownload} it is handed,
     * and the caller decides which one. That keeps what is pinned, a data question answered
     * by {@see ToolDownloadCatalog}, apart from how it is installed. It also lets these
     * mechanics be tested against small fixture archives rather than the 34 MB pinned ones.
     */
    public function __construct(
        private readonly ToolDownloader $downloader,
        private readonly ArchiveExtractor $extractor,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The version currently installed for a package, or null when nothing is.
     *
     * Reads the marker rather than probing for the executable, because a binary that exists
     * does not say which release it came from. The read lives in {@see ToolInstallMarker} so
     * the settings page can ask the same question without owning a downloader.
     */
    public function installedVersion(ToolPackage $package): ?string
    {
        $version = ToolInstallMarker::version($package, $problem);
        Result::success($problem ?? '', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        return $version;
    }

    /**
     * Whether the installed copy is the one this download describes and still holds every
     * program the download names.
     *
     * The marker says which release was installed, and only the files say whether it is still
     * there, so both are read. An antivirus that quarantines a fresh ffmpeg leaves the marker in
     * place, and a copy judged by the marker alone would be called up to date and never put back,
     * while the tools card of Settings, which looks for the program, says it is missing.
     */
    public function isCurrent(ToolDownload $download): bool
    {
        $dir = ManagedToolPaths::packageDir($download->package);

        return $this->installedVersion($download->package) === $download->version
            && $this->missingExecutables($download, $dir) === []
            && $this->missingFiles($download, $dir) === [];
    }

    /**
     * Installs or re-installs one package.
     *
     * Returns a no-op rather than a failure when the pinned version is already installed with
     * every program it names, so a caller that always asks for all three need not know which
     * are present. A copy whose program is gone is installed again.
     *
     * @param null|callable(int, int): void $onProgress  (bytesReceived, bytesExpected)
     * @return Result<null>
     */
    public function install(ToolDownload $download, ?callable $onProgress = null): Result
    {
        $package = $download->package;

        if ($this->isCurrent($download)) {
            $this->deleteDownloads($package);

            return Result::noOp(LogText::name($package->label()) . " " . $download->version . " is already installed.");
        }

        $this->sweepStaging();

        $stagingDir = ManagedToolPaths::stagingRoot() . DIRECTORY_SEPARATOR
            . $package->value . '-' . bin2hex(random_bytes(6));

        if (!$this->makeDirectory($stagingDir)) {
            return Result::fileSystemFailure(
                "Could not create the staging folder " . LogText::path($stagingDir) . ". Is the data root writable?",
            );
        }

        $downloads = UnfinishedDownloads::open($stagingDir);
        try {
            // The part of a file that this version no longer pins goes at once.
            $downloads->keepOnly($package, $download->files());
            $installed = $this->installInto($download, $downloads, $stagingDir, $onProgress);
            if ($installed->isSuccess()) {
                $downloads->keepOnly($package);
            }

            return $installed;
        } finally {
            $downloads->close();
            // Staging is not something anyone should find later. On success the activated
            // tree has already been renamed out of here, so this removes only leftovers.
            $this->removeTree($stagingDir);
        }
    }

    /**
     * @param null|callable(int, int): void $onProgress
     * @return Result<null>
     */
    private function installInto(ToolDownload $download, UnfinishedDownloads $downloads, string $stagingDir, ?callable $onProgress): Result
    {
        // The progress counts every file the package downloads, so one bar covers a package whose
        // models are larger than its programs.
        $total = $download->totalBytes();
        $done = 0;
        foreach ($download->files() as $file) {
            // A package with no files beside its archive reports the downloader's own figures.
            $progress = $onProgress === null || $download->files === [] ? $onProgress : static function (int $received, int $_expected) use ($done, $total, $onProgress): void {
                $onProgress($done + $received, $total);
            };
            $fetched = $downloads->fetch($this->downloader, $file, fn(string $path): Result => $this->verify($file, $path), $progress);
            if ($fetched->isFailure()) {
                return $fetched;
            }
            $done += $file->bytes;
        }

        $extractDir = $stagingDir . DIRECTORY_SEPARATOR . 'extract';
        if (!$this->makeDirectory($extractDir)) {
            return Result::fileSystemFailure("Could not create " . LogText::path($extractDir) . ".");
        }

        $extracted = $this->extractor->extract($downloads->path($download), $extractDir);
        if ($extracted->isFailure()) {
            return $extracted;
        }

        // The wrapper directory, where the archive has one, is stripped by activating the
        // directory inside it rather than by moving files about. One rename either way,
        // and nothing is copied.
        $sourceDir = $extractDir;
        if ($download->stripPrefix !== '') {
            $sourceDir = $extractDir . DIRECTORY_SEPARATOR
                . rtrim(str_replace('/', DIRECTORY_SEPARATOR, $download->stripPrefix), DIRECTORY_SEPARATOR);

            if (!is_dir($sourceDir)) {
                return Result::unexpectedValueFailure(
                    "The " . LogText::name($download->package->label()) . " archive did not contain the expected folder "
                    . "'{$download->stripPrefix}'. The upstream layout has changed; the catalog entry needs updating.",
                );
            }
        }

        $this->keepOnly($download, $sourceDir);

        $missing = $this->missingExecutables($download, $sourceDir);
        if ($missing !== []) {
            return Result::unexpectedValueFailure(
                "The " . LogText::name($download->package->label()) . ' archive is missing the expected ' . CountFormatter::noun(count($missing), 'executable', 'executables') . ': '
                . implode(', ', $missing) . '. The upstream layout has changed; the catalog entry needs updating.',
            );
        }

        $this->makeRunnable($download, $sourceDir);

        $placed = $this->placeFiles($download, $downloads, $sourceDir);
        $activated = $placed->isFailure() ? $placed : $this->activate($download->package, $sourceDir);
        if ($activated->isFailure()) {
            // A whole file stays whole for the next install.
            $this->takeFilesBack($download, $downloads, $sourceDir);

            return $activated;
        }

        $marked = $this->writeMarker($download);
        if ($marked->isFailure()) {
            return $marked;
        }

        return Result::success(
            "Installed " . LogText::name($download->package->label()) . " " . $download->version . " into "
            . ManagedToolPaths::packageDir($download->package),
        );
    }

    /**
     * Deletes every file of the unpacked archive that is not under a path the download keeps, so a
     * package installs the programs it runs rather than every program its archive holds.
     */
    private function keepOnly(ToolDownload $download, string $sourceDir): void
    {
        if ($download->keep === [] || !is_dir($sourceDir)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        $prefixLength = strlen($sourceDir) + 1;
        foreach ($files as $entry) {
            if (!$entry instanceof \SplFileInfo || $entry->isDir()) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($entry->getPathname(), $prefixLength));
            $kept = false;
            foreach ($download->keep as $keep) {
                if ($relative === $keep || str_starts_with($relative, rtrim($keep, '/') . '/')) {
                    $kept = true;
                    break;
                }
            }
            if (!$kept) {
                @unlink($entry->getPathname());
            }
        }
    }

    /**
     * Moves each pinned file beside the archive into its place in the unpacked folder.
     *
     * @return Result<null>
     */
    private function placeFiles(ToolDownload $download, UnfinishedDownloads $downloads, string $sourceDir): Result
    {
        foreach ($download->files as $file) {
            $target = self::pathIn($sourceDir, $file);
            if (!$this->makeDirectory(dirname($target)) || !@rename($downloads->path($download->forFile($file)), $target)) {
                return Result::fileSystemFailure('Could not move ' . LogText::name($file->path) . ' into ' . LogText::path(dirname($target)) . '.');
            }
        }

        return Result::success('');
    }

    /** Moves the pinned files back beside the other downloads after an install that stopped. */
    private function takeFilesBack(ToolDownload $download, UnfinishedDownloads $downloads, string $sourceDir): void
    {
        foreach ($download->files as $file) {
            @rename(self::pathIn($sourceDir, $file), $downloads->path($download->forFile($file)));
        }
    }

    /**
     * Deletes the downloads of a package that is installed already, as an install that was ended
     * between its last step and its cleanup leaves them.
     */
    private function deleteDownloads(ToolPackage $package): void
    {
        if (!is_dir(ManagedToolPaths::downloadsRoot())) {
            return;
        }
        $downloads = UnfinishedDownloads::open(ManagedToolPaths::stagingRoot());
        $downloads->keepOnly($package);
        $downloads->close();
    }

    private static function pathIn(string $folder, ToolDownloadFile $file): string
    {
        return $folder . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file->path);
    }

    /**
     * The pinned files of the package that are not in its folder, by their paths.
     *
     * @return list<string>
     */
    private function missingFiles(ToolDownload $download, string $dir): array
    {
        $missing = [];
        foreach ($download->files as $file) {
            $path = self::pathIn($dir, $file);
            clearstatcache(true, $path);
            if (!is_file($path) || (int) @filesize($path) !== $file->bytes) {
                $missing[] = $file->path;
            }
        }

        return $missing;
    }

    /** @return Result<null> */
    private function verify(ToolDownload $download, string $archivePath): Result
    {
        $actualSize = @filesize($archivePath);
        if ($actualSize !== $download->bytes) {
            return Result::fileSizeFailure(sprintf(
                'The %s download is %s bytes; %d were expected. The upstream file has changed, so '
                . 'this refuses to install it.',
                LogText::name($download->package->label()),
                is_int($actualSize) ? (string) $actualSize : 'an unknown number of',
                $download->bytes,
            ));
        }

        // Streamed rather than file_get_contents(), so the archive is never held in memory.
        $actual = @hash_file('sha256', $archivePath);
        if (!is_string($actual)) {
            return Result::fileSystemFailure("Could not hash the downloaded file " . LogText::path($archivePath) . ".");
        }

        if (!hash_equals($download->sha256, strtolower($actual))) {
            return Result::unexpectedValueFailure(sprintf(
                'The %s download does not match its expected SHA-256 (expected %s, got %s). '
                . 'Nothing was installed.',
                LogText::name($download->package->label()),
                $download->sha256,
                strtolower($actual),
            ));
        }

        return Result::success('Checksum verified.');
    }

    /**
     * Swap the staged tree in as the package directory.
     *
     * An existing install is moved aside first, because `rename()` will not replace a
     * non-empty directory on Windows. Moving the old copy out, the new one in, then
     * deleting the old keeps the window where neither exists as short as two renames. The
     * old copy is never deleted until the new one is in place.
     *
     * @return Result<null>
     */
    private function activate(ToolPackage $package, string $sourceDir): Result
    {
        $target = ManagedToolPaths::packageDir($package);
        if (!$this->makeDirectory(dirname($target))) {
            return Result::fileSystemFailure('Could not create ' . LogText::path(dirname($target)) . '.');
        }

        $displaced = null;
        if (is_dir($target)) {
            $displaced = ManagedToolPaths::stagingRoot() . DIRECTORY_SEPARATOR
                . $package->value . '-replaced-' . bin2hex(random_bytes(6));

            if (!$this->makeDirectory(ManagedToolPaths::stagingRoot()) || !@rename($target, $displaced)) {
                return Result::fileSystemFailure(
                    "Could not move the existing " . LogText::name($package->label()) . " install aside. "
                    . 'Is one of its executables running?',
                );
            }
        }

        if (!@rename($sourceDir, $target)) {
            // Put the old install back rather than leaving the user with neither.
            if ($displaced !== null) {
                @rename($displaced, $target);
            }

            return Result::fileSystemFailure("Could not move the new " . LogText::name($package->label()) . " install into " . $target . ".");
        }

        if ($displaced !== null) {
            $this->removeTree($displaced);
        }

        return Result::success('Activated.');
    }

    /**
     * Gives each program the archive holds the permission to run, on a system where that is a
     * file mode. A `.tar.gz` keeps the mode it was packed with, and a `.zip` may carry none, so
     * the mode is set rather than trusted.
     */
    private function makeRunnable(ToolDownload $download, string $sourceDir): void
    {
        if (HostPlatform::current()->isWindows()) {
            return;
        }
        foreach ($download->executables as $relative) {
            @chmod($sourceDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative), 0o755);
        }
    }

    /** @return Result<null> */
    private function writeMarker(ToolDownload $download): Result
    {
        $encoded = Json::encodeValue([
            'package'     => $download->package->value,
            'version'     => $download->version,
            'source'      => $download->url,
            'sha256'      => $download->sha256,
            'installedAt' => gmdate('c'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (!is_string($encoded)) {
            return Result::invalidJsonFailure('Could not encode the tool install marker.');
        }

        $path = ManagedToolPaths::markerPath($download->package);
        if (@file_put_contents($path, $encoded . "\n") === false) {
            return Result::fileSystemFailure("Could not write the install marker " . LogText::path($path) . ".");
        }

        return Result::success('Marker written.');
    }

    /**
     * The programs the download names that are not in $sourceDir, where an empty file counts as
     * missing, because an antivirus can empty a program rather than remove it and an empty
     * program cannot run.
     *
     * @return list<string>
     */
    private function missingExecutables(ToolDownload $download, string $sourceDir): array
    {
        $missing = [];
        foreach ($download->executables as $toolValue => $relative) {
            $path = $sourceDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            clearstatcache(true, $path);
            if (!is_file($path) || (int) @filesize($path) === 0) {
                $missing[] = $toolValue;
            }
        }

        return $missing;
    }

    /**
     * Remove anything left in staging by an earlier run.
     *
     * A crash between extraction and activation leaves a directory that nothing looks at
     * again but which can hold hundreds of megabytes. Sweeping at the start of an install,
     * rather than only in the `finally` of the run that created it, cleans up after a
     * process that was killed outright.
     */
    private function sweepStaging(): void
    {
        $root = ManagedToolPaths::stagingRoot();
        if (!is_dir($root)) {
            return; // The ordinary first install. Asking FolderListing::scan() to prove it costs a warning.
        }

        $entries = @FolderListing::scan($root);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $this->removeTree($root . DIRECTORY_SEPARATOR . $entry);
        }
    }

    private function makeDirectory(string $path): bool
    {
        return is_dir($path) || @mkdir($path, 0o755, true) || is_dir($path);
    }

    private function removeTree(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        // SKIP_DOTS rather than comparing against '.' and '..' by hand. This is a recursive
        // delete running as the service account, so a wrong comparison means unbounded
        // recursion into `.`, or a delete walking up through `..` into the directory holding
        // every installed tool. An iterator that never yields them cannot have that bug.
        if (!is_readable($path)) {
            return; // A tree we cannot list is one we must not half-remove.
        }

        $entries = new FilesystemIterator(
            $path,
            FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_PATHNAME,
        );

        foreach ($entries as $entry) {
            $this->removeTree((string) $entry);
        }

        @rmdir($path);
    }
}
