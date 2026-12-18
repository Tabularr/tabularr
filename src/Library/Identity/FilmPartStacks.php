<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Extensions\FileTypeService;
use App\Library\Scanner\FilmFileRole;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaPartParser;

/**
 * Decides the part a movie file is from the other files of its folder, and renumbers the
 * items a stack changes.
 *
 * A film's part follows Plex's stacking rule, which {@see MediaPartParser::stackPart()} reads,
 * so a part belongs to a folder and one file's arrival can change another file's part. A `cd2`
 * scanned alone is part 1. When its `cd1` arrives, the `cd2` item is renumbered to part 2 in
 * place, and `cd1` then takes a new part-1 item. Re-read Names renumbers a library already
 * indexed through {@see renumberTitle()}. See docs/MEDIA_IDENTITY.md "Split files".
 *
 * A second part that stacks onto a film kept loose also names the title after the name its parts
 * share, while the title holds the name its path gave it, which {@see StackedFilmName} reads. See
 * docs/MEDIA_IDENTITY.md "A film kept loose in parts".
 */
class FilmPartStacks
{
    public function __construct(
        private readonly MediaIdentityRepository $mediaIdentityRepository,
        private readonly FilmFileRoleParser      $filmFileRoleParser,
        private readonly MediaPartParser         $mediaPartParser,
        private readonly LoggerInterface         $logger,
        private readonly ?StackedFilmName        $stackedFilmName = null,
    ) {}

    /**
     * The part a movie file on its title's item is, after renumbering the items its arrival
     * changes.
     *
     * A feature is the part its name stacks to among the folder's other features. A companion
     * is the part of the feature whose stem it extends at a dot, so `cd2.en.srt` rides `cd2`,
     * and part 1 when none does. A name with no part index is part 1, and nothing is read.
     */
    public function partFor(int $titleId, string $filePath, string $titlePath, string $fileExtension, string $now): int
    {
        $path = PathNormalizer::normalize($filePath);
        $basename = basename($path);
        if (!$this->mediaPartParser->mayStack($basename, MediaKind::Movie)) {
            return 1;
        }
        $isVideo = $fileExtension !== '' && FileTypeService::isPrimaryMediaExtension($fileExtension);
        if ($isVideo && $this->filmFileRoleParser->parse($path, $titlePath) !== FilmFileRole::Feature) {
            return 1;
        }
        $files = $this->mediaIdentityRepository->findLiveTitleFiles($titleId);
        if ($files->isFailure()) {
            $this->logger->warning('Read no part stack for ' . LogText::path($path) . ': ' . $files->getMessage(), LogCategory::forClass(self::class));
            return 1;
        }
        $rows = array_values(array_filter(
            $files->getValue(),
            static fn(array $row): bool => PathNormalizer::normalize($row['file_path']) !== $path,
        ));
        $features = $this->featureNamesByFolder($rows, $titlePath);
        $siblings = $features[dirname($path)] ?? [];

        if (!$isVideo) {
            return $this->companionPart($basename, $siblings);
        }
        $renumbered = $this->renumberTitle($titleId, $rows, $titlePath, $path, $now);
        if ($renumbered->isFailure()) {
            $this->logger->warning('Renumbered no part beside ' . LogText::path($path) . ': ' . $renumbered->getMessage(), LogCategory::forClass(self::class));
        }
        $this->nameAfterItsParts($titleId, $titlePath, dirname($path), [...$siblings, $basename], $now);

        return $this->mediaPartParser->stackPart($basename, $siblings, MediaKind::Movie);
    }

    /**
     * Names the title of a film kept loose after the name its parts share once they stack, while
     * the title holds the name its path gave it, so "Dune - cd1" becomes "Dune" and a name a source
     * or a person gave it stays. A title whose path is a folder, or whose file is not among
     * `$features`, keeps its name. A write that fails is logged and leaves the name, which the next
     * part that arrives names again.
     *
     * @param list<string> $features The names of the title's features in `$folder`, the arriving one included.
     */
    private function nameAfterItsParts(int $titleId, string $titlePath, string $folder, array $features, string $now): void
    {
        if ($this->stackedFilmName === null) {
            return;
        }
        $titlePath = PathNormalizer::normalize($titlePath);
        $own = basename($titlePath);
        if (dirname($titlePath) !== $folder || !in_array($own, $features, true)) {
            return;
        }
        $joined = $this->stackedFilmName->joined($titlePath, array_values(array_filter($features, static fn(string $name): bool => $name !== $own)));
        if ($joined === null || $joined->getTitle() === '') {
            return;
        }
        $renamed = $this->mediaIdentityRepository->renameTitleNamedByItsPath($titleId, $this->stackedFilmName->ofPath($titlePath)->getTitle(), $joined->getTitle(), $now);
        if ($renamed->isFailure()) {
            $this->logger->warning('Named title ' . $titleId . ' after no film in parts: ' . $renamed->getMessage(), LogCategory::forClass(self::class));
        } elseif ($renamed->getValue() > 0) {
            $this->logger->verbose('Named title ' . $titleId . ' "' . LogText::name($joined->getTitle()) . '", the name its parts share.', LogCategory::forClass(self::class));
        }
    }

    /**
     * Renumbers each title item whose features now stack to another part, and returns how many.
     *
     * $arrivingPath names a feature about to be added, which counts as a sibling. An item whose
     * live features stack to different parts, such as a version beside a part, is left as it
     * is, because renumbering it would carry the other file along.
     *
     * @param list<array{id: int, file_path: string, file_extension: string, media_item_id: int, item_kind: string, item_linked: bool, item_part: int}> $liveRows
     * @return Result<int>
     */
    public function renumberTitle(int $titleId, array $liveRows, string $titlePath, ?string $arrivingPath, string $now): Result
    {
        $names = $this->featureNamesByFolder($liveRows, $titlePath);
        if ($arrivingPath !== null) {
            $names[dirname($arrivingPath)][] = basename($arrivingPath);
        }

        $partsByItem = [];
        $storedPart = [];
        foreach ($liveRows as $row) {
            if (!$this->isFeature($row, $titlePath)) {
                continue;
            }
            $path = PathNormalizer::normalize($row['file_path']);
            $basename = basename($path);
            $siblings = $names[dirname($path)] ?? [];
            $own = array_search($basename, $siblings, true);
            if ($own !== false) {
                unset($siblings[$own]);
            }
            $part = $this->mediaPartParser->stackPart($basename, array_values($siblings), MediaKind::Movie);
            $partsByItem[$row['media_item_id']][$part] = true;
            $storedPart[$row['media_item_id']] = $row['item_part'];
        }

        $target = [];
        foreach ($partsByItem as $itemId => $parts) {
            if (count($parts) === 1) {
                $target[$itemId] = (int) array_key_first($parts);
                continue;
            }
            $this->logger->verbose('Left item ' . $itemId . ' on part ' . $storedPart[$itemId] . ', because its films stack to different parts.', LogCategory::forClass(self::class));
        }

        $renumbered = 0;
        foreach ($target as $itemId => $part) {
            if ($part === $storedPart[$itemId] || $this->isLeaving($part, $itemId, $storedPart, $target)) {
                continue;
            }
            $moved = $this->mediaIdentityRepository->renumberTitleItem($titleId, $itemId, $part, $now);
            if ($moved->isFailure()) {
                return Result::databaseFailure($moved->getMessage());
            }
            $this->logger->verbose(sprintf('Renumbered item %d of title %d from part %d to part %d.', $itemId, $titleId, $storedPart[$itemId], $part), LogCategory::forClass(self::class));
            $renumbered++;
        }

        return Result::successWithInt($renumbered);
    }

    /**
     * Whether another item now on $part is itself leaving it. Moving onto that item would merge
     * two films' histories, so the renumbering waits for a later run.
     *
     * @param array<int, int> $storedPart
     * @param array<int, int> $target
     */
    private function isLeaving(int $part, int $itemId, array $storedPart, array $target): bool
    {
        foreach ($storedPart as $otherId => $otherPart) {
            if ($otherId !== $itemId && $otherPart === $part && ($target[$otherId] ?? $otherPart) !== $part) {
                return true;
            }
        }

        return false;
    }

    /**
     * The part of the feature whose stem the companion extends at a dot, the longest such stem.
     *
     * @param list<string> $features
     */
    private function companionPart(string $basename, array $features): int
    {
        $best = null;
        foreach ($features as $feature) {
            $stem = pathinfo($feature, PATHINFO_FILENAME);
            if (str_starts_with($basename, $stem . '.') && ($best === null || strlen($feature) > strlen($best))) {
                $best = $feature;
            }
        }
        if ($best === null) {
            return 1;
        }
        $others = array_values(array_filter($features, static fn(string $feature): bool => $feature !== $best));

        return $this->mediaPartParser->stackPart($best, $others, MediaKind::Movie);
    }

    /**
     * The basenames of the features on the title's own items, by folder.
     *
     * @param list<array{id: int, file_path: string, file_extension: string, media_item_id: int, item_kind: string, item_linked: bool, item_part: int}> $rows
     * @return array<string, list<string>>
     */
    private function featureNamesByFolder(array $rows, string $titlePath): array
    {
        $names = [];
        foreach ($rows as $row) {
            if ($this->isFeature($row, $titlePath)) {
                $path = PathNormalizer::normalize($row['file_path']);
                $names[dirname($path)][] = basename($path);
            }
        }

        return $names;
    }

    /** @param array{id: int, file_path: string, file_extension: string, media_item_id: int, item_kind: string, item_linked: bool, item_part: int} $row */
    private function isFeature(array $row, string $titlePath): bool
    {
        return $row['item_kind'] === MediaItemKind::MEDIA && !$row['item_linked']
            && $row['file_extension'] !== ''
            && FileTypeService::isPrimaryMediaExtension($row['file_extension'])
            && $this->filmFileRoleParser->parse($row['file_path'], $titlePath) === FilmFileRole::Feature;
    }
}
