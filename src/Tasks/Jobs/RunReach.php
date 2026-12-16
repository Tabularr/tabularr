<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\TaskDefinition;

/**
 * How far the hold of one run on its paths reaches, which depends on what its task does.
 *
 * A run holds each of its paths, so no other run starts on the same one. A run that changes files
 * also holds every file and folder under a folder it was given, because it may move the file
 * another run was given. A dry run changes nothing and holds its own paths alone.
 *
 * A run on a whole library holds what is in it only when its task renames, moves, or deletes the
 * files it is given, as {@see TaskDefinition::movesFiles()} says. Any other, such as a conversion,
 * can work for days, and every import into the library would wait for it, so it holds the library's
 * folder alone. Each run still claims a file for the time it changes it, so the two never work on
 * one file at once.
 */
final readonly class RunReach
{
    private function __construct(
        public bool $changesFiles,
        private bool $movesFiles,
        private bool $runsEverywhere,
        private WholeLibraryFolders $libraries,
    ) {}

    /** @param array<string, mixed> $options The run's options. */
    public static function of(?TaskDefinition $task, array $options, WholeLibraryFolders $libraries): self
    {
        // A task that is not installed any more is taken as one that moves files, the wider hold.
        return new self(
            !($task?->runsDry($options) ?? false),
            $task?->movesFiles() ?? true,
            Cast::toBool($options['run_all'] ?? false),
            $libraries,
        );
    }

    /** The reach of a run that moves files, for a caller that knows no library. */
    public static function ofEverything(): self
    {
        return new self(true, true, false, WholeLibraryFolders::of([]));
    }

    /** Whether the run holds what is under this path of its own. */
    public function holdsWhatIsUnder(string $path): bool
    {
        return $this->changesFiles && ($this->movesFiles || !$this->libraries->holds($path));
    }

    /**
     * The paths the run holds, which are those it was given. A run over every library was given
     * none, so one that moves files holds the folder of each library.
     *
     * @param array<string> $targetPaths
     * @return list<string>
     */
    public function pathsHeld(array $targetPaths): array
    {
        return $targetPaths === [] && $this->runsEverywhere && $this->changesFiles && $this->movesFiles
            ? $this->libraries->libraryFolders
            : array_values($targetPaths);
    }

    /**
     * The reach of another run, judged by the same libraries.
     *
     * @param array<string, mixed> $options
     */
    public function ofRun(?TaskDefinition $task, array $options): self
    {
        return self::of($task, $options, $this->libraries);
    }
}
