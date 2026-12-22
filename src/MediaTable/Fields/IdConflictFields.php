<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\TitleIdConflicts;
use App\Nfo\Source\NfoColumnGroups;

/**
 * The ID Conflict field of a metadata provider's Title group and of the NFO file's group, whose value
 * lives in `media_title_id_conflicts`, and the SQL that reads it beside the group's row.
 *
 * Each group reads its winning row, a provider row or the NFO file's `nfo_titles` row, and ID Conflict
 * says whether that source names other IDs than the title's other sources, which Tabularr works out
 * and keeps in a table of its own. Every field-driven SQL generator qualifies the field through
 * {@see columnSql()}, a seek on the table's key from the row's alias, so a filter, a sort, a cell, and
 * a group read 1 or 0 for a row and NULL where the title has none, as the field read when it was a
 * column of the row. See {@see TitleIdConflicts}.
 */
final class IdConflictFields
{
    /** The field key, the name the column had on the row. */
    public const string FIELD = 'id_conflict';

    public static function holds(string $group, string $field): bool
    {
        return $field === self::FIELD && (self::providerGroup($group) || $group === NfoColumnGroups::TITLE);
    }

    /** The value of the field of `$group` beside its row under `$alias`. */
    public static function columnSql(string $alias, string $group): string
    {
        return TitleIdConflicts::flagSql($alias, self::providerGroup($group));
    }

    private static function providerGroup(string $group): bool
    {
        return MetadataProviderColumnGroups::isGrain($group, 'title') && !MetadataProviderColumnGroups::isDetails($group);
    }
}
