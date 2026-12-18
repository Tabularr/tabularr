<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Database\SqlFragment;

/**
 * The SQL that finds the media items holding the same episodes, the same part of a film, or the
 * same extra as an item, for a reader that counts or follows the files of one identity rather than
 * one line of versions.
 *
 * Each physical file has its own line of versions, its own `media_items` row, so the copies of one
 * episode sit on items of their own. Two items hold the same identity when they belong to the same
 * title, are of the same kind, part, and extra key, and link the same episodes or tracks at the same
 * positions. An item of kind `dedicated` belongs to one file that nothing identified yet, so it holds
 * an identity of its own. Every item holds its own identity.
 */
final class SameIdentitySql
{
    /**
     * A subquery for `IN (...)` that lists the ids of the items holding the identity of the item
     * aliased `$item`, that item included. An item with links finds the others through its first
     * link, by the primary key of `media_entry_items`, and an item without one through the title
     * and part, by `idx_media_items_lookup`, so the read never compares every item of a long series
     * with every other. `$prefix` names the subquery's own aliases, so two of them nest.
     */
    public static function itemIds(string $item, string $prefix = '_si'): SqlFragment
    {
        $first = "{$prefix}_first";
        $link = "{$prefix}_link";
        $other = "{$prefix}_other";

        return SqlFragment::raw("SELECT {$link}.media_item_id FROM media_entry_items {$first}"
            . " CROSS JOIN media_entry_items {$link} ON {$link}.media_entry_id = {$first}.media_entry_id AND {$link}.position = 1"
            . " CROSS JOIN media_items {$other} ON {$other}.id = {$link}.media_item_id"
            . " WHERE {$first}.media_item_id = {$item}.id AND {$first}.position = 1 AND " . self::condition($other, $item, $prefix)->sql
            . " UNION ALL SELECT {$other}.id FROM media_items {$other}"
            . " WHERE {$other}.media_title_id = {$item}.media_title_id AND {$other}.part_number = {$item}.part_number"
            . " AND NOT EXISTS (SELECT 1 FROM media_entry_items {$first} WHERE {$first}.media_item_id = {$item}.id)"
            . ' AND ' . self::condition($other, $item, $prefix)->sql);
    }

    /**
     * A derived table of every item with its title, its kind, and a key that two items share
     * exactly when they hold the same identity, for a reader that groups many items by identity
     * at once. Its columns are `title_id`, `id`, `kind`, and `identity_key`.
     *
     * The key is the kind, the part, the links in position order, and the extra key, and a
     * dedicated item's key is its own ID. The links hold no colon, so the extra key that follows
     * them cannot make two keys alike. The table groups by title and item, so SQLite pushes a
     * condition on `title_id` from the reader into it and reads only the titles asked for.
     * `$prefix` names the table's own aliases.
     */
    public static function keyedItems(string $prefix = '_sk'): SqlFragment
    {
        $item = "{$prefix}_item";
        $link = "{$prefix}_link";

        return SqlFragment::raw("SELECT {$item}.media_title_id AS title_id, {$item}.id AS id, {$item}.kind AS kind,"
            . " CASE WHEN {$item}.kind = '" . MediaItemKind::DEDICATED . "' THEN 'item:' || {$item}.id"
            . " ELSE {$item}.kind || ':' || {$item}.part_number || ':'"
            . " || IFNULL(GROUP_CONCAT({$link}.position || '=' || {$link}.media_entry_id, ',' ORDER BY {$link}.position), '')"
            . " || ':' || IFNULL('=' || {$item}.extra_key, '') END AS identity_key"
            . " FROM media_items {$item} LEFT JOIN media_entry_items {$link} ON {$link}.media_item_id = {$item}.id"
            . " GROUP BY {$item}.media_title_id, {$item}.id");
    }

    /**
     * The condition that the item aliased `$other` holds the identity of the item aliased `$item`.
     * Both aliases name `media_items` rows, and the condition reads `media_entry_items` by its
     * unique `(media_item_id, position)` key.
     */
    public static function condition(string $other, string $item, string $prefix = '_si'): SqlFragment
    {
        return SqlFragment::raw("{$other}.media_title_id = {$item}.media_title_id AND {$other}.kind = {$item}.kind"
            . " AND {$other}.part_number = {$item}.part_number AND {$other}.extra_key IS {$item}.extra_key"
            . " AND ({$other}.id = {$item}.id OR ({$other}.kind <> '" . MediaItemKind::DEDICATED . "'"
            . ' AND ' . self::linksWithin($other, $item, $prefix) . ' AND ' . self::linksWithin($item, $other, $prefix) . '))');
    }

    /** Whether every link of the item aliased `$from` is a link of the item aliased `$to` at the same position. */
    private static function linksWithin(string $from, string $to, string $prefix): string
    {
        return "NOT EXISTS (SELECT 1 FROM media_entry_items {$prefix}_from WHERE {$prefix}_from.media_item_id = {$from}.id"
            . " AND NOT EXISTS (SELECT 1 FROM media_entry_items {$prefix}_to WHERE {$prefix}_to.media_item_id = {$to}.id"
            . " AND {$prefix}_to.position = {$prefix}_from.position AND {$prefix}_to.media_entry_id = {$prefix}_from.media_entry_id))";
    }
}
