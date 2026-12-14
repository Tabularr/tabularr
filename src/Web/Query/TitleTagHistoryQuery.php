<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * The tag changes of one title, newest first, which the History section of Edit Title Tags lists
 * (decision 2 A of the redesign). `runtime.title_tag_changes` keeps them, with the rule's and the
 * connections' names read from the main database as they are now.
 */
final class TitleTagHistoryQuery
{
    /** How many changes the section lists, newest first. */
    public const int SHOWN = 50;

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The newest changes of the title, one more than {@see SHOWN} when there are more, so the
     * section can say that it lists the newest.
     *
     * @return Result<list<TitleTagHistoryEntry>>
     */
    public function forTitle(int $mediaTitleId): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT t.label, h.change_kind, h.source_kind, h.conflict_with, h.at,
                    CASE h.source_kind WHEN 'rule' THEN d.name WHEN 'connection' THEN c.name END AS source_name,
                    v.name AS via_name
               FROM runtime.title_tag_changes h
               JOIN tags t ON t.id = h.tag_id
               LEFT JOIN tag_definitions d ON h.source_kind = 'rule' AND d.kind = 'rule' AND CAST(d.id AS TEXT) = h.source_key
               LEFT JOIN connections c ON h.source_kind = 'connection' AND CAST(c.id AS TEXT) = h.source_key
               LEFT JOIN connections v ON v.id = h.via_connection_id
              WHERE h.media_title_id = :title_id
              ORDER BY h.at DESC, h.id DESC
              LIMIT :limit",
            [':title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':limit' => [self::SHOWN + 1, SQLITE3_INTEGER]],
            'tag history of a title',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(TitleTagHistoryEntry::fromRow(...), $rows->getValue()), 'Tag history read.', LogLevel::Debug);
    }
}
