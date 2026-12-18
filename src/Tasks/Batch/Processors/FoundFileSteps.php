<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Utils\PathNormalizer;
use App\Library\Rename\SidecarFiles;
use App\Tasks\Batch\Contracts\CarriesSidecarsInterface;
use App\Tasks\Batch\Contracts\NarrowsFoundFilesInterface;
use App\Tasks\Batch\Contracts\ProcessorInterface;

/**
 * The steps a processor takes over the files a run found before the run lists them, a buffer of
 * found files at a time in the run's sorted order: a processor that takes a video's sidecars along
 * gets no sidecar, and none of the sidecars a stopped run still owes, and a processor that narrows
 * the found files narrows each buffer. {@see BatchFileDiscoverer::discover()} takes the same steps
 * over the whole list at once, so a run by pages lists the same files.
 *
 * A folder's video names are read once for the run and kept while the listing is still inside the
 * folder, so the memory of the steps is that of the folders the listing is in.
 */
final class FoundFileSteps
{
    /** @var array<string, array{stems: array<string, int>, ignoreCase: bool}|null> */
    private array $stemsByFolder = [];

    /** @param list<string> $leftOut from {@see StoppedSidecarMoves::leftOut()} */
    public function __construct(private readonly array $leftOut = []) {}

    /** Whether the processor takes a step over the found files. */
    public static function taken(ProcessorInterface $processor): bool
    {
        return $processor instanceof CarriesSidecarsInterface || $processor instanceof NarrowsFoundFilesInterface;
    }

    /** Starts the processor's narrowing, before the first buffer. */
    public function begin(ProcessorInterface $processor): void
    {
        if ($processor instanceof NarrowsFoundFilesInterface) {
            $processor->beginNarrowing();
        }
    }

    /**
     * @param list<string> $paths A buffer of found files, in the run's sorted order.
     * @return list<string> The files the run lists of them, in their order.
     */
    public function buffer(ProcessorInterface $processor, array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        $files = $paths;
        if ($processor instanceof CarriesSidecarsInterface) {
            $files = self::without(SidecarFiles::withoutSidecars($files, $this->stemsByFolder), $this->leftOut);
            $this->stemsByFolder = SidecarFiles::keepFoldersAbove($this->stemsByFolder, $paths[count($paths) - 1]);
        }
        if ($processor instanceof NarrowsFoundFilesInterface) {
            $files = $processor->narrowBuffer($files);
        }

        return $files;
    }

    /**
     * The files the processor takes after every file the run found.
     *
     * @return list<string>
     */
    public function end(ProcessorInterface $processor): array
    {
        $this->stemsByFolder = [];

        return $processor instanceof NarrowsFoundFilesInterface ? $processor->filesAfterNarrowing() : [];
    }

    /**
     * The paths of `$paths` that are not one of `$leftOut` nor below one of them, in their order.
     *
     * @param list<string> $paths
     * @param list<string> $leftOut
     * @return list<string>
     */
    public static function without(array $paths, array $leftOut): array
    {
        if ($leftOut === []) {
            return $paths;
        }

        return array_values(array_filter($paths, static fn(string $path): bool => !array_any(
            $leftOut,
            static fn(string $left): bool => PathNormalizer::isAncestorOrEqualOnDisk($left, $path),
        )));
    }
}
