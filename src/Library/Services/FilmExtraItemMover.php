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
 * {@see FilmFileRoleParser} reads as an extra, finds or creates the extra exactly as a scan
 * would, and moves each video onto a line of the extra with its replaced versions. The line of each
 * side file that names such a video follows it, and the line of a side file of the extra that names
 * no video takes the extra. A replaced version is a row with the same key, or a row a rename or
 * conversion chain leads from into one that moves. Re-read Names runs it, and V154 leaves that
 * refresh owed to every movie library.
 *
 * Nothing is deleted and no path changes. Only `media_files.media_item_id` moves, only off a line
 * of the film, and the film's line keeps its id and the film's own timeline. Running it again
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
        $hops = [];
        $followed = $this->followHistory($rows, $assigned, $hops);
        if ($followed->isFailure()) {
            return Result::databaseFailure($followed->getMessage());
        }
        $assigned = $followed->getValue();

        $moved = $this->mediaWriteTransaction->run(fn(): Result => $this->relink($titleId, $rows, $assigned, $hops, $now));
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
     * until no new row is found. Only this title's rows on a line of the film's videos are followed,
     * so a chain never pulls a file out of another title or another extra.
     *
     * @param list<array{id: int, file_path: string, file_extension: string, live: bool, media_item_id: int, item_kind: string, media_title_id: int, title_path: string}> $rows
     * @param array<int, string> $assigned
     * @param list<array{int, int}> $hops Filled with each hop followed, as the earlier row and the later.
     * @return Result<array<int, string>>
     */
    private function followHistory(array $rows, array $assigned, array &$hops): Result
    {
        $onTitleItem = [];
        foreach ($rows as $row) {
            if ($row['item_kind'] === MediaItemKind::MEDIA) {
                $onTitleItem[$row['id']] = true;
            }
        }

        $frontier = array_keys($assigned);
        while ($frontier !== []) {
            $read = $this->mediaFileEventRepository->findHopsInto($frontier);
            if ($read->isFailure()) {
                return $read;
            }
            $frontier = [];
            foreach ($read->getValue() as $hop) {
                if (isset($onTitleItem[$hop['from']]) && !isset($assigned[$hop['from']]) && isset($assigned[$hop['to']])) {
                    $assigned[$hop['from']] = $assigned[$hop['to']];
                    $frontier[] = $hop['from'];
                    $hops[] = [$hop['from'], $hop['to']];
                }
            }
        }

        return Result::successWithArray($assigned);
    }

    /**
     * Moves each assigned video row that sits on a line of the film onto a line of its extra.
     *
     * The rows of one key are joined into physical files, by the same path and by the rename and
     * conversion chain, and each video file takes a line of its own, the oldest first, so two copies
     * of one trailer are two lines of the one extra. A file whose rows nothing joins is a file of its
     * own, so nothing moves onto another file's line on a guess. A side file keeps its own line: one
     * that names a video that moves follows it by the triggers of
     * {@see \App\Core\Database\Schema\CurrentSchema::sideFileLineTriggers()}, and one that names no
     * video takes the extra, as a scan gives it.
     *
     * @param list<array{id: int, file_path: string, file_extension: string, live: bool, media_item_id: int, item_kind: string, media_title_id: int, title_path: string}> $rows
     * @param array<int, string> $assigned
     * @param list<array{int, int}> $hops
     * @return Result<array{extras: int, moved: int}> the extras that received a file and the rows moved
     */
    private function relink(int $titleId, array $rows, array $assigned, array $hops, string $now): Result
    {
        $files = self::physicalFiles($rows, $assigned, $hops);
        $itemOfFile = [];
        $firstLine = [];
        foreach ($files as $root => $file) {
            if (!$file['media']) {
                continue;
            }
            if ($file['item'] !== null) {
                $itemOfFile[$root] = $file['item'];
                $firstLine[$file['key']] ??= $file['item'];
                continue;
            }
            $line = isset($firstLine[$file['key']])
                ? $this->mediaIdentityRepository->newLineForExtra($titleId, $file['key'], $now)
                : $this->mediaIdentityRepository->lineForExtra($titleId, $file['key'], $now);
            if ($line->isFailure()) {
                return $line;
            }
            $itemOfFile[$root] = $line->getValue();
            $firstLine[$file['key']] ??= $line->getValue();
        }
        $moved = 0;
        foreach ($files as $root => $file) {
            foreach ($file['ids'] as $id) {
                if (!isset($itemOfFile[$root]) || isset($file['onExtra'][$id])) {
                    continue;
                }
                $relinked = $this->mediaFileLifecycleRepository->relinkMediaFileItem($id, $itemOfFile[$root]);
                if ($relinked->isFailure()) {
                    return $relinked;
                }
                $moved++;
            }
        }
        $sideFiles = $this->placeSideFiles($titleId, $rows, $assigned, $now);
        if ($sideFiles->isFailure()) {
            return $sideFiles;
        }
        $moved += $sideFiles->getValue();
        if ($moved > 0) {
            $this->logger->verbose(sprintf(
                'Moved %s of %s onto its extras.',
                CountFormatter::withNoun($moved, 'file', 'files'),
                LogText::path($rows[0]['title_path']),
            ), LogCategory::forClass(self::class));
        }

        return Result::successWithArray(['extras' => count($firstLine), 'moved' => $moved]);
    }

    /**
     * Gives the extra of its key to the line of each live side file assigned to an extra that names
     * no video and holds no extra yet, and returns the lines changed.
     *
     * @param list<array{id: int, file_path: string, file_extension: string, live: bool, media_item_id: int, item_kind: string, media_title_id: int, title_path: string}> $rows
     * @param array<int, string> $assigned
     * @return Result<int>
     */
    private function placeSideFiles(int $titleId, array $rows, array $assigned, string $now): Result
    {
        $placed = 0;
        foreach ($rows as $row) {
            if (!$row['live'] || $row['item_kind'] !== MediaItemKind::COMPANION || !isset($assigned[$row['id']])) {
                continue;
            }
            $line = $this->mediaIdentityRepository->findMediaItemById($row['media_item_id']);
            if ($line->isFailure()) {
                return $line;
            }
            $held = $line->getValue();
            if ($held === null || ($held['video_item_id'] ?? null) !== null || ($held['media_title_extra_id'] ?? null) !== null) {
                continue;
            }
            $extra = $this->mediaIdentityRepository->findExtraForCompanion($titleId, $assigned[$row['id']]);
            if ($extra->isFailure()) {
                return $extra;
            }
            if ($extra->getValue() === null) {
                continue;
            }
            $written = $this->mediaIdentityRepository->lineForSideFile($titleId, 1, null, [], $extra->getValue(), $now, $row['media_item_id']);
            if ($written->isFailure()) {
                return $written;
            }
            $placed++;
        }

        return Result::successWithInt($placed);
    }

    /**
     * The assigned rows joined into physical files, each keyed by its lowest row, in the order of
     * that row: rows at one path, and rows a hop leads from one to the other, are one file. A file is
     * a video when one of its rows is, and a file a row of which is on an extra's line already keeps
     * that line, the line of its newest such row, so an old version on a line of the film joins the
     * line a scan gave the file. Only the rows on a line of the film move, and a file with none is
     * left out. A side file's rows are left to {@see placeSideFiles()}.
     *
     * @param list<array{id: int, file_path: string, file_extension: string, live: bool, media_item_id: int, item_kind: string, media_title_id: int, title_path: string}> $rows
     * @param array<int, string> $assigned
     * @param list<array{int, int}> $hops
     * @return array<int, array{key: string, media: bool, item: ?int, ids: list<int>, onExtra: array<int, true>}>
     */
    private static function physicalFiles(array $rows, array $assigned, array $hops): array
    {
        $parent = [];
        $byPath = [];
        $byId = [];
        foreach ($rows as $row) {
            if (!isset($assigned[$row['id']]) || !in_array($row['item_kind'], [MediaItemKind::MEDIA, MediaItemKind::EXTRA], true)) {
                continue;
            }
            $byId[$row['id']] = $row;
            $parent[$row['id']] = $row['id'];
            $byPath[$assigned[$row['id']] . "\0" . $row['file_path']][] = $row['id'];
        }
        $find = static function (int $id) use (&$parent): int {
            while ($parent[$id] !== $id) {
                $parent[$id] = $parent[$parent[$id]];
                $id = $parent[$id];
            }

            return $id;
        };
        $join = static function (int $a, int $b) use (&$parent, $find): void {
            [$a, $b] = [$find($a), $find($b)];
            if ($a !== $b) {
                $parent[max($a, $b)] = min($a, $b);
            }
        };
        foreach ($byPath as $ids) {
            foreach ($ids as $id) {
                $join($ids[0], $id);
            }
        }
        foreach ($hops as [$from, $to]) {
            if (isset($parent[$from], $parent[$to]) && $assigned[$from] === $assigned[$to]) {
                $join($from, $to);
            }
        }
        $files = [];
        ksort($byId);
        foreach ($byId as $id => $row) {
            $root = $find($id);
            $files[$root] ??= ['key' => $assigned[$id], 'media' => false, 'item' => null, 'ids' => [], 'onExtra' => [], 'moves' => false];
            $files[$root]['ids'][] = $id;
            $files[$root]['media'] = $files[$root]['media'] || FileTypeService::isPrimaryMediaExtension($row['file_extension']);
            if ($row['item_kind'] === MediaItemKind::EXTRA) {
                $files[$root]['item'] = $row['media_item_id'];
                $files[$root]['onExtra'][$id] = true;
            } else {
                $files[$root]['moves'] = true;
            }
        }
        ksort($files);

        return array_map(
            static fn(array $file): array => ['key' => $file['key'], 'media' => $file['media'], 'item' => $file['item'], 'ids' => $file['ids'], 'onExtra' => $file['onExtra']],
            array_filter($files, static fn(array $file): bool => $file['moves']),
        );
    }
}
