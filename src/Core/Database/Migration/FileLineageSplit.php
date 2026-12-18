<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * Gives each physical file its own line of versions in `media_items`, which a schema step runs.
 *
 * An item held every file of one exact set of episodes, so two copies of an episode, or a file and
 * the file that came in its place under another name, shared one item and one History. This
 * splits every such item into one item per physical file. The rows of an item are joined into one
 * physical file by, in this order, a `media_file_events` row from the old version to the new one,
 * the same path, and a successor written in the same second as the old version was closed with a
 * reason that names a successor. A successor of the same size and edge hash on another item of
 * the same title, which is a file a scan found renamed to another episode, continues the line
 * there too, and the episodes the earlier item named are kept in `media_entry_item_spans` with
 * the time the file was on them. A row whose successor cannot be told for certain ends its line,
 * and its successor starts one, so no row moves on a guess.
 *
 * The line that holds the newest live video or audio file keeps the item's ID, so every reference
 * to the item stays, and every other line gets a new item with the same title, part, and kind and
 * a copy of the item's links with their positions, because it holds the same episodes. The scope
 * says which items are split: every item but a film's extra, a film's extras alone, whose lines
 * the caller then links to their extra, or every item. A version never continues across two
 * extras. While `$sideFilesApart` is false, a side file such as a subtitle stays on the line of the
 * video whose name, now or in an earlier version, starts its own, also when that video left the
 * item they shared, or on the line that keeps the item. While it is true, each side file gets a
 * line of its own of the kind `companion`, with the item's links, part, and extra, which names the
 * line of the video on the item whose name starts its own, the longest such name, in
 * `video_item_id`, or no line where no video's name does, and a new subtitle names the line of the
 * video its file goes with.
 *
 * A subtitle check goes with every line whose video had the bytes it was made on, and one that
 * matches none stays where it was. Where a line holds the same check already, made by Tabularr, it
 * takes the kind and time of a person's check. A new subtitle follows its file, which the caller has set the
 * trigger `media_new_subtitles_follow_file` aside for, because the trigger would move a check with
 * every subtitle row it names, also onto a line whose video never had the check's bytes. A second
 * run finds nothing to split and moves nothing.
 */
final class FileLineageSplit
{
    /** Every item but a film's extra, the scope of {@see \App\Core\Database\Migration\Steps\V355FileLineages}. */
    public const string SCOPE_ALL_BUT_EXTRAS = 'all_but_extras';

    /** A film's extras alone, the scope of {@see \App\Core\Database\Migration\Steps\V356TitleExtras}. */
    public const string SCOPE_EXTRAS = 'extras';

    /** Every item, the scope of {@see \App\Core\Database\Migration\Steps\V357SideFileLines}. */
    public const string SCOPE_ALL = 'all';

    /** The reasons a version was closed with that name a version which came in its place. */
    public const array SUCCESSOR_REASONS = ['renamed', 'moved', 'processed', 'changed', 'consumed', 'joined', 'media_manager_upgraded', 'upload_replaced'];

    /**
     * The extensions of a video or audio file, as {@see \App\Library\Extensions\FileTypeService::primaryMediaExtensions()}
     * named them when the step shipped. A file with no extension counts as one too.
     */
    private const array MEDIA_EXTENSIONS = [
        'mkv', 'mp4', 'm4v', 'mov', 'avi', 'webm', 'wmv', 'wmx', 'asf', 'flv', 'f4v', 'ts', 'mts', 'm2ts', 'vob', 'mpg', 'mpeg', 'm2v', 'divx', 'xvid', 'rm', 'rmvb',
        '3gp', '3g2', 'ogv', 'dv', 'mp3', 'flac', 'aac', 'ogg', 'opus', 'wav', 'aiff', 'aif', 'alac', 'm4a', 'wma', 'mka', 'oga', 'ra', 'dts', 'ac3', 'eac3', 'truehd',
        'wv', 'ape', 'mp2', 'mpc', 'spx', 'tak', 'ofr', 'm4b', 'aifc', 'dsf',
    ];

    /**
     * The line that keeps the item, which no root can name, because a root is a file row ID and those
     * start at 1. An item ID would not do, because an item and a file row can share an ID.
     */
    private const int KEEPS_ITEM = 0;

    /**
     * The items read at once, so memory stays the size of a batch on a library of any size. A batch
     * holds whole titles, because a file's versions can sit on two items of one title, so a title of
     * more items than this is a batch of its own.
     */
    private const int ITEMS_PER_BATCH = 4000;

    /** @var array<string, int> */
    private array $counts = [];

    /** @var array<string, array{int, int, string, string}> The link history to write, as the item a file came from, its line, and the span. */
    private array $pendingHistory = [];

    /** @var array<string, bool> */
    private readonly array $mediaExtensions;

    public function __construct(
        private readonly SqliteStatementRunner $runner,
        private readonly LineageStatements $statements,
        private readonly bool $sideFilesApart,
        private readonly string $scope = self::SCOPE_ALL_BUT_EXTRAS,
    ) {
        $this->mediaExtensions = array_fill_keys(self::MEDIA_EXTENSIONS, true);
    }

    /**
     * Splits every item that holds two physical files, inside the caller's transaction.
     *
     * @return Result<array<string, int>> What was placed and moved, by kind.
     */
    public function run(string $now): Result
    {
        $this->counts = ['items_split' => 0, 'lines_made' => 0, 'rows_moved' => 0, 'by_event' => 0, 'by_path' => 0, 'by_time' => 0,
            'across_items' => 0, 'not_placed_for_certain' => 0, 'link_history_rows' => 0, 'links_copied' => 0, 'checks_copied' => 0,
            'checks_moved' => 0, 'checks_unmatched' => 0, 'new_subtitles_followed' => 0, 'side_files_followed' => 0];
        $across = $this->acrossItems();
        if ($across->isFailure()) {
            return $across;
        }
        $titles = $this->titlesToRead($across->getValue());
        if ($titles->isFailure()) {
            return $titles;
        }
        foreach (self::batches($titles->getValue()) as $batch) {
            $done = $this->splitBatch($batch, $across->getValue(), $now);
            if ($done->isFailure()) {
                return $done;
            }
        }
        return Result::successWithArray($this->counts, 'Each file has its own line of versions.', LogLevel::Debug);
    }

    /**
     * The items of the titles in batches of whole titles, each of about {@see self::ITEMS_PER_BATCH}
     * items, because a batch of titles counted by title reads every row of a library whose titles
     * hold many episodes with side files beside them at once.
     *
     * @param array<int, list<int>> $titles Item IDs by title ID.
     * @return list<list<int>>
     */
    private static function batches(array $titles): array
    {
        $batches = [];
        $batch = [];
        foreach ($titles as $items) {
            if ($batch !== [] && count($batch) + count($items) > self::ITEMS_PER_BATCH) {
                $batches[] = $batch;
                $batch = [];
            }
            array_push($batch, ...$items);
        }
        if ($batch !== []) {
            $batches[] = $batch;
        }

        return $batches;
    }

    /**
     * Every version whose next version is on another item of the same title, by an event or by a
     * successor of the same bytes written in the second the version was closed, keyed by the
     * earlier version. A film's extra takes part in neither end.
     *
     * @return Result<array<int, list<int>>>
     */
    private function acrossItems(): Result
    {
        if ($this->scope === self::SCOPE_EXTRAS) {
            return Result::successWithArray([]);
        }
        $reasons = $this->reasonList();
        $read = $this->fetchPairs(new SqlFragment(
            "SELECT o.id AS old_id, n.id AS new_id FROM media_files o
               JOIN media_items oi ON oi.id = o.media_item_id AND oi.kind <> 'extra'
               JOIN media_files n ON n.created_at = o.deleted_at AND n.file_size = o.file_size AND n.edge_hash = o.edge_hash
                AND n.media_item_id <> o.media_item_id AND n.id > o.id
               JOIN media_items ni ON ni.id = n.media_item_id AND ni.media_title_id = oi.media_title_id AND ni.kind <> 'extra'
              WHERE o.deleted_reason IN (SELECT value FROM json_each(:reasons)) AND o.edge_hash IS NOT NULL
             UNION
             SELECT e.media_file_id, e.new_media_file_id FROM media_file_events e
               JOIN media_files o ON o.id = e.media_file_id
               JOIN media_items oi ON oi.id = o.media_item_id AND oi.kind <> 'extra'
               JOIN media_files n ON n.id = e.new_media_file_id AND n.id > o.id AND n.media_item_id <> o.media_item_id
               JOIN media_items ni ON ni.id = n.media_item_id AND ni.media_title_id = oi.media_title_id AND ni.kind <> 'extra'",
            [':reasons' => [$reasons, SQLITE3_TEXT]],
        ));
        if ($read->isFailure()) {
            return $read;
        }
        $across = [];
        foreach ($read->getValue() as [$old, $new]) {
            $across[$old][] = $new;
        }

        return Result::successWithArray($across);
    }

    /**
     * The items to read, grouped by title: every item of the scope that holds two rows or more,
     * and every item that holds an end of a version continued on another item.
     *
     * @param array<int, list<int>> $across
     * @return Result<array<int, list<int>>> Item IDs by title ID.
     */
    private function titlesToRead(array $across): Result
    {
        $rows = $this->fetchPairs(new SqlFragment(
            'SELECT i.id, i.media_title_id FROM media_items i
              WHERE ' . $this->scopeCondition() . " AND i.id IN (SELECT f.media_item_id FROM media_files f WHERE f.media_item_id IS NOT NULL GROUP BY f.media_item_id HAVING COUNT(*) > 1)",
            [],
        ));
        if ($rows->isFailure()) {
            return $rows;
        }
        $titles = [];
        foreach ($rows->getValue() as [$item, $title]) {
            $titles[$title][$item] = true;
        }
        $ends = array_keys($across);
        foreach ($across as $news) {
            array_push($ends, ...$news);
        }
        foreach (array_chunk(array_values(array_unique($ends)), 5000) as $chunk) {
            $read = $this->fetchPairs(new SqlFragment(
                'SELECT i.id, i.media_title_id FROM media_files f JOIN media_items i ON i.id = f.media_item_id
                  WHERE f.id IN (SELECT value FROM json_each(:ids))',
                [':ids' => [self::json($chunk), SQLITE3_TEXT]],
            ));
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as [$item, $title]) {
                $titles[$title][$item] = true;
            }
        }
        ksort($titles);

        return Result::successWithArray(array_map(static fn(array $items): array => array_keys($items), $titles));
    }

    /**
     * The condition on an item `i` that it is in the split's scope. A film's extra was one item until
     * its key's index stopped being unique, so it was split apart from every other item, and the step
     * that gives each side file a line of its own splits every item.
     */
    private function scopeCondition(): string
    {
        return match ($this->scope) {
            self::SCOPE_EXTRAS => "i.kind = 'extra'",
            self::SCOPE_ALL => '1',
            default => "i.kind <> 'extra'",
        };
    }

    /**
     * Splits the items of one batch of titles.
     *
     * @param list<int> $itemIds
     * @param array<int, list<int>> $across
     * @return Result<null>
     */
    private function splitBatch(array $itemIds, array $across, string $now): Result
    {
        $rows = $this->readRows($itemIds);
        if ($rows->isFailure()) {
            return $rows;
        }
        /** @var array<int, array{id: int, item: int, path: string, name: string, media: bool, ext: string, size: int, hash: ?string, created: string, deleted: ?string, reason: ?string}> $byId */
        $byId = $rows->getValue();
        $events = $this->readEvents(array_keys($byId));
        if ($events->isFailure()) {
            return $events;
        }
        $components = $this->physicalFiles($byId, $events->getValue(), $across);
        $items = $this->readItems($itemIds);
        if ($items->isFailure()) {
            return $items;
        }
        $checks = $this->readChecks($itemIds);
        if ($checks->isFailure()) {
            return $checks;
        }

        $placed = $this->placeLines($byId, $components, $items->getValue(), $now);
        if ($placed->isFailure()) {
            return $placed;
        }
        $checked = $this->placeChecks($byId, $checks->getValue());
        if ($checked->isFailure()) {
            return $checked;
        }

        return $this->followNewSubtitles(array_keys($byId));
    }

    /**
     * Joins the rows of a batch into physical files.
     *
     * @param array<int, array{id: int, item: int, path: string, name: string, media: bool, ext: string, size: int, hash: ?string, created: string, deleted: ?string, reason: ?string}> $byId
     * @param array<int, list<int>> $events Later versions by earlier version.
     * @param array<int, list<int>> $across
     * @return array<int, non-empty-list<int>> Row IDs by the lowest row ID of their physical file.
     */
    private function physicalFiles(array $byId, array $events, array $across): array
    {
        $union = new LineageUnion(array_keys($byId));
        foreach ($events as $old => $news) {
            foreach ($news as $new) {
                if ($new > $old && $union->join($old, $new)) {
                    $this->counts[$byId[$old]['item'] === $byId[$new]['item'] ? 'by_event' : 'across_items']++;
                }
            }
        }

        $byItemPath = [];
        $byItemTime = [];
        foreach ($byId as $id => $row) {
            $byItemPath[$row['item'] . "\0" . $row['path']][] = $id;
            $byItemTime[$row['item'] . "\0" . $row['created']][] = $id;
        }
        foreach ($byItemPath as $ids) {
            for ($i = 1, $n = count($ids); $i < $n; $i++) {
                $previous = $ids[$i - 1];
                if ($byId[$previous]['deleted'] !== null && !$union->hasSuccessor($previous) && $union->join($previous, $ids[$i])) {
                    $this->counts['by_path']++;
                }
            }
        }

        foreach ($byId as $id => $row) {
            if ($row['deleted'] === null || $union->hasSuccessor($id) || !in_array($row['reason'], self::SUCCESSOR_REASONS, true)) {
                continue;
            }
            $candidates = [];
            foreach ($byItemTime[$row['item'] . "\0" . $row['deleted']] ?? [] as $candidate) {
                $next = $byId[$candidate];
                if ($candidate > $id && !$union->hasPredecessor($candidate) && $next['media'] === $row['media'] && ($row['media'] || $next['ext'] === $row['ext'])) {
                    $candidates[$candidate] = true;
                }
            }
            foreach ($across[$id] ?? [] as $candidate) {
                if (isset($byId[$candidate]) && !$union->hasPredecessor($candidate)) {
                    $candidates[$candidate] = true;
                }
            }
            if (count($candidates) !== 1) {
                $this->counts['not_placed_for_certain']++;
                continue;
            }
            $next = (int) array_key_first($candidates);
            if ($union->join($id, $next)) {
                $this->counts[$byId[$next]['item'] === $row['item'] ? 'by_time' : 'across_items']++;
            }
        }

        return $union->components();
    }

    /**
     * Gives each physical file its line: the item it is homed on, or a new item with the same
     * links, and moves the rows that are on another item.
     *
     * @param array<int, array{id: int, item: int, path: string, name: string, media: bool, ext: string, size: int, hash: ?string, created: string, deleted: ?string, reason: ?string}> $byId
     * @param array<int, non-empty-list<int>> $components
     * @param array<int, array{title: int, part: int, kind: string, created: string}> $items
     * @return Result<null>
     */
    private function placeLines(array $byId, array $components, array $items, string $now): Result
    {
        // A physical file is homed on the item of its newest version, which is where the file is now,
        // and a side file on the item of the video it shared an item with.
        $homed = [];
        foreach ($this->homesOf($byId, $components) as $root => $home) {
            $homed[$home][] = $root;
        }
        $statements = $this->statements;
        foreach ($homed as $home => $roots) {
            $targets = $this->targetsOnItem($byId, $components, $roots);
            $lines = $this->linesOf($targets);
            if (count($lines) > 1) {
                $this->counts['items_split']++;
            }
            $itemOfLine = [self::KEEPS_ITEM => $home];
            foreach ($lines as $line) {
                if ($line === self::KEEPS_ITEM) {
                    continue;
                }
                $item = $items[$home] ?? null;
                if ($item === null) {
                    return Result::databaseFailure('Could not read item ' . $home . ' to give a file its own line.');
                }
                $created = min(array_map(static fn(int $id): string => $byId[$id]['created'], $components[$line]));
                $newItem = $this->sideFilesApart && !$byId[max($components[$line])]['media']
                    ? $statements->copyItemForSideFile($home, $created, $now)
                    : $statements->copyItem($home, $created, $now);
                if ($newItem->isFailure()) {
                    return $newItem;
                }
                $itemOfLine[$line] = $newItem->getValue();
                $this->counts['lines_made']++;
                $copied = $statements->copyLinks($home, $newItem->getValue());
                if ($copied->isFailure()) {
                    return $copied;
                }
                $this->counts['links_copied'] += $copied->getValue();
            }
            foreach ($targets as $root => $line) {
                $moved = $this->moveRows($statements, $byId, $components[$root], $itemOfLine[$line], $home);
                if ($moved->isFailure()) {
                    return $moved;
                }
            }
            if ($this->sideFilesApart) {
                $pointed = $this->pointSideFilesAtVideos($byId, $components, $targets, $itemOfLine);
                if ($pointed->isFailure()) {
                    return $pointed;
                }
            }
        }

        return $this->writeLinkHistory();
    }

    /**
     * Names in each side file's new line the line of the video on the same item whose name, without
     * its extension, starts the side file's name, the longest such name, and leaves the line of a side
     * file whose name no video's name starts naming none, so no side file goes with one copy of an
     * episode by a guess.
     *
     * @param array<int, array{id: int, item: int, path: string, name: string, media: bool, ext: string, size: int, hash: ?string, created: string, deleted: ?string, reason: ?string}> $byId
     * @param array<int, non-empty-list<int>> $components
     * @param array<int, int> $targets
     * @param array<int, int> $itemOfLine
     * @return Result<null>
     */
    private function pointSideFilesAtVideos(array $byId, array $components, array $targets, array $itemOfLine): Result
    {
        $videos = array_values(array_filter(array_keys($targets), static fn(int $root): bool => $byId[max($components[$root])]['media']));
        foreach ($targets as $root => $line) {
            if ($line === self::KEEPS_ITEM || $byId[max($components[$root])]['media']) {
                continue;
            }
            $video = $this->videoNamed($byId[max($components[$root])]['name'], $byId, $components, $videos);
            if ($video === null) {
                continue;
            }
            $pointed = $this->statements->pointAtVideo($itemOfLine[$line], $itemOfLine[$targets[$video]]);
            if ($pointed->isFailure()) {
                return $pointed;
            }
            $this->counts['side_files_followed'] += $pointed->getValue();
        }

        return Result::success('Side files point at their videos.', LogLevel::Debug);
    }

    /**
     * Writes the link history the batch's moves noted, one row for each link of each item a line
     * took files from, and forgets it.
     *
     * @return Result<null>
     */
    private function writeLinkHistory(): Result
    {
        $spans = $this->pendingHistory;
        $this->pendingHistory = [];
        foreach ($spans as [$from, $target, $started, $ended]) {
            $kept = $this->statements->keepLinksInHistory($from, $target, $started, $ended);
            if ($kept->isFailure()) {
                return $kept;
            }
            $this->counts['link_history_rows'] += $kept->getValue();
        }

        return Result::success('Lines placed.', LogLevel::Debug);
    }

    /**
     * The item each physical file is homed on: the item of its newest version, and for a side file
     * whose video left the item they shared, as a video a scan found renamed to another episode
     * does, the item that video is homed on, so the side file stays on its video's line.
     *
     * @param array<int, array{id: int, item: int, path: string, name: string, media: bool, ext: string, size: int, hash: ?string, created: string, deleted: ?string, reason: ?string}> $byId
     * @param array<int, non-empty-list<int>> $components
     * @return array<int, int> The home item of each root.
     */
    private function homesOf(array $byId, array $components): array
    {
        $homes = [];
        $mediaOnItem = [];
        foreach ($components as $root => $ids) {
            $newest = $byId[max($ids)];
            $homes[$root] = $newest['item'];
            if ($newest['media']) {
                foreach ($ids as $id) {
                    $mediaOnItem[$byId[$id]['item']][$root] = true;
                }
            }
        }
        if ($this->sideFilesApart) {
            return $homes;
        }
        foreach ($components as $root => $ids) {
            $newest = $byId[max($ids)];
            if ($newest['media']) {
                continue;
            }
            $video = $this->videoNamed($newest['name'], $byId, $components, array_keys($mediaOnItem[$newest['item']] ?? []));
            if ($video !== null && $homes[$video] !== $homes[$root]) {
                $homes[$root] = $homes[$video];
                $this->counts['side_files_followed']++;
            }
        }

        return $homes;
    }

    /**
     * Of the video roots, the one with a version whose name, without its extension, starts the side
     * file's name before a dot, the longest such name winning, or null when none does.
     *
     * @param array<int, array{id: int, item: int, path: string, name: string, media: bool, ext: string, size: int, hash: ?string, created: string, deleted: ?string, reason: ?string}> $byId
     * @param array<int, non-empty-list<int>> $components
     * @param list<int> $videoRoots
     */
    private function videoNamed(string $sideName, array $byId, array $components, array $videoRoots): ?int
    {
        $best = null;
        $bestLength = -1;
        foreach ($videoRoots as $root) {
            foreach ($components[$root] as $id) {
                $name = $byId[$id]['name'];
                $dot = strrpos($name, '.');
                $stem = $dot === false ? $name : substr($name, 0, $dot);
                if ($stem !== '' && str_starts_with($sideName, $stem . '.') && strlen($stem) > $bestLength) {
                    $best = $root;
                    $bestLength = strlen($stem);
                }
            }
        }

        return $best;
    }

    /**
     * The line each physical file homed on an item belongs to, as the root of the line's video or
     * audio file, or {@see self::KEEPS_ITEM} for the line that keeps the item.
     *
     * The video or audio file whose newest version is live and newest keeps the item. Every other
     * such file is a line of its own. A side file is a line of its own while side files go apart,
     * and otherwise joins the line of the video one of whose names starts its own, or the line that
     * keeps the item. A film's extra was left out of the batch, and an item with no video or audio
     * file keeps every side file.
     *
     * @param array<int, array{id: int, item: int, path: string, name: string, media: bool, ext: string, size: int, hash: ?string, created: string, deleted: ?string, reason: ?string}> $byId
     * @param array<int, non-empty-list<int>> $components
     * @param list<int> $roots
     * @return array<int, int> The line of each root.
     */
    private function targetsOnItem(array $byId, array $components, array $roots): array
    {
        $media = [];
        $sideFiles = [];
        foreach ($roots as $root) {
            $newest = $byId[max($components[$root])];
            if ($newest['media']) {
                $media[] = $root;
            } else {
                $sideFiles[] = $root;
            }
        }
        usort($media, static function (int $a, int $b) use ($byId, $components): int {
            $newestA = $byId[max($components[$a])];
            $newestB = $byId[max($components[$b])];

            return [$newestB['deleted'] === null, $newestB['id']] <=> [$newestA['deleted'] === null, $newestA['id']];
        });

        $targets = [];
        foreach ($media as $index => $root) {
            $targets[$root] = $index === 0 ? self::KEEPS_ITEM : $root;
        }
        foreach ($sideFiles as $root) {
            if ($this->sideFilesApart) {
                $targets[$root] = $media === [] && $root === min($sideFiles) ? self::KEEPS_ITEM : $root;
                continue;
            }
            $targets[$root] = $this->videoLineOf($byId[max($components[$root])]['name'], $byId, $components, $targets);
        }

        return $targets;
    }

    /**
     * The line of the video whose name, without its extension, starts the side file's name before a
     * dot, the longest such name winning, or the line that keeps the item when none does.
     *
     * @param array<int, array{id: int, item: int, path: string, name: string, media: bool, ext: string, size: int, hash: ?string, created: string, deleted: ?string, reason: ?string}> $byId
     * @param array<int, non-empty-list<int>> $components
     * @param array<int, int> $targets
     */
    private function videoLineOf(string $sideName, array $byId, array $components, array $targets): int
    {
        $videos = array_values(array_filter(array_keys($targets), static fn(int $root): bool => $byId[max($components[$root])]['media']));
        $video = $this->videoNamed($sideName, $byId, $components, $videos);

        return $video === null ? self::KEEPS_ITEM : $targets[$video];
    }

    /**
     * The distinct lines of the targets, the line that keeps the item first.
     *
     * @param array<int, int> $targets
     * @return list<int>
     */
    private function linesOf(array $targets): array
    {
        $lines = array_values(array_unique($targets));
        sort($lines);

        return $lines;
    }

    /**
     * Moves the rows of one physical file onto its line's item, and notes for the link history the
     * episodes of each other item a row came from, with the time the file was on them.
     *
     * @param array<int, array{id: int, item: int, path: string, name: string, media: bool, ext: string, size: int, hash: ?string, created: string, deleted: ?string, reason: ?string}> $byId
     * @param non-empty-list<int> $ids
     * @return Result<null>
     */
    private function moveRows(LineageStatements $statements, array $byId, array $ids, int $target, int $home): Result
    {
        $cameFrom = [];
        foreach ($ids as $id) {
            $from = $byId[$id]['item'];
            if ($from === $target) {
                continue;
            }
            $moved = $statements->moveRow($id, $target);
            if ($moved->isFailure()) {
                return $moved;
            }
            $this->counts['rows_moved']++;
            if ($from !== $home) {
                $cameFrom[$from][] = $id;
            }
        }
        // Every file that came to the line from one item adds to one span of that item's links, so the
        // video and the subtitles renamed with it leave one history row for each link.
        foreach ($cameFrom as $from => $fromIds) {
            $started = min(array_map(static fn(int $id): string => $byId[$id]['created'], $fromIds));
            $ended = max(array_map(static fn(int $id): string => (string) ($byId[$id]['deleted'] ?? $byId[$id]['created']), $fromIds));
            $key = $from . ':' . $target;
            $span = $this->pendingHistory[$key] ?? [$from, $target, $started, $ended];
            $this->pendingHistory[$key] = [$from, $target, min($span[2], $started), max($span[3], $ended)];
        }

        return Result::success('Rows moved.', LogLevel::Debug);
    }

    /**
     * Puts each check of the batch on every line whose video had the bytes it was made on. A check
     * stays where it is when its item still holds such a video or when no line does.
     *
     * @param array<int, array{id: int, item: int, path: string, name: string, media: bool, ext: string, size: int, hash: ?string, created: string, deleted: ?string, reason: ?string}> $byId
     * @param list<array{id: int, item: int, hash: string, size: int}> $checks
     * @return Result<null>
     */
    private function placeChecks(array $byId, array $checks): Result
    {
        if ($checks === []) {
            return Result::success('No checks to place.', LogLevel::Debug);
        }
        $now = $this->currentItems(array_keys($byId));
        if ($now->isFailure()) {
            return $now;
        }
        $currentItem = $now->getValue();
        $statements = $this->statements;
        foreach ($checks as $check) {
            $lines = [];
            foreach ($byId as $id => $row) {
                if ($row['item'] === $check['item'] && $row['hash'] === $check['hash'] && $row['size'] === $check['size']) {
                    $lines[$currentItem[$id] ?? $row['item']] = true;
                }
            }
            if ($lines === []) {
                $this->counts['checks_unmatched']++;
                continue;
            }
            $lines = array_keys($lines);
            $keep = in_array($check['item'], $lines, true) ? $check['item'] : $lines[0];
            if ($keep !== $check['item']) {
                $moved = $statements->moveCheck($check['id'], $keep);
                if ($moved->isFailure()) {
                    return $moved;
                }
                $this->counts['checks_moved'] += $moved->getValue();
            }
            foreach ($lines as $line) {
                if ($line === $keep) {
                    continue;
                }
                $copied = $statements->copyCheck($check['id'], $line);
                if ($copied->isFailure()) {
                    return $copied;
                }
                $this->counts['checks_copied'] += $copied->getValue();
            }
        }

        return Result::success('Checks placed.', LogLevel::Debug);
    }

    /**
     * Puts each new subtitle of the batch's files on its file's item, or on the line of the video its
     * file goes with while side files go apart, naming the check of the same subtitle and video there
     * when that line holds one, as the trigger the split set aside does.
     *
     * @param list<int> $fileIds
     * @return Result<null>
     */
    private function followNewSubtitles(array $fileIds): Result
    {
        $line = $this->sideFilesApart
            ? '(SELECT COALESCE(i.video_item_id, i.id) FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.id = media_new_subtitles.media_file_id)'
            : '(SELECT f.media_item_id FROM media_files f WHERE f.id = media_new_subtitles.media_file_id)';
        foreach (array_chunk($fileIds, 5000) as $chunk) {
            $ids = [':ids' => [self::json($chunk), SQLITE3_TEXT]];
            $renamed = $this->execute(new SqlFragment(
                'UPDATE media_new_subtitles
                    SET media_subtitle_check_id = (SELECT held.id FROM media_subtitle_checks own
                                                     JOIN media_subtitle_checks held
                                                       ON held.subtitle_hash = own.subtitle_hash AND held.video_edge_hash = own.video_edge_hash
                                                      AND held.video_size = own.video_size AND held.subtitle_kind = own.subtitle_kind
                                                      AND held.media_item_id = ' . $line . '
                                                    WHERE own.id = media_new_subtitles.media_subtitle_check_id)
                  WHERE media_file_id IN (SELECT value FROM json_each(:ids))
                    AND media_item_id <> ' . $line . '
                    AND EXISTS (SELECT 1 FROM media_subtitle_checks own
                                  JOIN media_subtitle_checks held
                                    ON held.subtitle_hash = own.subtitle_hash AND held.video_edge_hash = own.video_edge_hash
                                   AND held.video_size = own.video_size AND held.subtitle_kind = own.subtitle_kind
                                   AND held.media_item_id = ' . $line . '
                                 WHERE own.id = media_new_subtitles.media_subtitle_check_id)',
                $ids,
            ));
            if ($renamed->isFailure()) {
                return $renamed;
            }
            $followed = $this->execute(new SqlFragment(
                'UPDATE media_new_subtitles SET media_item_id = ' . $line . '
                  WHERE media_file_id IN (SELECT value FROM json_each(:ids))
                    AND media_item_id <> ' . $line,
                $ids,
            ));
            if ($followed->isFailure()) {
                return $followed;
            }
            $this->counts['new_subtitles_followed'] += $followed->getValue();
        }

        return Result::success('New subtitles followed their files.', LogLevel::Debug);
    }

    /**
     * Every row of these items, keyed by ID in ID order.
     *
     * @param list<int> $itemIds
     * @return Result<array<int, array{id: int, item: int, path: string, name: string, media: bool, ext: string, size: int, hash: ?string, created: string, deleted: ?string, reason: ?string}>>
     */
    private function readRows(array $itemIds): Result
    {
        $rows = [];
        foreach (array_chunk($itemIds, 5000) as $chunk) {
            $read = $this->fetchAll(new SqlFragment(
                'SELECT id, media_item_id, file_path, filename, file_extension, file_size, hex(edge_hash) AS hash, created_at, deleted_at, deleted_reason
                   FROM media_files WHERE media_item_id IN (SELECT value FROM json_each(:ids))',
                [':ids' => [self::json($chunk), SQLITE3_TEXT]],
            ));
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $row) {
                $ext = strtolower(RowCast::string($row['file_extension'] ?? null));
                $id = RowCast::int($row['id'] ?? null);
                $hash = RowCast::string($row['hash'] ?? null);
                $rows[$id] = [
                    'id' => $id, 'item' => RowCast::int($row['media_item_id'] ?? null), 'path' => RowCast::string($row['file_path'] ?? null),
                    'name' => RowCast::string($row['filename'] ?? null), 'media' => $ext === '' || isset($this->mediaExtensions[$ext]), 'ext' => $ext,
                    'size' => RowCast::int($row['file_size'] ?? null), 'hash' => $hash === '' ? null : $hash, 'created' => RowCast::string($row['created_at'] ?? null),
                    'deleted' => RowCast::nullableString($row['deleted_at'] ?? null), 'reason' => RowCast::nullableString($row['deleted_reason'] ?? null),
                ];
            }
        }
        ksort($rows);

        return Result::successWithArray($rows);
    }

    /**
     * The events from one row of the batch to a later one, keyed by the earlier row.
     *
     * @param list<int> $fileIds
     * @return Result<array<int, list<int>>>
     */
    private function readEvents(array $fileIds): Result
    {
        $known = array_fill_keys($fileIds, true);
        $events = [];
        foreach (array_chunk($fileIds, 5000) as $chunk) {
            $read = $this->fetchPairs(new SqlFragment(
                'SELECT media_file_id, new_media_file_id FROM media_file_events
                  WHERE media_file_id IN (SELECT value FROM json_each(:ids)) AND new_media_file_id IS NOT NULL',
                [':ids' => [self::json($chunk), SQLITE3_TEXT]],
            ));
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as [$old, $new]) {
                if (isset($known[$new])) {
                    $events[$old][] = $new;
                }
            }
        }
        // The earlier version first, so of two parts joined into one file the first part's line goes on.
        ksort($events);

        return Result::successWithArray($events);
    }

    /**
     * @param list<int> $itemIds
     * @return Result<array<int, array{title: int, part: int, kind: string, created: string}>>
     */
    private function readItems(array $itemIds): Result
    {
        $items = [];
        foreach (array_chunk($itemIds, 5000) as $chunk) {
            $read = $this->fetchAll(new SqlFragment(
                'SELECT id, media_title_id, part_number, kind, created_at FROM media_items WHERE id IN (SELECT value FROM json_each(:ids))',
                [':ids' => [self::json($chunk), SQLITE3_TEXT]],
            ));
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $row) {
                $items[RowCast::int($row['id'] ?? null)] = [
                    'title' => RowCast::int($row['media_title_id'] ?? null), 'part' => RowCast::int($row['part_number'] ?? null),
                    'kind' => RowCast::string($row['kind'] ?? null), 'created' => RowCast::string($row['created_at'] ?? null),
                ];
            }
        }

        return Result::successWithArray($items);
    }

    /**
     * @param list<int> $itemIds
     * @return Result<list<array{id: int, item: int, hash: string, size: int}>>
     */
    private function readChecks(array $itemIds): Result
    {
        $checks = [];
        foreach (array_chunk($itemIds, 5000) as $chunk) {
            $read = $this->fetchAll(new SqlFragment(
                'SELECT id, media_item_id, hex(video_edge_hash) AS hash, video_size FROM media_subtitle_checks WHERE media_item_id IN (SELECT value FROM json_each(:ids)) ORDER BY id',
                [':ids' => [self::json($chunk), SQLITE3_TEXT]],
            ));
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as $row) {
                $checks[] = [
                    'id' => RowCast::int($row['id'] ?? null), 'item' => RowCast::int($row['media_item_id'] ?? null),
                    'hash' => RowCast::string($row['hash'] ?? null), 'size' => RowCast::int($row['video_size'] ?? null),
                ];
            }
        }

        return Result::successWithArray($checks);
    }

    /**
     * The item each of these rows is on now.
     *
     * @param list<int> $fileIds
     * @return Result<array<int, int>>
     */
    private function currentItems(array $fileIds): Result
    {
        $items = [];
        foreach (array_chunk($fileIds, 5000) as $chunk) {
            $read = $this->fetchPairs(new SqlFragment(
                'SELECT id, media_item_id FROM media_files WHERE id IN (SELECT value FROM json_each(:ids))',
                [':ids' => [self::json($chunk), SQLITE3_TEXT]],
            ));
            if ($read->isFailure()) {
                return $read;
            }
            foreach ($read->getValue() as [$file, $item]) {
                $items[$file] = $item;
            }
        }

        return Result::successWithArray($items);
    }

    /**
     * The first two columns of each row, as integers.
     *
     * @return Result<list<array{0: int, 1: int}>>
     */
    private function fetchPairs(SqlFragment $query): Result
    {
        $read = $this->fetchAll($query);
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(static function (array $row): array {
            $values = array_values($row);

            return [RowCast::int($values[0] ?? null), RowCast::int($values[1] ?? null)];
        }, $read->getValue()));
    }

    /** @return Result<list<array<string, mixed>>> */
    private function fetchAll(SqlFragment $query): Result
    {
        return $this->runner->fetchAll($query->sql, $query->bindings, 'FileLineageSplit read', LogCategory::forClass(self::class));
    }

    /** @return Result<int> The rows changed. */
    private function execute(SqlFragment $query): Result
    {
        return $this->runner->execute($query->sql, $query->bindings, 'FileLineageSplit write', LogCategory::forClass(self::class));
    }

    private function reasonList(): string
    {
        return self::json(self::SUCCESSOR_REASONS);
    }

    /** @param list<int|string> $values */
    private static function json(array $values): string
    {
        return Json::encodeValue(array_values($values)) ?? '[]';
    }
}
