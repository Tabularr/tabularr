<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaFileRepository;
use App\Library\Rename\SidecarFiles;
use App\Library\Scanner\MediaPartParser;

/**
 * Reads the parts a video can be joined with, from its folder on disk and from the library.
 *
 * Both must name the same parts. The folder says which names stack, by the rule
 * {@see MediaPartParser} reads, and the library says they are one title's items at those part
 * numbers, of the same entries. Two films named `Kill Part 1` and `Kill Part 2` are two titles, so
 * they do not join. A set that may go on under another spelling is left whole, because its other
 * parts would stay behind.
 */
class JoinableStackReader
{
    public function __construct(
        private readonly MediaFileRepository     $mediaFileRepository,
        private readonly MediaIdentityRepository $mediaIdentityRepository,
        private readonly MediaPartParser         $mediaPartParser,
        private readonly SidecarFiles            $sidecarFiles,
        private readonly ResultHandler           $resultHandler,
    ) {}

    /** @return Result<JoinableStack> */
    public function read(string $videoPath): Result
    {
        $path = PathNormalizer::normalize($videoPath);
        $folder = dirname($path);
        $name = basename($path);

        // A row the database did not answer about fails the read, because a file reported as not
        // in the library would be skipped as if it were.
        $rowRead = $this->mediaFileRepository->findLiveFileByPath($path)->log($this->resultHandler, __METHOD__);
        if ($rowRead->isFailure()) {
            return Result::databaseFailure('The database did not answer about the file')->withCause($rowRead);
        }
        $row = $rowRead->getValue();
        $item = null;
        if ($row !== null) {
            $read = $this->mediaIdentityRepository->findMediaItemById(RowCast::int($row['media_item_id'] ?? null))->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                return Result::databaseFailure('The database did not answer for the item of the file')->withCause($read);
            }
            $item = $read->getValue();
        }
        if ($item === null) {
            return self::found(JoinableStack::problem(JoinableStackProblem::NotIndexed));
        }
        $linked = $this->mediaIdentityRepository->findEntryIdsForItem(RowCast::int($item['id'] ?? null))->log($this->resultHandler, __METHOD__);
        if ($linked->isFailure()) {
            return Result::databaseFailure('The database did not answer for the episodes of the file')->withCause($linked);
        }
        // A film's video and an episode's stack, and a video nothing identified or an extra does not.
        $onEpisodes = $linked->getValue() !== [];
        $title = $this->mediaIdentityRepository->findTitleById(RowCast::int($item['media_title_id'] ?? null))->log($this->resultHandler, __METHOD__);
        if ($title->isFailure()) {
            return Result::databaseFailure('The database did not answer for the title of the file')->withCause($title);
        }
        $isMovie = RowCast::string($title->getValue()['kind'] ?? '') === MediaKind::Movie->titleKind();
        if (RowCast::string($item['kind'] ?? '') !== MediaItemKind::MEDIA || (!$onEpisodes && !$isMovie)) {
            return self::found(JoinableStack::problem(JoinableStackProblem::NoStack));
        }

        $listed = $this->sidecarFiles->folderNames($folder)->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return Result::fileSystemFailure('Could not list the folder of the parts')->withCause($listed);
        }
        $siblings = array_values(array_filter(
            $listed->getValue(),
            static fn(string $other): bool => $other !== $name && SidecarFiles::isVideo($other),
        ));

        // A film and an episode stack by the same words, and no other item has a part above 1.
        $stacks = $this->mediaPartParser->stacks($name, $siblings, MediaKind::Movie);
        if ($stacks === []) {
            return self::found(JoinableStack::problem(JoinableStackProblem::NoStack));
        }
        $stack = $stacks[0];
        if (count($stacks) > 1 || $stack->holdsOnePartTwice() || $stack->holdsMoreThanStated()) {
            return self::found(JoinableStack::problem(JoinableStackProblem::Ambiguous));
        }
        $loose = $stack->looseSibling($siblings);
        if ($loose !== null) {
            return self::found(JoinableStack::problem(JoinableStackProblem::LooseSibling, $loose));
        }

        $titleFiles = $this->mediaIdentityRepository->findLiveTitleFiles(RowCast::int($item['media_title_id'] ?? null))
            ->log($this->resultHandler, __METHOD__);
        if ($titleFiles->isFailure()) {
            return Result::databaseFailure('Could not read the parts the library holds')->withCause($titleFiles);
        }
        $indexed = [];
        $items = [];
        foreach ($titleFiles->getValue() as $file) {
            if ($file['item_kind'] === MediaItemKind::MEDIA && $file['item_linked'] === $onEpisodes) {
                $indexed[PathNormalizer::normalize($file['file_path'])] = $file['item_part'];
                $items[PathNormalizer::normalize($file['file_path'])] = $file['media_item_id'];
            }
        }

        $paths = [];
        $firstEntries = null;
        foreach ($stack->namesByPart as $part => $names) {
            $partPath = PathNormalizer::join($folder, $names[0]);
            if (($indexed[$partPath] ?? null) !== $part) {
                return self::found(JoinableStack::problem(JoinableStackProblem::LibraryDiffers, $names[0]));
            }
            $entries = $this->mediaIdentityRepository->findEntryIdsForItem($items[$partPath] ?? 0)->log($this->resultHandler, __METHOD__);
            if ($entries->isFailure()) {
                return Result::databaseFailure('Could not read the episodes of the parts')->withCause($entries);
            }
            $firstEntries ??= $entries->getValue();
            if ($entries->getValue() !== $firstEntries) {
                return self::found(JoinableStack::problem(JoinableStackProblem::LibraryDiffers, $names[0]));
            }
            $paths[$part] = $partPath;
        }

        $missing = $stack->missingPart();
        if ($missing !== null) {
            return self::found(JoinableStack::problem(JoinableStackProblem::MissingPart, (string) $missing));
        }
        $joinedStem = $stack->joinedStem();
        if ($joinedStem === '') {
            return self::found(JoinableStack::problem(JoinableStackProblem::NoName));
        }

        return self::found(JoinableStack::of($stack->part, $paths, $joinedStem));
    }

    /** @return Result<JoinableStack> */
    private static function found(JoinableStack $stack): Result
    {
        return Result::successWithObject($stack, '', LogLevel::Debug);
    }
}
