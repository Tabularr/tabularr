<?php

declare(strict_types=1);

namespace App\Library\TitleNames;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleNormalizer;

/**
 * Reads and writes `media_title_names`, every name a source gives a title besides its main
 * title, one row per name and per source connection.
 *
 * A source owns only its own rows, so a sync replaces the rows of its connection and leaves
 * every other source's. `name_normalized` is the {@see TitleNormalizer} fold the
 * `fts5_search_title_names` index matches. Writes run inside the caller's transaction.
 */
final class TitleNameRepository
{
    private const string CATEGORY = self::class;

    /**
     * The condition that a name's source gives the title its names: an NFO file, which no connection
     * writes, or a connection in use. A row of `media_title_names` is not aliased where it applies.
     */
    public const string SOURCE_IN_USE = '(connection_id IS NULL OR +connection_id IN ' . ConnectionInUseSql::IN_USE_IDS . ')';

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The names one connection gives one title, in the order they were written.
     *
     * @return Result<list<TitleName>>
     */
    public function namesFor(int $mediaTitleId, ?int $connectionId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT kind, name, language, country, name_kind FROM media_title_names
              WHERE media_title_id = :media_title_id AND connection_id IS :connection_id
              ORDER BY id',
            [
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':connection_id'  => [$connectionId, $connectionId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
            ],
            'namesFor',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(TitleName::fromRow(...), $rows->getValue()), 'Title names read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The original and alternate names every source gives each title, distinct and in the order
     * they were written, keyed by title id. Translations are left out, because a list of every
     * language's name buries the few a person matches by, and so are the names of a connection
     * that is off or deleted, which gives the title nothing while its names stay stored.
     *
     * @param list<int> $mediaTitleIds
     * @return Result<array<int, list<string>>>
     */
    public function otherNamesFor(array $mediaTitleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($mediaTitleIds)), 400) as $chunk) {
            $allocator = new SqlPlaceholderAllocator();
            $in = SqlFragment::inList('media_title_id', $chunk, $allocator);
            $kinds = SqlFragment::inList('kind', [TitleNameKind::Original->value, TitleNameKind::Alternate->value], $allocator);
            $rows = $this->runner->fetchAll(
                'SELECT media_title_id, name FROM media_title_names
                  WHERE ' . $in->sql . ' AND ' . $kinds->sql . ' AND ' . self::SOURCE_IN_USE . '
                  ORDER BY media_title_id, kind DESC, id',
                [...$in->bindings, ...$kinds->bindings],
                'otherNamesFor',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $titleId = RowCast::int($row['media_title_id'] ?? null);
                $name = trim(RowCast::string($row['name'] ?? null));
                if ($name !== '' && !in_array($name, $out[$titleId] ?? [], true)) {
                    $out[$titleId][] = $name;
                }
            }
        }

        return Result::successWithArray($out, 'Title names read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Whether one connection's stored names for a title are `$names`, in order.
     *
     * @param list<TitleName> $names
     * @return Result<bool>
     */
    public function holdsNames(int $mediaTitleId, ?int $connectionId, array $names): Result
    {
        $stored = $this->namesFor($mediaTitleId, $connectionId);
        if ($stored->isFailure()) {
            return $stored;
        }

        return Result::successWithBool(self::sameNames($stored->getValue(), $names), 'Title names compared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Makes one connection's names for a title `$names`, and writes nothing when they already are.
     *
     * A sync calls this for every title it reads, so skipping an unchanged list keeps the
     * search index from rewriting the same rows on each pass.
     *
     * @param list<TitleName> $names
     * @return Result<bool> Whether anything changed.
     */
    public function replaceNames(int $mediaTitleId, ?int $connectionId, array $names): Result
    {
        $held = $this->holdsNames($mediaTitleId, $connectionId, $names);
        if ($held->isFailure()) {
            return $held;
        }
        if ($held->getValue() === true) {
            return Result::successWithBool(false, 'Title names unchanged.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $deleted = $this->runner->execute(
            'DELETE FROM media_title_names WHERE media_title_id = :media_title_id AND connection_id IS :connection_id',
            [
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':connection_id'  => [$connectionId, $connectionId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
            ],
            'replaceNames delete',
            LogCategory::forClass(self::CATEGORY),
        );
        if ($deleted->isFailure()) {
            return $deleted;
        }

        foreach ($names as $name) {
            $inserted = $this->runner->execute(
                'INSERT INTO media_title_names (media_title_id, connection_id, kind, language, country, name_kind, name, name_normalized)
                 VALUES (:media_title_id, :connection_id, :kind, :language, :country, :name_kind, :name, :name_normalized)',
                [
                    ':media_title_id'  => [$mediaTitleId, SQLITE3_INTEGER],
                    ':connection_id'   => [$connectionId, $connectionId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                    ':kind'            => [$name->kind->value, SQLITE3_TEXT],
                    ':language'        => $name->language === null ? [null, SQLITE3_NULL] : [$name->language, SQLITE3_TEXT],
                    ':country'         => $name->country === null ? [null, SQLITE3_NULL] : [$name->country, SQLITE3_TEXT],
                    ':name_kind'       => $name->type === null ? [null, SQLITE3_NULL] : [$name->type, SQLITE3_TEXT],
                    ':name'            => [$name->name, SQLITE3_TEXT],
                    ':name_normalized' => [TitleNormalizer::normalize($name->name), SQLITE3_TEXT],
                ],
                'replaceNames insert',
                LogCategory::forClass(self::CATEGORY),
            );
            if ($inserted->isFailure()) {
                return $inserted;
            }
        }

        return Result::successWithBool(true, 'Title names replaced.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * @param list<TitleName> $stored
     * @param list<TitleName> $wanted
     */
    private static function sameNames(array $stored, array $wanted): bool
    {
        if (count($stored) !== count($wanted)) {
            return false;
        }
        foreach ($wanted as $index => $name) {
            $held = $stored[$index];
            if ($held->kind !== $name->kind || $held->name !== $name->name || $held->language !== $name->language
                || $held->country !== $name->country || $held->type !== $name->type) {
                return false;
            }
        }

        return true;
    }
}
