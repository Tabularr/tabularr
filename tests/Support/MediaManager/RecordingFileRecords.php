<?php

declare(strict_types=1);

namespace Tests\Support\MediaManager;

use App\Core\Models\Result;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\FileRecords\RenamedFilePlace;

/** Notes what a task writes down of its files' records at their media manager, and asks no media manager anything. */
final class RecordingFileRecords extends KeptFileRecords
{
    /** @var list<array{moves: array<array-key, string>, place: RenamedFilePlace}> */
    public array $kept = [];

    /** @var list<array<array-key, string>> */
    public array $landed = [];

    /** @var list<string> What was called, in order, with the title folder where there is one. */
    public array $calls = [];

    /**
     * @param bool $fails Whether the records cannot be written down, so no file may be renamed.
     * @param \Closure(array<array-key, string>): void|null $onKeep Looks at the files as their records are written down.
     * @param list<string> $waiting The title folders whose records wait to be given back.
     * @noinspection PhpMissingParentConstructorInspection
     */
    public function __construct(
        private readonly bool $fails = false,
        private readonly ?\Closure $onKeep = null,
        public array $waiting = [],
    ) {}

    #[\Override]
    public function keep(array $moves, RenamedFilePlace $place, int $undoes = 0): Result
    {
        $this->kept[] = ['moves' => $moves, 'place' => $place];
        if ($this->onKeep !== null) {
            ($this->onKeep)($moves);
        }

        return $this->fails ? Result::databaseFailure('the records could not be written down') : Result::success('written down');
    }

    #[\Override]
    public function keepFolder(string $oldFolder, string $newFolder): Result
    {
        return $this->keep([$oldFolder => $newFolder], RenamedFilePlace::Held);
    }

    #[\Override]
    public function landed(array $at): void
    {
        $this->landed[] = $at;
    }

    #[\Override]
    public function folderMoved(string $oldFolder, string $newFolder): void
    {
        $this->calls[] = 'folder ' . $oldFolder . ' > ' . $newFolder;
    }

    #[\Override]
    public function waitsFor(string $titlePath): bool
    {
        return in_array($titlePath, $this->waiting, true);
    }

    #[\Override]
    public function settle(string $titlePath): ?string
    {
        $this->calls[] = 'settle ' . $titlePath;

        return null;
    }

    #[\Override]
    public function beginRun(): void
    {
        $this->calls[] = 'begin';
    }

    #[\Override]
    public function endRun(): void
    {
        $this->calls[] = 'end';
    }
}
