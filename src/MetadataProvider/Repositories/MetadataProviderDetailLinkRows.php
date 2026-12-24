<?php

declare(strict_types=1);

namespace App\MetadataProvider\Repositories;

use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MetadataProvider\Models\MetadataProviderTitleLinks;

/**
 * Writes and deletes the rows of what a provider connection keeps while its Details to Keep is
 * Detailed: the links from a title's row to its keywords, companies, ratings, and official lists,
 * and the lookup rows they name. `CurrentSchema::metadataProviderDetailStatements()` describes
 * the tables.
 *
 * It runs inside the caller's transaction, through the caller's runner, so a title's row and its
 * links change together. A lookup row is written once for each provider id, and a later answer
 * that renames it updates the one row every title shares.
 */
final class MetadataProviderDetailLinkRows
{
    /**
     * The link tables, each with the lookup table it names and the column that names it. Every path
     * that deletes a title's provider rows deletes these by the same `media_title_id` and
     * `connection_id`.
     *
     * @var array<string, array{lookup: string, column: string}>
     */
    public const array LINK_TABLES = [
        'metadataprovider_title_keywords'  => ['lookup' => 'metadataprovider_keywords',  'column' => 'keyword_id'],
        'metadataprovider_title_companies' => ['lookup' => 'metadataprovider_companies', 'column' => 'company_id'],
        'metadataprovider_title_ratings'   => ['lookup' => 'metadataprovider_ratings',   'column' => 'rating_id'],
        'metadataprovider_title_lists'     => ['lookup' => 'metadataprovider_lists',     'column' => 'list_id'],
    ];

    private const string KEYWORD_UPSERT = 'INSERT INTO metadataprovider_keywords (service, provider_keyword_id, name, category)
        VALUES (:service, :provider_id, :name, :category)
        ON CONFLICT (service, provider_keyword_id) DO UPDATE SET name = excluded.name, category = excluded.category
        WHERE name IS NOT excluded.name OR category IS NOT excluded.category';

    private const string KEYWORD_LINK = 'INSERT OR IGNORE INTO metadataprovider_title_keywords (media_title_id, connection_id, keyword_id, position)
        SELECT :media_title_id, :connection_id, id, :position FROM metadataprovider_keywords
         WHERE service = :service AND provider_keyword_id = :provider_id';

    private const string COMPANY_UPSERT = 'INSERT INTO metadataprovider_companies (service, provider_company_id, name, country)
        VALUES (:service, :provider_id, :name, :country)
        ON CONFLICT (service, provider_company_id) DO UPDATE SET name = excluded.name, country = excluded.country
        WHERE name IS NOT excluded.name OR country IS NOT excluded.country';

    private const string COMPANY_LINK = 'INSERT OR IGNORE INTO metadataprovider_title_companies (media_title_id, connection_id, company_id, role, position)
        SELECT :media_title_id, :connection_id, id, :role, :position FROM metadataprovider_companies
         WHERE service = :service AND provider_company_id = :provider_id';

    private const string RATING_INSERT = 'INSERT OR IGNORE INTO metadataprovider_ratings (country, rating, description, label)
        VALUES (:country, :rating, :description, :label)';

    private const string RATING_LINK = 'INSERT OR IGNORE INTO metadataprovider_title_ratings (media_title_id, connection_id, rating_id)
        SELECT :media_title_id, :connection_id, id FROM metadataprovider_ratings
         WHERE country = :country AND rating = :rating AND description = :description';

    private const string LIST_UPSERT = 'INSERT INTO metadataprovider_lists (service, provider_list_id, name)
        VALUES (:service, :provider_id, :name)
        ON CONFLICT (service, provider_list_id) DO UPDATE SET name = excluded.name WHERE name IS NOT excluded.name';

    private const string LIST_LINK = 'INSERT OR IGNORE INTO metadataprovider_title_lists (media_title_id, connection_id, list_id, position)
        SELECT :media_title_id, :connection_id, id, :position FROM metadataprovider_lists
         WHERE service = :service AND provider_list_id = :provider_id';

    /** The name a cell and a filter give a rating, such as TV-14 (US). */
    public static function ratingLabel(string $country, string $rating): string
    {
        return $rating . ' (' . $country . ')';
    }

    /**
     * Replaces a title's links with `$details`, or deletes them when `$details` is null, which is
     * what a fetch of a connection that keeps Standard writes.
     *
     * @return Result<never>|null a failure, or null when every statement ran
     */
    public static function replace(SqliteStatementRunner $runner, int $mediaTitleId, int $connectionId, string $service, ?MetadataProviderTitleLinks $details): ?Result
    {
        if ($details === null) {
            return self::deleteFor($runner, $mediaTitleId, $connectionId);
        }
        // Links that already are the answer's stay, and only a lookup row whose name changed is written.
        $same = self::holds($runner, $mediaTitleId, $connectionId, $service, $details);
        if ($same instanceof Result) {
            return $same;
        }
        $deleted = $same ? null : self::deleteFor($runner, $mediaTitleId, $connectionId);
        if ($deleted !== null) {
            return $deleted;
        }
        $title = [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        $serviceBinding = [':service' => [$service, SQLITE3_TEXT]];

        foreach ($details->keywords as $position => $keyword) {
            $key = $serviceBinding + [':provider_id' => [$keyword['id'], SQLITE3_TEXT]];
            $category = $keyword['category'] === '' ? [null, SQLITE3_NULL] : [$keyword['category'], SQLITE3_TEXT];
            $failure = self::run($runner, self::KEYWORD_UPSERT, $key + [':name' => [$keyword['name'], SQLITE3_TEXT], ':category' => $category], 'provider keyword write')
                ?? ($same ? null : self::run($runner, self::KEYWORD_LINK, $title + $key + [':position' => [$position, SQLITE3_INTEGER]], 'provider keyword link'));
            if ($failure !== null) {
                return $failure;
            }
        }
        foreach ($details->companies as $position => $company) {
            $key = $serviceBinding + [':provider_id' => [$company['id'], SQLITE3_TEXT]];
            $country = $company['country'] === '' ? [null, SQLITE3_NULL] : [$company['country'], SQLITE3_TEXT];
            $failure = self::run($runner, self::COMPANY_UPSERT, $key + [':name' => [$company['name'], SQLITE3_TEXT], ':country' => $country], 'provider company write')
                ?? ($same ? null : self::run($runner, self::COMPANY_LINK, $title + $key + [':role' => [$company['role']->value, SQLITE3_TEXT], ':position' => [$position, SQLITE3_INTEGER]], 'provider company link'));
            if ($failure !== null) {
                return $failure;
            }
        }
        foreach ($details->ratings as $rating) {
            $key = [
                ':country'     => [$rating['country'], SQLITE3_TEXT],
                ':rating'      => [$rating['rating'], SQLITE3_TEXT],
                ':description' => [$rating['description'], SQLITE3_TEXT],
            ];
            $failure = self::run($runner, self::RATING_INSERT, $key + [':label' => [self::ratingLabel($rating['country'], $rating['rating']), SQLITE3_TEXT]], 'provider rating write')
                ?? ($same ? null : self::run($runner, self::RATING_LINK, $title + $key, 'provider rating link'));
            if ($failure !== null) {
                return $failure;
            }
        }
        foreach ($details->lists as $position => $list) {
            $key = $serviceBinding + [':provider_id' => [$list['id'], SQLITE3_TEXT]];
            $failure = self::run($runner, self::LIST_UPSERT, $key + [':name' => [$list['name'], SQLITE3_TEXT]], 'provider list write')
                ?? ($same ? null : self::run($runner, self::LIST_LINK, $title + $key + [':position' => [$position, SQLITE3_INTEGER]], 'provider list link'));
            if ($failure !== null) {
                return $failure;
            }
        }

        return null;
    }

    /**
     * Whether the title's links are exactly those a replace with `$details` would insert: the same
     * keywords, companies in the same roles, and lists at the same positions, and the same ratings.
     * The first of two items with the same key wins, as the inserts that ignore a duplicate keep it.
     * Each link is compared as the list of its values, because a value a provider wrote, such as the
     * description of a rating, can hold any sign that would join them into one text.
     *
     * @return Result<never>|bool a failure, or the answer
     */
    private static function holds(SqliteStatementRunner $runner, int $mediaTitleId, int $connectionId, string $service, MetadataProviderTitleLinks $details): Result|bool
    {
        $wanted = ['keywords' => [], 'companies' => [], 'ratings' => [], 'lists' => []];
        foreach ($details->keywords as $position => $keyword) {
            $wanted['keywords'][serialize([$keyword['id']])] ??= [$keyword['id'], (string) $position];
        }
        foreach ($details->companies as $position => $company) {
            $wanted['companies'][serialize([$company['id'], $company['role']->value])] ??= [$company['id'], $company['role']->value, (string) $position];
        }
        foreach ($details->ratings as $rating) {
            $identity = [$rating['country'], $rating['rating'], $rating['description']];
            $wanted['ratings'][serialize($identity)] ??= $identity;
        }
        foreach ($details->lists as $position => $list) {
            $wanted['lists'][serialize([$list['id']])] ??= [$list['id'], (string) $position];
        }
        $queries = [
            'keywords'  => 'SELECT k.provider_keyword_id, t.position FROM metadataprovider_title_keywords t
                JOIN metadataprovider_keywords k ON k.id = t.keyword_id WHERE t.media_title_id = :media_title_id AND t.connection_id = :connection_id AND k.service = :service',
            'companies' => 'SELECT c.provider_company_id, t.role, t.position FROM metadataprovider_title_companies t
                JOIN metadataprovider_companies c ON c.id = t.company_id WHERE t.media_title_id = :media_title_id AND t.connection_id = :connection_id AND c.service = :service',
            'ratings'   => 'SELECT r.country, r.rating, r.description FROM metadataprovider_title_ratings t
                JOIN metadataprovider_ratings r ON r.id = t.rating_id WHERE t.media_title_id = :media_title_id AND t.connection_id = :connection_id',
            'lists'     => 'SELECT l.provider_list_id, t.position FROM metadataprovider_title_lists t
                JOIN metadataprovider_lists l ON l.id = t.list_id WHERE t.media_title_id = :media_title_id AND t.connection_id = :connection_id AND l.service = :service',
        ];
        $bindings = [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        foreach ($queries as $part => $sql) {
            $stored = $runner->fetchAll(
                /* sql-identifier: a literal of this method */
                $sql,
                $part === 'ratings' ? $bindings : $bindings + [':service' => [$service, SQLITE3_TEXT]],
                'provider details compare',
                LogCategory::forClass(self::class),
            );
            if ($stored->isFailure()) {
                return Result::databaseFailure($stored->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            // Each row's values are read as text, in the order of the query's columns, and written in
            // one unambiguous form, so the two sets sort alike.
            $held = array_map(static fn(array $row): string => serialize(array_map(RowCast::string(...), array_values($row))), $stored->getValue());
            $given = array_map(serialize(...), array_values($wanted[$part]));
            sort($held, SORT_STRING);
            sort($given, SORT_STRING);
            if ($held !== $given) {
                return false;
            }
        }

        return true;
    }

    /**
     * Deletes every link of one title's row of one connection.
     *
     * @return Result<never>|null a failure, or null when every statement ran
     */
    public static function deleteFor(SqliteStatementRunner $runner, int $mediaTitleId, int $connectionId): ?Result
    {
        $bindings = [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        foreach (array_keys(self::LINK_TABLES) as $table) {
            $failure = self::run(
                $runner,
                /* sql-identifier: a LINK_TABLES key */
                'DELETE FROM ' . $table . ' WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
                $bindings,
                'provider details delete',
            );
            if ($failure !== null) {
                return $failure;
            }
        }

        return null;
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<never>|null
     */
    private static function run(SqliteStatementRunner $runner, string $sql, array $bindings, string $context): ?Result
    {
        /* sql-identifier: a constant of this class, or a delete naming a LINK_TABLES key */
        $result = $runner->execute($sql, $bindings, $context, LogCategory::forClass(self::class));

        return $result->isFailure() ? Result::databaseFailure($result->getMessage())->withCategory(LogCategory::forClass(self::class)) : null;
    }
}
