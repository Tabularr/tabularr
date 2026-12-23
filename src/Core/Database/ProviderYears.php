<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Utils\Json;

/**
 * The table `media_title_provider_years`, which holds the year the metadata providers give each title.
 * The Year a person sees takes it where the title has no year of its own, see
 * {@see \App\MetadataProvider\Support\ShownTitleIdentity::yearSql()}. Working it out at every read
 * looked up each provider's row for every such title a page, a filter, a sort, or a search asked
 * about. A title the providers give no year has no row. It is a table of its own rather than a column
 * of `media_titles`, so a read of a title with a year of its own, which the index of the title
 * searches answers alone, costs what it did.
 *
 * Triggers keep it, in the transaction of the write that can change it, so no writer has to know of
 * it: a provider's row that comes, goes, moves to another title, or gives another year, a provider's
 * connection that is turned on or off, deleted, or brought back, and a change to the order of the
 * providers in Metadata Priority. A title's own year is no part of it, so no write of a title reads a
 * provider's row, and a library scan pays nothing for a title whose providers it does not ask.
 *
 * A provider's row of a title is the one of its lowest connection in use, whether that row holds a
 * year or not, and the providers are read in the order the Year field has in Metadata Priority: its own
 * order, else the main order. A provider the Year field does not use gives no year.
 */
final class ProviderYears
{
    /** The setting that holds a field's own order in Metadata Priority, by field. */
    private const string FIELD_ORDERS = 'metadata.field_precedence';

    /** The setting that holds the main order of Metadata Priority. */
    private const string MAIN_ORDER = 'metadata.source_precedence';

    /** The key the Year field has in {@see FIELD_ORDERS}. */
    private const string YEAR_FIELD = 'release_year';

    /** Parts a field's stored order in two. The field does not read the sources after it. */
    public const string UNUSED_MARK = '-';

    public const string TABLE = 'media_title_provider_years';

    public const string DDL = 'CREATE TABLE IF NOT EXISTS media_title_provider_years (
                media_title_id INTEGER PRIMARY KEY,
                year           INTEGER NOT NULL,
                FOREIGN KEY (media_title_id) REFERENCES media_titles(id) ON DELETE CASCADE
            )';

    private function __construct() {}

    /**
     * The triggers that keep the table. Each can run again and changes nothing then.
     *
     * @return list<string>
     */
    public static function triggers(): array
    {
        $settings = "('" . self::FIELD_ORDERS . "', '" . self::MAIN_ORDER . "')";
        $providerTitles = 'IN (SELECT media_title_id FROM metadataprovider_titles';
        $inUse = static fn(string $row): string => ConnectionInUseSql::row($row);

        return [
            'CREATE TRIGGER IF NOT EXISTS metadataprovider_titles_year_inserted AFTER INSERT ON metadataprovider_titles
             BEGIN ' . self::writeSql('= NEW.media_title_id') . ' END',
            'CREATE TRIGGER IF NOT EXISTS metadataprovider_titles_year_updated AFTER UPDATE OF media_title_id, connection_id, service, year ON metadataprovider_titles
             WHEN OLD.media_title_id IS NOT NEW.media_title_id OR OLD.connection_id IS NOT NEW.connection_id OR OLD.service IS NOT NEW.service OR OLD.year IS NOT NEW.year
             BEGIN ' . self::writeSql('IN (OLD.media_title_id, NEW.media_title_id)') . ' END',
            'CREATE TRIGGER IF NOT EXISTS metadataprovider_titles_year_deleted AFTER DELETE ON metadataprovider_titles
             BEGIN ' . self::writeSql('= OLD.media_title_id') . ' END',
            'CREATE TRIGGER IF NOT EXISTS connections_provider_year_in_use AFTER UPDATE OF enabled, deleted_at ON connections
             WHEN ' . $inUse('OLD') . ' IS NOT ' . $inUse('NEW') . '
             BEGIN ' . self::writeSql($providerTitles . ' WHERE connection_id = NEW.id)') . ' END',
            'CREATE TRIGGER IF NOT EXISTS app_settings_provider_year_inserted AFTER INSERT ON app_settings WHEN NEW.setting_key IN ' . $settings . '
             BEGIN ' . self::writeSql($providerTitles . ')') . ' END',
            'CREATE TRIGGER IF NOT EXISTS app_settings_provider_year_updated AFTER UPDATE OF setting_key, setting_value, deleted_at ON app_settings
             WHEN (OLD.setting_key IN ' . $settings . ' OR NEW.setting_key IN ' . $settings . ')
              AND (OLD.setting_key IS NOT NEW.setting_key OR OLD.setting_value IS NOT NEW.setting_value OR OLD.deleted_at IS NOT NEW.deleted_at)
             BEGIN ' . self::writeSql($providerTitles . ')') . ' END',
            'CREATE TRIGGER IF NOT EXISTS app_settings_provider_year_deleted AFTER DELETE ON app_settings WHEN OLD.setting_key IN ' . $settings . '
             BEGIN ' . self::writeSql($providerTitles . ')') . ' END',
        ];
    }

    /**
     * The statements, each ended by a semicolon, that give the titles whose ID meets `$titles`, such as
     * `= 7` or `IN (…)`, the year the providers give them. They write only a title whose year is another,
     * and take away the row of a title the providers give none.
     */
    public static function writeSql(string $titles): string
    {
        return 'INSERT INTO ' . self::TABLE . ' (media_title_id, year)
             SELECT id, year FROM (SELECT _pyn.id AS id, ' . self::yearSql('_pyn.id') . ' AS year FROM media_titles _pyn WHERE _pyn.id ' . $titles . ') WHERE year IS NOT NULL
             ON CONFLICT(media_title_id) DO UPDATE SET year = excluded.year WHERE year IS NOT excluded.year;
             DELETE FROM ' . self::TABLE . ' WHERE media_title_id ' . $titles . ' AND ' . self::yearSql('media_title_provider_years.media_title_id') . ' IS NULL;';
    }

    /**
     * The year the providers give the title `$titleIdExpr` names: that of the first provider in the
     * Year field's order whose row of the title holds one, or NULL.
     */
    private static function yearSql(string $titleIdExpr): string
    {
        $rank = ConnectionInUseSql::providerTypeRank('_pyt.service', '_pyo.o');
        $mark = "instr(_pyo.o, '\"" . self::UNUSED_MARK . "\"')";

        return '(SELECT _pyt.year FROM (SELECT ' . self::orderSql() . ' AS o) _pyo CROSS JOIN metadataprovider_titles _pyt'
            . ' WHERE _pyt.media_title_id = ' . $titleIdExpr . ' AND _pyt.year IS NOT NULL'
            . ' AND ' . ConnectionInUseSql::predicate('_pyt.connection_id')
            . ' AND NOT EXISTS (SELECT 1 FROM metadataprovider_titles _pyl WHERE _pyl.media_title_id = _pyt.media_title_id AND _pyl.service = _pyt.service'
            . ' AND _pyl.connection_id < _pyt.connection_id AND ' . ConnectionInUseSql::predicate('_pyl.connection_id') . ')'
            . ' AND (' . $mark . ' = 0 OR ' . $rank . ' < 100 * ' . $mark . ') ORDER BY ' . $rank . ' LIMIT 1)';
    }

    /**
     * The Year field's stored order as the text of a JSON list: its own order in Metadata Priority,
     * else the main order, else the main order the app ships, or an empty string. A field's own order
     * lives in a map of every field that has one, and the field follows the main order while the map
     * names it nothing. Both settings are read by subqueries that name no outer column.
     */
    public static function orderSql(): string
    {
        $setting = static fn(string $key, string $alias): string => '(SELECT ' . $alias . '.setting_value FROM app_settings ' . $alias
            . ' WHERE ' . $alias . ".setting_key = '" . $key . "' AND " . $alias . '.deleted_at IS NULL)';
        $fields = $setting(self::FIELD_ORDERS, '_syf');
        $own = 'CASE WHEN json_valid(' . $fields . ") THEN json_extract(" . $fields . ", '$." . self::YEAR_FIELD . "') END";
        $shippedFields = Json::decodeArrayOrEmpty(SettingsRegistry::defaultFor(self::FIELD_ORDERS));
        $shippedOwn = isset($shippedFields[self::YEAR_FIELD]) ? (Json::encodeValue($shippedFields[self::YEAR_FIELD]) ?? '') : '';
        $fieldOrder = 'CASE WHEN ' . $fields . ' IS NULL THEN ' . self::literal($shippedOwn === '' ? null : $shippedOwn) . ' ELSE ' . $own . ' END';

        return 'COALESCE(' . $fieldOrder . ', ' . $setting(self::MAIN_ORDER, '_sym') . ', ' . self::literal(SettingsRegistry::defaultFor(self::MAIN_ORDER)) . ", '')";
    }

    /** A setting's shipped text as an SQL text value written in hexadecimal, so no character of it needs escaping, or NULL. */
    private static function literal(?string $text): string
    {
        return $text === null ? 'NULL' : "CAST(X'" . bin2hex($text) . "' AS TEXT)";
    }
}
