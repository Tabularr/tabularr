<?php

declare(strict_types=1);

namespace App\Tasks\Facts;

use App\Config\Model\MediaKind;
use App\Core\ScriptTaskApi;
use App\Core\Utils\Cast;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Exclusions\ExtensionListParser;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;

/**
 * Where a file sits in the library, answered in strings, lists and enums.
 *
 * A script task and the Find tasks read the library through this class, so no repository, row
 * or resolver reaches them.
 */
#[ScriptTaskApi('Where a file sits: its title folder, its kind, its live siblings, episode labels, and extension lists.')]
final readonly class LibraryLookups
{
    public function __construct(
        private TitlePathResolver       $titlePathResolver,
        private MediaTypeClassifier     $mediaTypeClassifier,
        private MediaFileRepository     $mediaFileRepository,
        private MediaIdentityRepository $mediaIdentityRepository,
        private ExtensionGroupService   $extensionGroupService,
    ) {}

    /** The title folder that holds the path, or '' when no library owns it. */
    public function titlePath(string $path): string
    {
        return $this->titlePathResolver->getTitlePath($path);
    }

    /** The path below its title folder, or the whole path without its leading slash when none holds it. */
    public function relativePath(string $path): string
    {
        return $this->titlePathResolver->getRelativePath($path);
    }

    /** The kind of media at the path, or null when its library is left at Unknown or none owns it. */
    public function mediaKind(string $path): ?MediaKind
    {
        return $this->mediaTypeClassifier->getMediaKind($path);
    }

    /**
     * The paths of the other live files of the episodes the file holds, as {@see episodeSiblings()}
     * finds them, newest first.
     *
     * @return list<string>
     */
    public function episodeSiblingPaths(string $path): array
    {
        return array_keys($this->episodeSiblings($path)['files']);
    }

    /**
     * The entry IDs of the episodes the file holds, and the other live files that hold one of them, by
     * path, each with the ones it holds, newest first: its copies, a file that holds one of its episodes
     * alone or beside others, and their side files. Both are empty when the path has no live row or its
     * line names no episode, so a file whose episode did not resolve has no siblings. They are empty too
     * when the database did not answer, which the database layer logs, so a run then names no tracked
     * twin for the file and still says that the media manager does not track it.
     *
     * @return array{episodes: list<int>, files: array<string, list<int>>}
     */
    public function episodeSiblings(string $path): array
    {
        $none = ['episodes' => [], 'files' => []];
        $read = $this->mediaFileRepository->findLiveFileByPath($path);
        if ($read->isFailure()) {
            return $none;
        }
        $row = $read->getValue();
        $mediaItemId = RowCast::int($row['media_item_id'] ?? null);
        $episodes = array_values(array_map(Cast::toInt(...), Json::decodeStoredArrayOrEmpty(RowCast::string($row['media_entry_ids'] ?? '[]'))));
        if ($mediaItemId < 1 || $episodes === []) {
            return $none;
        }

        $ownId = RowCast::int($row['media_file_id'] ?? null);
        $siblings = $this->mediaFileRepository->findLiveFilesOfIdentity($mediaItemId);
        if ($siblings->isFailure()) {
            return $none;
        }
        $files = [];
        foreach ($siblings->getValue() as $sibling) {
            if ($sibling['id'] !== $ownId) {
                $files[$sibling['file_path']] = $sibling['entry_ids'];
            }
        }

        return ['episodes' => $episodes, 'files' => $files];
    }

    /**
     * The season and the episode number of each entry id, in one statement. An id with no season
     * or episode number is left out.
     *
     * @param list<int> $entryIds
     * @return array<int, array{int, int}>
     */
    public function episodeNumbers(array $entryIds): array
    {
        return array_map(
            static fn(array $pair): array => [$pair['season'], $pair['episode']],
            $this->mediaIdentityRepository->findSeasonEpisodeByEntryIds($entryIds),
        );
    }

    /**
     * The code of the episodes one file holds, such as `S01E02-E03`, or an empty string for none.
     *
     * @param list<array{int, int}> $numbers Each episode's season and number, from {@see episodeNumbers()}.
     */
    public function episodeCode(array $numbers): string
    {
        return EpisodeCode::ofFile($numbers);
    }

    /**
     * An extension list with every `@group` expanded through the merged extension groups.
     * Extensions come back lowercase, without a dot and once each, and a group that matched
     * nothing is named in `unknown_groups`.
     *
     * @param list<string> $extensions
     * @return array{extensions: list<string>, unknown_groups: list<string>}
     */
    public function expandExtensions(array $extensions): array
    {
        $unknown = [];
        $expanded = ExtensionListParser::parse(implode(',', $extensions), $this->extensionGroupService->getMergedGroups(), $unknown);

        return ['extensions' => $expanded, 'unknown_groups' => $unknown];
    }
}
