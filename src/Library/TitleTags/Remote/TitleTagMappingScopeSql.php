<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

use App\Config\Model\MediaKind;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\MediaServer\MediaServerService;

/**
 * The SQL that decides which titles a mapping can reach.
 *
 * A mapping reaches only a title with a satellite row on its own connection. Sonarr, Radarr
 * and Lidarr share `mediamanager_titles`, and Plex, Jellyfin and Emby share
 * `mediaserver_titles`. The connection's type picks the table and its id picks the rows, so a
 * Sonarr mapping never pushes a Radarr-only movie into Sonarr, and a mapping on one Sonarr
 * instance never reads another instance's tag of the same id.
 *
 * The same predicate decides what the comparison reaches and what a clear reaches, so the two
 * cannot disagree about a link's reach. {@see remoteHoldsTag()} and {@see remoteLacksTag()} ask
 * what a connection's satellite rows hold.
 */
final class TitleTagMappingScopeSql
{
    /**
     * Matches when the mapping reaches the title named by `$titleExpression`.
     *
     * `$titleExpression` is SQL, normally a correlated column such as `mt.id`, and the mapping
     * row is expected under the alias `m`.
     */
    public static function reachesTitle(string $titleExpression): string
    {
        return 'CASE
                    WHEN ' . self::isMediaServerLink() . " THEN EXISTS (
                        SELECT 1 FROM mediaserver_titles scope
                         WHERE scope.media_title_id = {$titleExpression}
                           AND scope.connection_id = m.connection_id
                           AND " . self::takesLabels('scope') . ")
                    ELSE EXISTS (
                        SELECT 1 FROM mediamanager_titles scope
                         WHERE scope.media_title_id = {$titleExpression}
                           AND scope.connection_id = m.connection_id)
                END";
    }

    /**
     * Matches when the `mediaserver_titles` row under `$alias` describes an item that takes labels.
     *
     * Plex, Jellyfin, and Emby each label a movie, a series, and a music album, so a row of every
     * media kind takes one. A row whose `library_type` names no kind takes none, because no write
     * could address it, so a link never reaches it, the mirror offers it to no push, and the app
     * tag editor shows no media server section for it.
     */
    public static function takesLabels(string $alias): string
    {
        $kinds = implode(', ', array_map(
            static fn(MediaKind $kind): string => "'" . $kind->titleKind() . "'",
            MediaKind::cases(),
        ));

        return "{$alias}.library_type IN ({$kinds})";
    }

    /**
     * Matches when the mapping's connection is a media server, whose satellite stores label
     * names rather than tag ids.
     */
    private static function isMediaServerLink(): string
    {
        $mediaServers = implode(', ', array_map(
            static fn(MediaServerService $service): string => $service->sqlLiteral(),
            MediaServerService::cases(),
        ));

        return "(SELECT link_connection.type FROM connections link_connection
                  WHERE link_connection.id = m.connection_id) IN ({$mediaServers})";
    }

    /**
     * Matches when one of the mapping's app's own auto tagging rules adds the mapping's app tag,
     * whether or not that rule also removes it. Only Sonarr, Radarr, and Lidarr have such rules,
     * and their rules name tags by the numeric id a link keys on.
     */
    public static function appRuleAddsTag(): string
    {
        return 'EXISTS (
                    SELECT 1 FROM mediamanager_auto_tag_rules app_rule, json_each(app_rule.tag_ids_json) added
                     WHERE app_rule.connection_id = m.connection_id
                       AND CAST(added.value AS TEXT) = m.remote_key)';
    }

    /**
     * Matches when at least one satellite row this mapping reaches carries the mapping's tag.
     *
     * A Servarr satellite stores numeric tag ids, so a mapping whose remote key is a label
     * resolves through `mediamanager_tags`. A media-server satellite stores names, so the mirror
     * case resolves a numeric key through `mediaserver_labels`. Both match the way the inbound
     * sweep matches. Exact values are resolved before the satellite scan.
     *
     * @param list<string> $values
     */
    public static function remoteHoldsTag(string $titleExpression, bool $mediaServer, array $values, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        return self::satelliteRowExists($titleExpression, false, $mediaServer, $values, $allocator);
    }

    /**
     * Matches when at least one satellite row this mapping reaches does not carry the
     * mapping's tag.
     *
     * The two predicates are not each other's negation, because one title can have several
     * satellite rows on one media server, one per library section. One section holding the
     * label and another not holding it makes both true.
     *
     * @param list<string> $values
     */
    public static function remoteLacksTag(string $titleExpression, bool $mediaServer, array $values, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        return self::satelliteRowExists($titleExpression, true, $mediaServer, $values, $allocator);
    }

    /**
     * A satellite row in the mapping's lane whose tag set carries, or does not carry,
     * the mapping's remote tag.
     *
     * @param list<string> $values
     */
    private static function satelliteRowExists(
        string $titleExpression,
        bool $negated,
        bool $mediaServer,
        array $values,
        SqlPlaceholderAllocator $allocator,
    ): SqlFragment {
        $not = $negated ? 'NOT ' : '';
        $table = $mediaServer ? 'mediaserver_titles' : 'mediamanager_titles';
        $column = $mediaServer ? 'labels_json' : 'tags_json';
        $labeled = $mediaServer ? ' AND ' . self::takesLabels('held') : '';
        $match = SqlFragment::inList('CAST(value.value AS TEXT)', $values, $allocator);

        return new SqlFragment("EXISTS (
                    SELECT 1 FROM {$table} held
                     WHERE held.media_title_id = {$titleExpression}
                       AND held.connection_id = m.connection_id{$labeled}
                       AND {$not}EXISTS (
                           SELECT 1 FROM json_each(COALESCE(held.{$column}, '[]')) value
                            WHERE {$match->sql}))", $match->bindings);
    }
}
