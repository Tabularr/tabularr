<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

/**
 * A scan launch that adds its folders to a scan of the same kind waiting in the queue, for
 * {@see ScanFoldersOwedRepository::addToWaitingScan()}.
 *
 * The same kind is the same task key, presets, and options, and the same kind of start, a
 * person's or an automatic one. `$onlySource` keeps the launch to a job of its own trigger source,
 * for a caller that finds its scans by their source. `$mayJoin` asks the caller about each job.
 */
final readonly class QueuedScanJoin
{
    /**
     * @param list<string> $paths the folders and files the launch names, never empty
     * @param array<string, mixed> $options the options the launch would store on its job
     * @param list<int> $presetIds the presets the launch names, in order
     * @param string $notBefore the instant a delayed launch may start, or '' for now
     * @param (\Closure(TaskJob): bool)|null $mayJoin
     * @param bool $outsideLibraries whether a path lies outside every library, as in a work
     *        folder, which a scan of every library does not walk
     */
    public function __construct(
        public string $taskKey,
        public array $paths,
        public array $options,
        public array $presetIds,
        public string $source,
        public bool $byPerson,
        public bool $handsOver = false,
        public string $notBefore = '',
        public ?string $onlySource = null,
        public ?\Closure $mayJoin = null,
        public bool $outsideLibraries = false,
    ) {}
}
