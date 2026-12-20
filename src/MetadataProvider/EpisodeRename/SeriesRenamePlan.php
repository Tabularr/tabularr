<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeRename;

/**
 * What a rename to an episode order does with one series, file by file.
 *
 * `$moves` lists the files to rename in an order in which each new name is free when its turn
 * comes, or held by a file that trades names with it. A series that is left whole has none.
 */
final readonly class SeriesRenamePlan
{
    /** The same plan, stopped as `$stop` says, so no file of it is renamed. */
    public function withStop(SeriesRenameStop $stop): self
    {
        return clone($this, ['stop' => $stop]);
    }

    /**
     * @param array<string, EpisodeRenameFile> $files By path.
     * @param list<string> $moves Paths of $files.
     * @param array<string, list<string>> $after The paths whose files have to leave before a move, by the move's path.
     * @param list<non-empty-list<string>> $rings The files that trade names, where each takes the name of
     *     the next and the last takes the name of the first. They follow one another in $moves.
     * @param string $service The provider the order is of, TMDB's or TVDB's connection type, which Compare Episodes opens on.
     */
    public function __construct(
        public int $titleId,
        public string $title,
        public string $titlePath,
        public string $orderLabel,
        public ?SeriesRenameStop $stop,
        public array $files = [],
        public array $moves = [],
        public array $after = [],
        public string $service = '',
        public array $rings = [],
    ) {}

    /** @return list<string> The files that trade names with the file at `$path`, with it, or none. */
    public function ringOf(string $path): array
    {
        return array_find($this->rings, static fn(array $ring): bool => in_array($path, $ring, true)) ?? [];
    }

    public function file(string $path): ?EpisodeRenameFile
    {
        return $this->files[$path] ?? null;
    }

    /** The number two files of the series would both have, or '' when no two would. */
    public function sharedNumber(): string
    {
        return array_find($this->inState(EpisodeRenameState::Conflict), static fn(EpisodeRenameFile $file): bool => !$file->waits())?->newNumber() ?? '';
    }

    /** How many files outside the specials the series has. */
    public function counted(): int
    {
        return count(array_filter($this->files, static fn(EpisodeRenameFile $file): bool => $file->counts()));
    }

    /** How many of them the order holds. */
    public function held(): int
    {
        return count(array_filter($this->files, static fn(EpisodeRenameFile $file): bool => $file->counts()
            && !in_array($file->state, [EpisodeRenameState::NotHeld, EpisodeRenameState::Review], true)));
    }

    /** @return list<EpisodeRenameFile> The files that take another season, by the season they leave. */
    public function changingSeason(): array
    {
        $files = array_values(array_filter(
            array_map(fn(string $path): EpisodeRenameFile => $this->files[$path], $this->moves),
            static fn(EpisodeRenameFile $file): bool => $file->season !== $file->toSeason,
        ));
        usort($files, static fn(EpisodeRenameFile $a, EpisodeRenameFile $b): int => [$a->season, $a->toSeason] <=> [$b->season, $b->toSeason]);

        return $files;
    }

    /**
     * The files in one of these states.
     *
     * @return list<EpisodeRenameFile>
     */
    public function inState(EpisodeRenameState ...$states): array
    {
        return array_values(array_filter($this->files, static fn(EpisodeRenameFile $file): bool => in_array($file->state, $states, true)));
    }
}
