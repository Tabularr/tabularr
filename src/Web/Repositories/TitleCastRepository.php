<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * Reads one title's actors in billing order without loading the entire cast. A person with no
 * photo from another source takes a metadata provider's, whose type the member carries so the
 * panel can credit it.
 */
final class TitleCastRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $factory, LoggerInterface $logger)
    {
        $this->runner = $factory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /** @return Result<TitleCast> */
    public function fetchCast(int $titleId, int $limit): Result
    {
        if ($titleId < 1 || $limit < 1) {
            return Result::invalidArgumentFailure('Title ID and cast limit must be positive.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $bindings = [':id' => [$titleId, SQLITE3_INTEGER]];
        $countResult = $this->runner->fetchOne(
            /* sql-identifier: ConnectionInUseSql builds static SQL over a literal alias */
            "SELECT (SELECT COUNT(*) FROM media_title_people mtp WHERE mtp.media_title_id = mt.id AND mtp.role_kind = 'actor' AND " . ConnectionInUseSql::creditCounts('mtp') . ") AS total
             FROM media_titles mt WHERE mt.id = :id",
            $bindings,
            __METHOD__,
            LogCategory::forClass(self::class),
        );
        if ($countResult->isFailure()) {
            return $countResult;
        }
        $count = $countResult->getValue();
        if ($count === null) {
            return Result::fileNotFoundFailure('No media title with id=' . $titleId . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $rowsResult = $this->runner->fetchAll(
            /* sql-identifier: ConnectionInUseSql builds static SQL over a literal alias */
            "SELECT mtp.person_id, p.name, mtp.character_name,
                    CASE WHEN TRIM(COALESCE(p.photo_url, '')) <> '' THEN 1 ELSE 0 END AS has_photo,
                    CASE WHEN TRIM(COALESCE(p.photo_url, '')) <> '' THEN '' ELSE COALESCE((
                        SELECT c.type FROM media_title_people pc
                          JOIN connections c ON c.id = pc.provider_connection_id AND c.deleted_at IS NULL
                         WHERE pc.person_id = p.id AND pc.provider_photo_path IS NOT NULL
                         ORDER BY " . ConnectionInUseSql::predicate('pc.provider_connection_id') . " DESC, pc.updated_at DESC, pc.id DESC LIMIT 1), '') END AS photo_provider,
                    CASE WHEN TRIM(COALESCE(p.photo_url, '')) <> '' THEN TRIM(p.photo_url) ELSE COALESCE((
                        SELECT c.config_key || ' ' || pc.provider_photo_path FROM media_title_people pc
                          JOIN connections c ON c.id = pc.provider_connection_id AND c.deleted_at IS NULL
                         WHERE pc.person_id = p.id AND pc.provider_photo_path IS NOT NULL
                         ORDER BY " . ConnectionInUseSql::predicate('pc.provider_connection_id') . " DESC, pc.updated_at DESC, pc.id DESC LIMIT 1), '') END AS photo_origin
             FROM media_title_people mtp JOIN people p ON p.id = mtp.person_id
             WHERE mtp.media_title_id = :id AND mtp.role_kind = 'actor' AND " . ConnectionInUseSql::creditCounts('mtp') . "
             ORDER BY mtp.sort_order, mtp.person_id LIMIT :cast_limit",
            $bindings + [':cast_limit' => [$limit, SQLITE3_INTEGER]],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
        if ($rowsResult->isFailure()) {
            return $rowsResult;
        }

        return Result::successWithObject(new TitleCast(
            array_map(TitleCastMember::fromRow(...), $rowsResult->getValue()),
            RowCast::int($count['total'] ?? null),
        ));
    }
}
