<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\MediaManager\MediaManagerWinningRow;

/**
 * The rule that a file's own media manager can be used, which a filter and a style add beside a
 * condition on a media manager column while one media manager connection cannot be used and
 * another can.
 *
 * A file's own manager is the connection of the media manager row its title shows, the winning
 * row of {@see MediaManagerWinningRow}. A file whose manager is one of the connections the rule
 * names reads none of the media manager columns, so while Sonarr's key is blank and Radarr's is
 * set, Sonarr's episodes match no condition on those columns and Radarr's movies still match
 * theirs. A file that no media manager holds passes, because no manager of it is missing.
 *
 * The rule names the connections by their config.json key, and the compiler binds each one. It
 * is never stored in a preset: {@see \App\Web\Services\MediaFilterRuleResolver} adds it to each
 * AND-group that reads a media manager column, and {@see \App\Web\Services\StyleEvaluator} asks
 * it as a group of its own for each style on such a column, so a style marks the files a filter
 * with its condition finds.
 */
final class MediaManagerGate
{
    /** The source of the rule, which no column has, so nothing else reads the rule. */
    public const string SOURCE = 'manager_gate';

    /** The operator of the rule. */
    public const string OPERATOR = 'manager_usable';

    private function __construct() {}

    /**
     * The rule that a file's own media manager is none of these connections.
     *
     * @param non-empty-list<string> $connectionKeys the config.json keys of the connections that cannot be used
     * @return array<string, mixed>
     */
    public static function rule(array $connectionKeys): array
    {
        return ['source' => self::SOURCE, 'field' => 'connection', 'operator' => self::OPERATOR, 'values' => $connectionKeys, 'enabled' => true];
    }

    /**
     * Whether a rule is this one.
     *
     * @param array<string, mixed> $rule
     */
    public static function isGate(array $rule): bool
    {
        return ($rule['source'] ?? null) === self::SOURCE && ($rule['operator'] ?? null) === self::OPERATOR;
    }

    /**
     * The condition on the outer `mf` row. A page of known files seeks each file's title, and a
     * read of the library lists once the media items whose title's winning row is one of the
     * connections, because a seek for each of a large library's files costs seconds.
     *
     * @param array<string, mixed> $rule
     */
    public static function condition(array $rule, SqlPlaceholderAllocator $alloc, bool $onePage): SqlFragment
    {
        $keys = Cast::toStringList($rule['values'] ?? [], dropEmpty: true, unique: true);
        if ($keys === []) {
            return SqlFragment::raw('1 = 1');
        }
        $connections = SqlFragment::placeholders($keys, $alloc, SQLITE3_TEXT);
        $unusable = '(SELECT _mgc.id FROM connections _mgc WHERE _mgc.config_key IN (' . $connections->sql . ') AND _mgc.deleted_at IS NULL)';
        if ($onePage) {
            return new SqlFragment(
                'NOT EXISTS (SELECT 1 FROM media_items _mgi JOIN mediamanager_titles _mgt ON _mgt.id = '
                . MediaManagerWinningRow::titleWinningIdSubquery('_mgi.media_title_id')
                . ' WHERE _mgi.id = mf.media_item_id AND _mgt.connection_id IN ' . $unusable . ')',
                $connections->bindings,
            );
        }

        return new SqlFragment(
            'IFNULL(mf.media_item_id, 0) NOT IN (SELECT _mgi.id FROM mediamanager_titles _mgt'
            . ' JOIN media_items _mgi ON _mgi.media_title_id = _mgt.media_title_id'
            . ' WHERE _mgt.connection_id IN ' . $unusable
            . ' AND _mgt.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('_mgt.media_title_id') . ')',
            $connections->bindings,
        );
    }
}
