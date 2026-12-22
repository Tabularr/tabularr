<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Core\Files\FileExtension;
use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;

/**
 * Expands a task's raw target paths into the concrete files it should run on.
 *
 * Every trigger converges on {@see \App\Tasks\Execution\BatchTaskAdapter}, covering
 * the CLI, the web UI's Run Task and the external Sonarr and Radarr webhook. The adapter
 * calls this once, before it splits the targets into files and directories, so the rule is
 * applied identically whatever the entry point. There is no second, trigger-specific
 * implementation to drift.
 *
 * The one rule is opt-in sidecar resolution, declared as `resolvesSidecars` on the task's
 * {@see \App\Tasks\Contracts\Task} attribute. A subtitle task such as CleanSubtitleFiles declares
 * `include_extensions=['srt','ass']`, but Sonarr and Radarr hand over the video path alone, which
 * those extensions reject. For each such rejected file target this resolver offers the
 * adjacent files sharing the target's basename stem, and the task's existing include_extensions
 * and FileFilter machinery then selects what it wants. This class never re-implements that
 * filter. It decides which extra paths to offer, using a minimal extension gate as a
 * routing decision.
 *
 * Only a rejected target is expanded. A caller that selected the subtitle file directly,
 * through the web UI or `--file=sub.srt` on the CLI, already matches include_extensions, so that
 * file passes through untouched. Sidecar resolution can only rescue a target the task would
 * otherwise drop without a word, and it never overrides a deliberate selection. A directory
 * target is left alone, because FileSearch walks it recursively and include_extensions filters
 * the result.
 */
final class TaskTargetExpander
{
    private readonly ?\Closure $directoryReader;

    /** @var (\Closure(string): bool)|null */
    private readonly ?\Closure $readableProbe;

    /**
     * Optional probes are test seams for filesystem failures that cannot be made
     * portable across Windows and Unix permission models.
     *
     * @param (\Closure(string): bool)|null $readableProbe
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        ?\Closure $directoryReader = null,
        ?\Closure $readableProbe = null,
    ) {
        $this->directoryReader = $directoryReader;
        $this->readableProbe = $readableProbe;
    }

    /**
     * @param string[] $targetPaths raw paths from the trigger, files or directories
     * @param bool $resolvesSidecars whether the task opted into sidecar resolution
     * @param string[] $includeExtensions the task's effective include_extensions, as FileFilter sees them
     * @return string[] the resolved path list, always retaining the original paths
     */
    public function resolve(array $targetPaths, bool $resolvesSidecars, array $includeExtensions): array
    {
        if (!$resolvesSidecars || $targetPaths === []) {
            return $targetPaths;
        }

        $extSet = $this->buildExtSet($includeExtensions);
        // With no include_extensions, FileFilter accepts everything, so nothing is rejected and
        // there is no video against sidecar decision to make.
        if ($extSet === []) {
            return $targetPaths;
        }

        $resolved = [];
        $seen = [];
        foreach ($targetPaths as $path) {
            $this->addUnique($resolved, $seen, $path);

            // Only a file target the task would reject is a sidecar candidate. FileSearch
            // walks a directory recursively, and a file the task already accepts needs no
            // expansion.
            if (!is_file(WindowsLongPath::forPhp($path)) || $this->hasIncludedExtension($path, $extSet)) {
                continue;
            }

            $siblings = $this->findSiblings($path, $extSet);
            if ($siblings === []) {
                // An optional sidecar not existing is the normal no-op branch. The
                // diagnostic stays in the task logs when debug is enabled and never becomes
                // a Health condition.
                $this->logger->debug(sprintf(
                    'The sidecar task has nothing to process. It received "%s" but found no adjacent %s file sharing its name.',
                    LogText::path($path),
                    implode('/', array_keys($extSet)),
                ), LogCategory::forClass(self::class));
                continue;
            }

            foreach ($siblings as $sibling) {
                $this->addUnique($resolved, $seen, $sibling);
            }
        }

        return $resolved;
    }

    /**
     * Adjacent files that share the target's basename stem and carry one of the task's
     * include extensions. "Show.S01E01.mkv" resolves to "Show.S01E01.en.srt" and
     * "Show.S01E01.ass", and never to "Show.S01E010.srt". The stem boundary is enforced by
     * requiring a "." immediately after the stem.
     *
     * @param array<string, true> $extSet
     * @return string[]
     */
    private function findSiblings(string $filePath, array $extSet): array
    {
        $dir = dirname($filePath);
        $stem = pathinfo($filePath, PATHINFO_FILENAME);
        if ($stem === '' || !is_dir(WindowsLongPath::forPhp($dir))) {
            return [];
        }

        $entries = $this->readDirectory($dir);
        if ($entries === false) {
            $this->logger->warning(
                'Could not inspect the folder for optional sidecars: ' . LogText::path($dir) . '.',
                LogCategory::forClass(self::class),
            );
            return [];
        }

        // Preserve the caller's exact directory-prefix string, separator style included, so
        // a resolved sibling string-matches an equivalent explicit target for
        // de-duplication rather than mixing the two separators.
        $basename = basename($filePath);
        $prefixPath = substr($filePath, 0, strlen($filePath) - strlen($basename));
        $namePrefix = $stem . '.';

        $siblings = [];
        foreach ($entries as $entry) {
            if (!is_string($entry)) {
                $this->logger->warning(
                    'Ignored a malformed folder entry while looking for sidecars beside ' . LogText::path($filePath) . '.',
                    LogCategory::forClass(self::class),
                );
                continue;
            }
            if ($entry === $basename || !str_starts_with($entry, $namePrefix)) {
                continue;
            }
            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            if (!isset($extSet[$ext])) {
                continue;
            }
            $full = $prefixPath . $entry;
            if (is_file(WindowsLongPath::forPhp($full))) {
                $readable = $this->readableProbe !== null
                    ? ($this->readableProbe)($full)
                    : is_readable(WindowsLongPath::forPhp($full));
                if (!$readable) {
                    $this->logger->warning(
                        'Sidecar exists but cannot be read: ' . $full . '.',
                        LogCategory::forClass(self::class),
                    );
                    continue;
                }
                $siblings[] = $full;
            }
        }

        return $siblings;
    }

    /** @return array<array-key, mixed>|false */
    private function readDirectory(string $directory): array|false
    {
        if ($this->directoryReader === null) {
            return @FolderListing::scan(WindowsLongPath::forPhp($directory));
        }

        $entries = ($this->directoryReader)($directory);

        return is_array($entries) ? $entries : false;
    }

    /**
     * Whether a path already carries one of the task's include extensions, in which case it
     * needs no sidecar expansion. It mirrors FileFilter's extension gate alone, as a
     * routing decision rather than a re-implementation of the full filter.
     *
     * @param array<string, true> $extSet
     */
    private function hasIncludedExtension(string $path, array $extSet): bool
    {
        $ext = strtolower(FileExtension::of($path));
        return isset($extSet[$ext]);
    }

    /**
     * @param string[] $resolved
     * @param array<string, true> $seen
     */
    private function addUnique(array &$resolved, array &$seen, string $path): void
    {
        if (isset($seen[$path])) {
            return;
        }
        $resolved[] = $path;
        $seen[$path] = true;
    }

    /**
     * @param string[] $includeExtensions
     * @return array<string, true>
     */
    private function buildExtSet(array $includeExtensions): array
    {
        $set = [];
        foreach ($includeExtensions as $ext) {
            $normalized = strtolower(trim($ext));
            if ($normalized !== '') {
                $set[$normalized] = true;
            }
        }
        return $set;
    }
}
