<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\ImageCache\TitlesNewestFirst;
use Override;

/**
 * Reads the titles of the library by the date they joined it, the newest first, which is the order
 * of the Recently Added strip. A title's id is no measure of that, because a scan gives the ids of
 * a library's first titles in the order of their folders, and a rebuilt database does so for all.
 */
class TitleAgeRepository implements TitlesNewestFirst
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $sqliteRunnerFactory, LoggerInterface $logger)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * An index holds the whole answer, and the rows are streamed, so the ids of a large library
     * take little memory. A title with no date comes last.
     */
    #[Override]
    public function newestFirst(): Result
    {
        $ids = [];
        $read = $this->runner->fetchUntil(
            'SELECT id FROM media_titles ORDER BY added_at DESC, id DESC',
            [],
            'titlesNewestFirst',
            static function (array $row) use (&$ids): bool {
                $ids[] = RowCast::int($row['id'] ?? null);

                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray($ids, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
