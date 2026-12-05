<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

use App\Core\Utils\RowCast;

/**
 * Whether a Sonarr, Radarr, or Lidarr link still names the app tag it was made on, and what a
 * person reads when it does not.
 *
 * A link keyed by a tag number keeps the name that tag had when it was linked, in
 * `remote_name`. The link is held when the connection's catalog shows another name for the
 * number, and also when the number is gone from a catalog that still lists other tags, because
 * an app at the same address that lacks the number is as likely another app as one that deleted
 * the tag. A held link sends and pulls nothing until a person keeps it under the new name, links
 * another connection tag, or unlinks it. An empty catalog holds no link while it may be a catalog not
 * read yet or an app that was not ready, and the pull takes that first empty answer as unread, so
 * a title keeps a tag it had only from the app. Once two tag refreshes in a row read the app with
 * no tags at all, which `mediamanager_empty_tag_catalogs` counts, the app has lost every tag, so
 * each link to one of its tag numbers is held as gone and sends nothing, but it still pulls, so the
 * removal of every tag in the app reaches Tabularr. A link keyed by a name, which waits for its
 * first push, and a Plex link are never held. TITLE_TAG_SYNC.md "Held links" states the rule.
 */
final class HeldTagLink
{
    /** The refreshes in a row that read an app with no tags, from which its numbered links are held. */
    public const int EMPTY_ANSWERS_BEFORE_HOLD = 2;

    /**
     * The name the catalog shows for the link under `$alias` when it differs from the kept name,
     * and NULL otherwise. One seek on `mediamanager_tags(connection_id, remote_tag_id)`.
     *
     * @param literal-string $alias
     * @return literal-string
     */
    public static function appNameSql(string $alias = 'm'): string
    {
        return "(SELECT held.name FROM mediamanager_tags held
                  WHERE held.connection_id = {$alias}.connection_id
                    AND held.remote_tag_id = {$alias}.remote_key
                    AND {$alias}.remote_name <> ''
                    AND UNICODE_LOWER(held.name) <> UNICODE_LOWER({$alias}.remote_name))";
    }

    /**
     * Matches a link keyed by a tag number that is gone from a catalog that still lists other
     * tags, or from the catalog of an app that answered with no tags at all in
     * {@see EMPTY_ANSWERS_BEFORE_HOLD} refreshes in a row. Three seeks on
     * `mediamanager_tags(connection_id, remote_tag_id)` and the primary key of
     * `mediamanager_empty_tag_catalogs`.
     *
     * @param literal-string $alias
     * @return literal-string
     */
    public static function goneSql(string $alias = 'm'): string
    {
        return '(' . ServarrTagKey::isNumberSql("{$alias}.remote_key") . "
                 AND NOT EXISTS (SELECT 1 FROM mediamanager_tags kept
                                  WHERE kept.connection_id = {$alias}.connection_id AND kept.remote_tag_id = {$alias}.remote_key)
                 AND (EXISTS (SELECT 1 FROM mediamanager_tags listed WHERE listed.connection_id = {$alias}.connection_id)
                      OR " . self::emptySql($alias) . '))';
    }

    /**
     * Matches a link whose app answered with no tags at all in
     * {@see EMPTY_ANSWERS_BEFORE_HOLD} refreshes in a row and lists none since. One seek on the
     * primary key of `mediamanager_empty_tag_catalogs`.
     *
     * @param literal-string $alias
     * @return literal-string
     */
    public static function emptySql(string $alias = 'm'): string
    {
        return "EXISTS (SELECT 1 FROM mediamanager_empty_tag_catalogs empty_answers
                         WHERE empty_answers.connection_id = {$alias}.connection_id
                           AND empty_answers.answers >= " . self::EMPTY_ANSWERS_BEFORE_HOLD . "
                           AND NOT EXISTS (SELECT 1 FROM mediamanager_tags listed_since WHERE listed_since.connection_id = {$alias}.connection_id))";
    }

    /**
     * Matches a link whose app answered the last tag refresh with no tags at all for the first
     * time in a row, which the pull takes as unread, because it may have read an app that was
     * not ready. One seek on the primary key of `mediamanager_empty_tag_catalogs`.
     *
     * @param literal-string $alias
     * @return literal-string
     */
    public static function firstEmptySql(string $alias = 'm'): string
    {
        return "EXISTS (SELECT 1 FROM mediamanager_empty_tag_catalogs first_empty
                         WHERE first_empty.connection_id = {$alias}.connection_id
                           AND first_empty.answers < " . self::EMPTY_ANSWERS_BEFORE_HOLD . "
                           AND NOT EXISTS (SELECT 1 FROM mediamanager_tags listed_first WHERE listed_first.connection_id = {$alias}.connection_id))";
    }

    /**
     * The columns a caller reads the held state from, `app_name`, `app_gone`, `app_empty`,
     * which says the link is gone because its app has no tags at all, and `app_first_empty`,
     * which says the app's last answer was its first with no tags.
     *
     * @param literal-string $alias
     * @return literal-string
     */
    public static function columnsSql(string $alias = 'm'): string
    {
        return self::appNameSql($alias) . ' AS app_name, ' . self::goneSql($alias) . ' AS app_gone, ('
            . ServarrTagKey::isNumberSql("{$alias}.remote_key") . ' AND ' . self::emptySql($alias) . ') AS app_empty, '
            . self::firstEmptySql($alias) . ' AS app_first_empty';
    }

    /**
     * Matches a link the pull reads: one that is not held, or is held only because its app
     * answered two tag refreshes in a row with no tags at all, and whose app's last answer is not
     * its first with no tags.
     *
     * @param literal-string $alias
     * @return literal-string
     */
    public static function pullsSql(string $alias = 'm'): string
    {
        return '((' . self::isNotHeldSql($alias) . ' OR (' . ServarrTagKey::isNumberSql("{$alias}.remote_key") . ' AND ' . self::emptySql($alias) . '))'
            . ' AND NOT ' . self::firstEmptySql($alias) . ')';
    }

    /**
     * Whether the pull reads a row read with {@see columnsSql()}, as {@see pullsSql()} says.
     *
     * @param array<string, mixed> $row
     */
    public static function pullsRow(array $row): bool
    {
        return (!self::isHeldRow($row) || RowCast::bool($row['app_empty'] ?? null)) && !RowCast::bool($row['app_first_empty'] ?? null);
    }

    /**
     * Matches a held link.
     *
     * @param literal-string $alias
     * @return literal-string
     */
    public static function isHeldSql(string $alias = 'm'): string
    {
        return '(' . self::appNameSql($alias) . ' IS NOT NULL OR ' . self::goneSql($alias) . ')';
    }

    /**
     * Matches a link that is not held.
     *
     * @param literal-string $alias
     * @return literal-string
     */
    public static function isNotHeldSql(string $alias = 'm'): string
    {
        return 'NOT ' . self::isHeldSql($alias);
    }

    /**
     * Whether a row read with {@see columnsSql()} is a held link.
     *
     * @param array<string, mixed> $row
     */
    public static function isHeldRow(array $row): bool
    {
        return RowCast::string($row['app_name'] ?? null) !== '' || RowCast::bool($row['app_gone'] ?? null);
    }

    /**
     * The sentence the Events row, a queued push, and a refused remote clear read. `$appName` is
     * the name the app shows now, and empty when the app no longer has the tag number.
     * `$appEmpty` says the app has no tags at all.
     */
    public static function message(string $tagLabel, string $connectionName, string $remoteKey, string $appName, string $keptName, bool $appEmpty = false): string
    {
        if ($appName === '' && $appEmpty) {
            return sprintf(
                'The %s link to %s stopped sending, because %s answered two tag refreshes in a row with no tags at all, so it no longer has tag %s%s. Link another connection tag in the tag editor once %s has its tags again, or unlink it there.',
                $tagLabel,
                $connectionName,
                $connectionName,
                $remoteKey,
                $keptName === '' ? '' : ' “' . $keptName . '”',
                $connectionName,
            );
        }
        if ($appName === '') {
            return sprintf(
                'The %s link to %s stopped sending and pulling, because %s no longer has tag %s%s. Link another connection tag in the tag editor, or unlink it there.',
                $tagLabel,
                $connectionName,
                $connectionName,
                $remoteKey,
                $keptName === '' ? '' : ' “' . $keptName . '”',
            );
        }

        return sprintf(
            'The %s link to %s stopped sending and pulling, because %s now names tag %s “%s” instead of “%s”. Keep the link under the new name or link another connection tag in the tag editor.',
            $tagLabel,
            $connectionName,
            $connectionName,
            $remoteKey,
            $appName,
            $keptName,
        );
    }
}
