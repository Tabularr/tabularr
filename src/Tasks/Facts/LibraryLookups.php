<?php

declare(strict_types=1);

namespace App\Tasks\Facts;

use App\Config\Model\MediaKind;
use App\Core\ScriptTaskApi;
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
     * The paths of the other live files of the episodes the file holds, its copies and their side
     * files among them, newest first. The list is empty when the path has no live row or its line
     * names no episode, so a file whose episode did not resolve has no siblings. It is empty too when the database did not answer,
     * which the database layer logs, so a run then names no tracked twin for the file and still
     * says that the media manager does not track it.
     *
     * @return list<string>
     */
    public function episodeSiblingPaths(string $path): array
    {
        $read = $this->mediaFileRepository->findLiveFileByPath($path);
        if ($read->isFailure()) {
            return [];
        }
        $row = $read->getValue();
        $mediaItemId = RowCast::int($row['media_item_id'] ?? null);
        if ($mediaItemId < 1 || RowCast::string($row['media_entry_ids'] ?? '[]') === '[]') {
            return [];
        }

        $ownId = RowCast::int($row['media_file_id'] ?? null);
        $siblings = $this->mediaFileRepository->findLiveFilesOfIdentity($mediaItemId);
        if ($siblings->isFailure()) {
            return [];
        }
        $paths = [];
        foreach ($siblings->getValue() as $sibling) {
            if ($sibling['id'] !== $ownId) {
                $paths[] = $sibling['file_path'];
            }
        }

        return $paths;
    }

    /**
     * The `season.episode` label of each entry id, in one statement. An id with no season or
     * episode number is left out.
     *
     * @param list<int> $entryIds
     * @return array<int, string> Entry id to `season.episode`.
     */
    public function episodeLabels(array $entryIds): array
    {
        $labels = [];
        foreach ($this->mediaIdentityRepository->findSeasonEpisodeByEntryIds($entryIds) as $id => $pair) {
            $labels[$id] = $pair['season'] . '.' . $pair['episode'];
        }

        return $labels;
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
