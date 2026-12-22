<?php

declare(strict_types=1);

namespace App\MediaManager;

/** Hands each change to every adapter's {@see MediaManagerChangeSink}, in module order. */
final readonly class MediaManagerChangeSinks implements MediaManagerChangeSink
{
    /** @var list<MediaManagerChangeSink> */
    private array $sinks;

    public function __construct(MediaManagerChangeSink ...$sinks)
    {
        $this->sinks = array_values($sinks);
    }

    public function beginRun(): void
    {
        foreach ($this->sinks as $sink) {
            $sink->beginRun();
        }
    }

    public function endRun(): void
    {
        foreach ($this->sinks as $sink) {
            $sink->endRun();
        }
    }

    public function beforeTitleFolderMove(array $titlePaths, bool $updateMediaManager): TitleMoveWatch
    {
        $watch = TitleMoveWatch::none();
        foreach ($this->sinks as $sink) {
            $watch = $watch->with($sink->beforeTitleFolderMove($titlePaths, $updateMediaManager));
        }

        return $watch;
    }

    public function afterMoveOrRename(array|PathChanges $pathChanges, bool $updateMediaManager, ?TitleMoveWatch $watch = null): void
    {
        foreach ($this->sinks as $sink) {
            $sink->afterMoveOrRename($pathChanges, $updateMediaManager, $watch);
        }
    }

    public function afterCopy(array $destinationPaths): void
    {
        foreach ($this->sinks as $sink) {
            $sink->afterCopy($destinationPaths);
        }
    }

    public function afterInPlaceChange(array $paths): void
    {
        foreach ($this->sinks as $sink) {
            $sink->afterInPlaceChange($paths);
        }
    }

    public function afterDelete(array $paths): void
    {
        foreach ($this->sinks as $sink) {
            $sink->afterDelete($paths);
        }
    }
}
