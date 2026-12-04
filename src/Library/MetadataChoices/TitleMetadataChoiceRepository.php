<?php

declare(strict_types=1);

namespace App\Library\MetadataChoices;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Core\Database\MainDatabase;
use App\Core\Database\PathScopeColumn;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * `media_title_metadata_choices`, what a person chose for one title's metadata. It is user data, so a
 * backup keeps it, a scan and a deleted connection leave it, and a confirmed purge of the title
 * deletes it.
 */
class TitleMetadataChoiceRepository
{
    private const string COLUMNS = 'media_title_id, first_source, provider_language, certification_country, use_original_title';

    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The choices of each given title that has any, keyed by title id.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, MetadataChoices>>
     */
    public function forTitles(array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT ' . self::COLUMNS . ' FROM media_title_metadata_choices WHERE ' . $in->sql,
                $in->bindings,
                'metadata choices of titles',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            $out += self::byTitle($rows->getValue());
        }

        return Result::successWithArray($out, 'Metadata choices read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The given titles a person chose an episode order for, of any provider.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function withEpisodeOrder(array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $ids = $this->runner->fetchColumnList(
                'SELECT DISTINCT media_title_id FROM metadataprovider_title_choices WHERE episode_order IS NOT NULL AND ' . $in->sql,
                $in->bindings,
                'titles with a chosen episode order',
                LogCategory::forClass(self::class),
            );
            if ($ids->isFailure()) {
                return $ids;
            }
            $out = [...$out, ...array_map(RowCast::int(...), $ids->getValue())];
        }

        return Result::successWithArray($out, 'Chosen episode orders read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The path of each given title, keyed by title id.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, string>>
     */
    public function paths(array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT id, title_path FROM media_titles WHERE ' . $in->sql,
                $in->bindings,
                'paths of titles with metadata choices',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            $out += self::pathsById($rows->getValue());
        }

        return Result::successWithArray($out, 'Title paths read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The path of every title under the given folders, keyed by title id.
     *
     * @param list<string> $folders
     * @return Result<array<int, string>>
     */
    public function pathsUnder(array $folders): Result
    {
        $out = [];
        foreach (PathScopeCondition::chunks($folders, [], PathScopeColumn::TitlePath) as $scope) {
            $rows = $this->runner->fetchAll(
                /* bulk-read-allow: an int and a path per title under the folders, 13,800 on the reference library */
                /* sql-identifier: the scope predicate is built by PathScopeCondition from a closed column enum, with every path bound */
                'SELECT id, title_path FROM media_titles' . PathScopeCondition::TITLE_SCOPE_INDEX_HINT . ' WHERE (' . $scope->sql . ')',
                $scope->bindings,
                'paths of titles under library paths with metadata choices',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            $out += self::pathsById($rows->getValue());
        }

        return Result::successWithArray($out, 'Title paths read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The series under a folder.
     *
     * @return Result<list<int>>
     */
    public function seriesUnder(string $folder): Result
    {
        $out = [];
        foreach (PathScopeCondition::chunks([$folder], [], PathScopeColumn::TitlePath) as $scope) {
            $ids = $this->runner->fetchColumnList(
                /* bulk-read-allow: an int per series under the folder, 11,000 on the reference library */
                /* sql-identifier: the scope predicate is built by PathScopeCondition from a closed column enum, with every path bound */
                'SELECT id FROM media_titles' . PathScopeCondition::TITLE_SCOPE_INDEX_HINT . ' WHERE (' . $scope->sql . ') AND kind = :kind',
                [...$scope->bindings, ':kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT]],
                'series under a library path',
                LogCategory::forClass(self::class),
            );
            if ($ids->isFailure()) {
                return $ids;
            }
            $out = [...$out, ...array_map(RowCast::int(...), $ids->getValue())];
        }

        return Result::successWithArray($out, 'Series read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The choices of every title that has any, keyed by title id.
     *
     * @return Result<array<int, MetadataChoices>>
     */
    public function all(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM media_title_metadata_choices',
            [],
            'metadata choices of every title',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(self::byTitle($rows->getValue()), 'Metadata choices read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes the choices of each given title in one transaction, and removes the row of a title left
     * with none.
     *
     * @param array<int, MetadataChoices> $byTitle
     * @return Result<null>
     */
    public function save(array $byTitle): Result
    {
        $now = DbClock::now();
        $failure = null;
        $saved = $this->transactions->runImmediate(function () use ($byTitle, $now, &$failure): bool {
            foreach ($byTitle as $titleId => $choices) {
                $written = $choices->isEmpty() ? $this->delete($titleId) : $this->write($titleId, $choices, $now);
                if ($written->isFailure()) {
                    $failure = $written;

                    return false;
                }
            }

            return true;
        }, 'save metadata choices');
        if ($saved !== true) {
            return Result::databaseFailure($failure === null ? 'The metadata choices could not be saved.' : $failure->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<null> */
        return Result::success('Metadata choices saved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<int> */
    private function write(int $titleId, MetadataChoices $choices, string $now): Result
    {
        return $this->runner->execute(
            'INSERT INTO media_title_metadata_choices (' . self::COLUMNS . ', chosen_at)
             VALUES (:media_title_id, :first_source, :provider_language, :certification_country, :use_original_title, :now)
             ON CONFLICT(media_title_id) DO UPDATE SET
                first_source = excluded.first_source, provider_language = excluded.provider_language,
                certification_country = excluded.certification_country, use_original_title = excluded.use_original_title,
                chosen_at = excluded.chosen_at',
            [
                ':media_title_id'        => [$titleId, SQLITE3_INTEGER],
                ':first_source'          => self::text($choices->firstSource?->value),
                ':provider_language'     => self::text($choices->providerLanguage),
                ':certification_country' => self::text($choices->certificationCountry),
                ':use_original_title'    => $choices->useOriginalTitle === null ? [null, SQLITE3_NULL] : [$choices->useOriginalTitle ? 1 : 0, SQLITE3_INTEGER],
                ':now'                   => [$now, SQLITE3_TEXT],
            ],
            'save a title\'s metadata choices',
            LogCategory::forClass(self::class),
        );
    }

    /** @return Result<int> */
    private function delete(int $titleId): Result
    {
        return $this->runner->execute(
            'DELETE FROM media_title_metadata_choices WHERE media_title_id = :media_title_id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER]],
            'remove a title\'s metadata choices',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, string>
     */
    private static function pathsById(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[RowCast::int($row['id'] ?? null)] = RowCast::string($row['title_path'] ?? null);
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, MetadataChoices>
     */
    private static function byTitle(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $original = RowCast::nullableInt($row['use_original_title'] ?? null);
            $out[RowCast::int($row['media_title_id'] ?? null)] = new MetadataChoices(
                MetadataSource::tryFrom(RowCast::string($row['first_source'] ?? null)),
                RowCast::nullableString($row['provider_language'] ?? null),
                RowCast::nullableString($row['certification_country'] ?? null),
                $original === null ? null : $original === 1,
            );
        }

        return $out;
    }

    /** @return array{0: string|null, 1: int} */
    private static function text(?string $value): array
    {
        return $value === null || $value === '' ? [null, SQLITE3_NULL] : [$value, SQLITE3_TEXT];
    }
}
