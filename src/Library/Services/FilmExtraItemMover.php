<?php

declare(strict_types=1);

namespace App\Library\Services;

use App\Config\Model\MediaKindGrain;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\FileTypeService;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemKind;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Scanner\FilmFileRoleParser;

/**
 * Moves the extras a movie library indexed before extras had items onto items of their own,
 * each with its whole history.
 *
 * A trailer or a featurette sat on its film's title item, so the film's item counted it as a
 * version and its history ran into the film's. This finds every video whose path
 * {@see FilmFileRoleParser} reads as an extra, finds or creates the extra's item exactly as a
 * scan would, and moves the video there with its replaced versions and its companions. A
 * replaced version is a row with the same key, or a row a rename or conversion chain leads from
 * into one that moves. Re-read Names runs it, and V154 leaves that refresh owed to every movie
 * library.
 *
 * Nothing is deleted and no path changes. Only `media_files.media_item_id` moves, only off a
 * title item, and the film's item keeps its id and the film's own timeline. Running it again
 * finds nothing left to move. See docs/MEDIA_IDENTITY.md "Film extras".
 */
class FilmExtraItemMover
{
    public function __construct(
        private readonly MediaFileScopeRepository     $mediaFileScopeRepository,
        private readonly MediaFileEventRepository     $mediaFileEventRepository,
        private readonly MediaFileLifecycleRepository $mediaFileLifecycleRepository,
        private readonly MediaIdentityRepository      $mediaIdentityRepository,
        private readonly MediaTypeClassifier          $mediaTypeClassifier,
        private readonly FilmFileRoleParser           $filmFileRoleParser,
        private readonly MediaWriteTransaction        $mediaWriteTransaction,
        private readonly ResultHandler                $resultHandler,
        private readonly LoggerInterface              $logger,
    ) {}

    /**
     * `failed` counts the titles a read or a write failed for, which move nothing and are left
     * for the next run.
     *
     * @param array<array-key, string> $paths Configured library paths, or one of them.
     * @return Result<array{extras: int, moved: int, failed: int}>
     */
    public function moveUnder(array $paths): Result
    {
        $rowsResult = $this->mediaFileScopeRepository->findFilesOnTitleAndExtraItemsUnderPaths($paths)
            ->log($this->resultHandler, __METHOD__);
        if ($rowsResult->isFailure()) {
            return Result::databaseFailure($rowsResult->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $byTitle = [];
        foreach ($rowsResult->getValue() as $row) {
            $byTitle[$row['media_title_id']][] = $row;
        }

        $now = DbClock::now();
        $counts = ['extras' => 0, 'moved' => 0, 'failed' => 0];
        foreach ($byTitle as $titleId => $rows) {
            if ($this->mediaTypeClassifier->getMediaKind($rows[0]['file_path'])?->grain() !== MediaKindGrain::Title) {
                continue;
            }
            $titleCounts = $this->moveTitle($titleId, $rows, $now);
            if ($titleCounts->isFailure()) {
                // One title failing is not a reason to leave the rest, and a second run picks
                // this one up, because nothing it would move has moved.
                $this->logger->warning('Title ' . $titleId . ': ' . $titleCounts->getMessage(), LogCategory::forClass(self::class));
                $counts['failed']++;
                continue;
            }
            $counts['extras'] += $titleCounts->getValue()['extras'];
            $counts['moved'] += $titleCounts->getValue()['moved'];
        }

        return Result::successWithArray($counts, self::sentence($counts), LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What a run did, as one sentence, or an empty string when there was nothing to move.
     *
     * @param array{extras: int, moved: int, failed?: int} $counts
     */
    public static function sentence(array $counts): string
    {
        if ($counts['moved'] === 0) {
            return '';
        }

        return sprintf(
            $counts['extras'] === 1 ? 'Gave %s an item of its own, moving %s.' : 'Gave %s items of their own, moving %s.',
            CountFormatter::withNoun($counts['extras'], 'film extra', 'film extras'),
            CountFormatter::withNoun($counts['moved'], 'file', 'files'),
        );
    }

    /**
     * @param list<array{id: int, file_path: string, file_extension: string, live: bool, media_item_id: int, item_kind: string, media_title_id: int, title_path: string}> $rows
     * @return Result<array{extras: int, moved: int}>
     */
    private function moveTitle(int $titleId, array $rows, string $now): Result
    {
        $titlePath = $rows[0]['title_path'];
        $keyByRow = [];
        $extraKeys = [];
        foreach ($rows as $row) {
            $key = $this->filmFileRoleParser->extraKey($row['file_path'], $titlePath);
            $keyByRow[$row['id']] = $key;
            if (FileTypeService::isPrimaryMediaExtension($row['file_extension'])
                && $this->filmFileRoleParser->parse($row['file_path'], $titlePath)->isExtra()) {
                $extraKeys[$key] = true;
            }
        }
        if ($extraKeys === []) {
            return Result::successWithArray(['extras' => 0, 'moved' => 0]);
        }

        $assigned = [];
        foreach ($keyByRow as $rowId => $key) {
            $extraKey = self::extraKeyFor($key, $extraKeys);
            if ($extraKey !== null) {
                $assigned[$rowId] = $extraKey;
            }
        }
        $followed = $this->followHistory($rows, $assigned);
        if ($followed->isFailure()) {
            return Result::databaseFailure($followed->getMessage());
        }
        $assigned = $followed->getValue();

        $moved = $this->mediaWriteTransaction->run(fn(): Result => $this->relink($titleId, $rows, $assigned, $now));
        if (!$moved instanceof Result) {
            return Result::databaseFailure('The move of title ' . $titleId . '\'s extras did not commit.');
        }
        if ($moved->isFailure()) {
            return Result::databaseFailure($moved->getMessage());
        }

        return $moved;
    }

    /**
     * The extra a row's key belongs to: its own key when it names an extra, else the longest
     * extra key it extends at a dot, the rule a companion follows at scan time.
     *
     * @param array<string, true> $extraKeys
     */
    private static function extraKeyFor(string $key, array $extraKeys): ?string
    {
        if (isset($extraKeys[$key])) {
            return $key;
        }
        $best = null;
        foreach (array_keys($extraKeys) as $extraKey) {
            if (str_starts_with($key, $extraKey . '.') && ($best === null || strlen($extraKey) > strlen($best))) {
                $best = $extraKey;
            }
        }

        return $best;
    }

    /**
     * Adds every row a rename or conversion chain leads from into an assigned row, walking back
     * until no new row is found. Only this title's rows on its title item are followed, so a
     * chain never pulls a file out of another title or another extra.
     *
     * @param list<array{id: int, file_path: string, file_extension: string, live: bool, media_item_id: int, item_kind: string, media_title_id: int, title_path: string}> $rows
     * @param array<int, string> $assigned
     * @return Result<array<int, string>>
     */
    private function followHistory(array $rows, array $assigned): Result
    {
        $onTitleItem = [];
        foreach ($rows as $row) {
            if ($row['item_kind'] === MediaItemKind::TITLE) {
                $onTitleItem[$row['id']] = true;
            }
        }

        $frontier = array_keys($assigned);
        while ($frontier !== []) {
            $hops = $this->mediaFileEventRepository->findHopsInto($frontier);
            if ($hops->isFailure()) {
                return $hops;
            }
            $frontier = [];
            foreach ($hops->getValue() as $hop) {
                if (isset($onTitleItem[$hop['from']]) && !isset($assigned[$hop['from']]) && isset($assigned[$hop['to']])) {
                    $assigned[$hop['from']] = $assigned[$hop['to']];
                    $frontier[] = $hop['from'];
                }
            }
        }

        return Result::successWithArray($assigned);
    }

    /**
     * Moves each assigned row that sits on the title item onto its extra's item.
     *
     * @param list<array{id: int, file_path: string, file_extension: string, live: bool, media_item_id: int, item_kind: string, media_title_id: int, title_path: string}> $rows
     * @param array<int, string> $assigned
     * @return Result<array{extras: int, moved: int}> the extras that received a file and the rows moved
     */
    private function relink(int $titleId, array $rows, array $assigned, string $now): Result
    {
        $itemByKey = [];
        $moved = 0;
        foreach ($rows as $row) {
            $key = $assigned[$row['id']] ?? null;
            if ($key === null || $row['item_kind'] !== MediaItemKind::TITLE) {
                continue;
            }
            if (!isset($itemByKey[$key])) {
                $item = $this->mediaIdentityRepository->findOrCreateExtraItem($titleId, $key, $now);
                if ($item->isFailure()) {
                    return $item;
                }
                $itemByKey[$key] = $item->getValue();
            }
            $relinked = $this->mediaFileLifecycleRepository->relinkMediaFileItem($row['id'], $itemByKey[$key]);
            if ($relinked->isFailure()) {
                return $relinked;
            }
            $moved++;
        }
        if ($moved > 0) {
            $this->logger->verbose(sprintf(
                'Moved %s of %s onto its extras.',
                CountFormatter::withNoun($moved, 'file', 'files'),
                LogText::path($rows[0]['title_path']),
            ), LogCategory::forClass(self::class));
        }

        return Result::successWithArray(['extras' => count($itemByKey), 'moved' => $moved]);
    }
}
