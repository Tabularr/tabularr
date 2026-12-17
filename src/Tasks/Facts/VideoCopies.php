<?php

declare(strict_types=1);

namespace App\Tasks\Facts;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Models\Result;
use App\Core\ScriptTaskApi;
use App\Library\Files\VideoCopyRepository;

/**
 * The other live videos that hold what a video holds, the other files of its episodes or of its
 * film, at the same part, each with the edition its name, Radarr, or a media server gives it.
 *
 * Each answer says whether the library placed the file at all: an episode file whose episode did not
 * resolve, or a file on a film's extra, is not placed, so it has no copies to compare.
 */
#[ScriptTaskApi('The other live videos of the episodes or the film a file holds, with their editions.')]
final readonly class VideoCopies
{
    public function __construct(
        private VideoCopyRepository $repository,
        private LibraryLookups $libraryLookups,
    ) {}

    /**
     * The other videos on any episode the file holds.
     *
     * @param list<string> $extensions The extensions of a video, `@video` groups included.
     * @return Result<array{placed: bool, edition: ?string, copies: list<array{path: string, edition: ?string}>}>
     */
    public function ofEpisodeFile(string $path, array $extensions): Result
    {
        return $this->repository->episodeCopies($path, $this->expanded($extensions));
    }

    /**
     * The other videos of the film the file holds.
     *
     * @param list<string> $extensions The extensions of a video, `@video` groups included.
     * @return Result<array{placed: bool, edition: ?string, copies: list<array{path: string, edition: ?string}>}>
     */
    public function ofMovieFile(string $path, array $extensions): Result
    {
        return $this->repository->movieCopies($path, $this->expanded($extensions));
    }

    /**
     * The search condition on the file `mf` that another video holds one of its episodes, the
     * same rule {@see ofEpisodeFile()} reads by, for {@see LiveFileQuery::select()}.
     *
     * @param list<string> $extensions The extensions of a video, `@video` groups included.
     */
    public function episodeSearch(array $extensions, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        return VideoCopyRepository::episodeCopyCondition($this->expanded($extensions), $allocator);
    }

    /**
     * The search condition on the file `mf` that another video holds its film, the same rule
     * {@see ofMovieFile()} reads by, for {@see LiveFileQuery::select()}.
     *
     * @param list<string> $extensions The extensions of a video, `@video` groups included.
     */
    public function movieSearch(array $extensions, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        return VideoCopyRepository::movieCopyCondition($this->expanded($extensions), $allocator);
    }

    /**
     * @param list<string> $extensions
     * @return list<string>
     */
    private function expanded(array $extensions): array
    {
        return array_values(array_map(
            static fn(string $extension): string => ltrim(strtolower($extension), '.'),
            $this->libraryLookups->expandExtensions($extensions)['extensions'],
        ));
    }
}
