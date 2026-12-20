<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Config\Model\MediaKind;
use App\Core\Database\SqlFragment;

/**
 * The SQL that finds the lines of versions holding the same episodes, the same part of a film, or
 * the same extra as a line, for a reader that counts or follows the files of one identity rather
 * than one line of versions.
 *
 * Each physical file has its own line of versions, its own `media_items` row, so the copies of one
 * episode and their side files sit on lines of their own. Two lines hold the same identity when they
 * belong to the same title, are of the same part and extra key, and link the same episodes or tracks
 * at the same positions, as the line of a side file that names its video does, because it holds
 * what the video's line holds. A video that nothing identified yet, a line of the kind `media` that
 * links nothing outside a film, holds an identity of its own with the side files that name it. Every
 * line holds its own identity.
 */
final class SameIdentitySql
{
    /**
     * A subquery for `IN (...)` that lists the ids of the lines holding the identity of the line
     * aliased `$item`, that line included, for a reader of one line or of a page of them. A statement
     * over the whole library groups by {@see key()} instead.
     *
     * A line with links finds the others through its first link, by the primary key of
     * `media_entry_items`, a video nothing identified finds the side files that name it by
     * `idx_media_items_video`, and any other line without links finds the others through the title and
     * part, by `idx_media_items_lookup`, so the read never compares every line of a long series with
     * every other. `$prefix` names the subquery's own aliases, so two of them nest.
     */
    public static function itemIds(string $item, string $prefix = '_si'): SqlFragment
    {
        $first = "{$prefix}_first";
        $link = "{$prefix}_link";
        $other = "{$prefix}_other";
        $own = self::ownLine($item, $prefix . '_i');
        $source = "COALESCE({$item}.video_item_id, {$item}.id)";

        return SqlFragment::raw("SELECT {$link}.media_item_id FROM media_entry_items {$first}"
            . " CROSS JOIN media_entry_items {$link} ON {$link}.media_entry_id = {$first}.media_entry_id AND {$link}.position = 1"
            . " CROSS JOIN media_items {$other} ON {$other}.id = {$link}.media_item_id"
            . " WHERE {$first}.media_item_id = {$item}.id AND {$first}.position = 1 AND " . self::sameLinks($other, $item, $prefix)
            . " UNION ALL SELECT {$source} WHERE {$own}"
            . " UNION ALL SELECT {$other}.id FROM media_items {$other} WHERE {$other}.video_item_id = {$source} AND {$own}"
            // Whether the line links nothing is asked before the title's lines are read, because a
            // condition beside them is tested again for each of them, so a line of one episode would
            // read every line of its series.
            . " UNION ALL SELECT {$other}.id FROM (SELECT 1 WHERE NOT EXISTS"
            . " (SELECT 1 FROM media_entry_items {$first} WHERE {$first}.media_item_id = {$item}.id) AND NOT {$own}) {$prefix}_none"
            . " CROSS JOIN media_items {$other}"
            . " WHERE {$other}.media_title_id = {$item}.media_title_id AND {$other}.part_number = {$item}.part_number"
            . " AND {$other}.extra_key IS {$item}.extra_key"
            . " AND NOT EXISTS (SELECT 1 FROM media_entry_items {$first} WHERE {$first}.media_item_id = {$other}.id)"
            . ' AND NOT ' . self::ownLineOfNoLinks($other, $prefix . '_o'));
    }

    /**
     * A subquery for `IN (...)` that lists the ids of the lines holding any episode or track the line
     * aliased `$item` holds, at its part, that line included, for a reader that asks about an episode
     * and not about a set of them: a file of two episodes and a file of one of them both hold that one.
     * A line that links nothing, as a film's or an extra's, goes by {@see itemIds()}. It reads the
     * links of the line and of its entries, so it is for one line or a few and never for a library.
     */
    public static function itemIdsOfItsEntries(string $item, string $prefix = '_se'): SqlFragment
    {
        $own = "{$prefix}_own";
        $link = "{$prefix}_link";
        $other = "{$prefix}_other";

        return SqlFragment::raw("SELECT {$other}.id FROM media_entry_items {$own}"
            . " CROSS JOIN media_entry_items {$link} ON {$link}.media_entry_id = {$own}.media_entry_id"
            . " CROSS JOIN media_items {$other} ON {$other}.id = {$link}.media_item_id"
            . " WHERE {$own}.media_item_id = {$item}.id AND {$other}.part_number = {$item}.part_number"
            . ' UNION ALL ' . self::itemIds($item, $prefix . '_same')->sql);
    }

    /**
     * A derived table of every line with its title, its kind, its extra, and the {@see key()} two lines
     * share exactly when they hold the same identity, for a reader that groups many lines by identity
     * at once. Its columns are `title_id`, `id`, `kind`, `extra_id`, and `identity_key`. It is a plain
     * read of `media_items`, so a condition on `title_id` from the reader seeks the titles asked for.
     * `$prefix` names the table's own aliases.
     */
    public static function keyedItems(string $prefix = '_sk'): SqlFragment
    {
        $item = "{$prefix}_item";

        return SqlFragment::raw("SELECT {$item}.media_title_id AS title_id, {$item}.id AS id, {$item}.kind AS kind,"
            . " {$item}.media_title_extra_id AS extra_id, " . self::key($item, $prefix)->sql . " AS identity_key FROM media_items {$item}");
    }

    /**
     * The key of the line aliased `$item`, a `media_items` row, which two lines of one title share
     * exactly when they hold the same identity. A statement that reads many lines works out each
     * line's key once and groups by it, where {@see itemIds()} would search the library again for each
     * line. The key reads only the line's own links, by the unique `(media_item_id, position)` index.
     *
     * A line of one episode or track, as most are, has that entry's ID as its key. Any other line's
     * key is the part, the links in position order, and the extra key, and the key of a video nothing
     * identified and of the side files that name it is that video's ID. The first is a number and the
     * others are texts, and the links hold no colon, so no two identities of a title share a key.
     */
    public static function key(string $item, string $prefix = '_sk'): SqlFragment
    {
        $link = "{$prefix}_link";
        $links = "FROM media_entry_items {$link} WHERE {$link}.media_item_id = {$item}.id";
        $extra = "IFNULL('=' || {$item}.extra_key, '')";

        return SqlFragment::raw("COALESCE(CASE WHEN {$item}.part_number = 1 AND {$item}.extra_key IS NULL"
            . " AND NOT EXISTS (SELECT 1 {$links} AND {$link}.position > 1)"
            . " THEN (SELECT {$link}.media_entry_id {$links} AND {$link}.position = 1) END,"
            . " {$item}.part_number || ':' || (SELECT GROUP_CONCAT({$link}.position || '=' || {$link}.media_entry_id, ',' ORDER BY {$link}.position) {$links}) || ':' || {$extra},"
            . ' CASE WHEN ' . self::ownLineOfNoLinks($item, $prefix) . " THEN 'item:' || COALESCE({$item}.video_item_id, {$item}.id)"
            . " ELSE {$item}.part_number || '::' || {$extra} END)");
    }

    /**
     * The key of what the line aliased `$item` holds at its link `$link`, a `media_entry_items` row left
     * joined to it: the part and the entry, or the line's {@see key()} where it links none. A file of two
     * episodes holds two things, each of which it shares with the files of that episode, so a reader that
     * groups by this key counts an episode once however the files hold it. Two titles can share a key.
     */
    public static function heldKey(string $item, string $link, string $prefix = '_sk'): SqlFragment
    {
        return SqlFragment::raw("CASE WHEN {$link}.media_entry_id IS NULL THEN " . self::key($item, $prefix)->sql
            . " ELSE {$item}.part_number || ':' || {$link}.media_entry_id END");
    }

    /**
     * The share of the file's `$value` that its link `$link` takes: an equal one for each entry of the line
     * aliased `$item`, because nothing says where one episode of a file ends, or all of it where it links none.
     */
    public static function shareOfEach(string $value, string $item, string $link, string $prefix = '_sk'): SqlFragment
    {
        return SqlFragment::raw("{$value} / CASE WHEN {$link}.position IS NULL THEN 1"
            . " ELSE (SELECT COUNT(*) FROM media_entry_items {$prefix}_all WHERE {$prefix}_all.media_item_id = {$item}.id) END");
    }

    /**
     * The condition that the line aliased `$other` holds the identity of the line aliased `$item`.
     * Both aliases name `media_items` rows, and the condition reads `media_entry_items` by its
     * unique `(media_item_id, position)` key.
     */
    public static function condition(string $other, string $item, string $prefix = '_si'): SqlFragment
    {
        $ownItem = self::ownLine($item, $prefix . '_i');
        $ownOther = self::ownLine($other, $prefix . '_o');

        return SqlFragment::raw("({$other}.id = {$item}.id"
            . " OR ({$ownItem} AND {$ownOther} AND COALESCE({$other}.video_item_id, {$other}.id) = COALESCE({$item}.video_item_id, {$item}.id))"
            . " OR (NOT {$ownItem} AND NOT {$ownOther} AND " . self::sameLinks($other, $item, $prefix) . '))');
    }

    /**
     * Whether the line aliased `$line` holds an identity of its own with the side files that name
     * it: a video nothing identified, which links nothing, is of no extra, and is not a film's, or a
     * side file that names such a video.
     */
    private static function ownLine(string $line, string $prefix): string
    {
        return "(NOT EXISTS (SELECT 1 FROM media_entry_items {$prefix}_l WHERE {$prefix}_l.media_item_id = {$line}.id)"
            . ' AND ' . self::ownLineOfNoLinks($line, $prefix) . ')';
    }

    /** {@see ownLine()} of a line already known to link nothing. */
    private static function ownLineOfNoLinks(string $line, string $prefix): string
    {
        return "({$line}.media_title_extra_id IS NULL"
            . " AND ({$line}.kind = '" . MediaItemKind::MEDIA . "' OR {$line}.video_item_id IS NOT NULL)"
            . " AND (SELECT {$prefix}_t.kind FROM media_titles {$prefix}_t WHERE {$prefix}_t.id = {$line}.media_title_id) IS NOT '" . MediaKind::Movie->titleKind() . "')";
    }

    /** Whether the two lines are of the same title, part, and extra key, and hold the same links at the same positions. */
    private static function sameLinks(string $other, string $item, string $prefix): string
    {
        return "{$other}.media_title_id = {$item}.media_title_id AND {$other}.part_number = {$item}.part_number"
            . " AND {$other}.extra_key IS {$item}.extra_key"
            . ' AND ' . self::linksWithin($other, $item, $prefix) . ' AND ' . self::linksWithin($item, $other, $prefix);
    }

    /** Whether every link of the item aliased `$from` is a link of the item aliased `$to` at the same position. */
    private static function linksWithin(string $from, string $to, string $prefix): string
    {
        return "NOT EXISTS (SELECT 1 FROM media_entry_items {$prefix}_from WHERE {$prefix}_from.media_item_id = {$from}.id"
            . " AND NOT EXISTS (SELECT 1 FROM media_entry_items {$prefix}_to WHERE {$prefix}_to.media_item_id = {$to}.id"
            . " AND {$prefix}_to.position = {$prefix}_from.position AND {$prefix}_to.media_entry_id = {$prefix}_from.media_entry_id))";
    }
}
