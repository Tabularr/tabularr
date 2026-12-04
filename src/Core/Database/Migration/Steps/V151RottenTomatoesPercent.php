<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * v150 to v151: stores the media manager's Rotten Tomatoes critic score as a percent.
 *
 * Radarr sends `ratings.rottenTomatoes.value` as a whole percent, and the sync stored it times
 * ten, so `mediamanager_titles.rating_rt_critic` holds 0 to 1000 and the merge copied it into
 * `media_title_details`. Every stored media manager value came from that mapping, including
 * those at or below 100, so the step divides them all by ten. A merged value is divided when
 * it equals the title's winning media manager value, the lowest connection id, which is the
 * row the merge reads. A media server's value is already a percent and stays as it is.
 *
 * The step runs only while a media manager value exceeds 100, which no percent does, so a
 * rerun after its commit changes nothing. A library whose every score is 10% or less keeps
 * them until its next Radarr sync rewrites them.
 */
final class V151RottenTomatoesPercent implements MigrationStep
{
    /** Finds a value only the times-ten mapping could have written. */
    private const string SCALED = 'SELECT 1 FROM mediamanager_titles WHERE rating_rt_critic > 100';

    /** Divides each merged value the winning media manager row supplied, before that row changes. */
    private const string DETAILS_FIX = 'UPDATE media_title_details
        SET rating_rt_critic = CAST(ROUND(rating_rt_critic / 10.0) AS INTEGER)
        WHERE rating_rt_critic IS NOT NULL
          AND rating_rt_critic = (
              SELECT s.rating_rt_critic FROM mediamanager_titles s
               WHERE s.media_title_id = media_title_details.media_title_id
               ORDER BY s.connection_id LIMIT 1
          )';

    /** Divides every media manager value. */
    private const string TITLES_FIX = 'UPDATE mediamanager_titles
        SET rating_rt_critic = CAST(ROUND(rating_rt_critic / 10.0) AS INTEGER)
        WHERE rating_rt_critic IS NOT NULL';

    public function targetVersion(): int
    {
        return 151;
    }

    public function describe(): string
    {
        return 'Storing Rotten Tomatoes critic scores from Radarr as a percent';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin the Rotten Tomatoes migration: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        $error = $this->applyInTransaction(new SqliteStatementRunner($db, $logger), new ResultHandler($logger));
        if ($error !== null) {
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not store Rotten Tomatoes scores as a percent: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit the Rotten Tomatoes migration: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Rotten Tomatoes critic scores are stored as a percent.')->withCategory(LogCategory::forClass(self::class));
    }

    /** The error that stopped the step, or null when it finished. */
    private function applyInTransaction(SqliteStatementRunner $runner, ResultHandler $handler): ?string
    {
        $scaled = $runner->exists(self::SCALED, [], __METHOD__)->log($handler, __METHOD__);
        if ($scaled->isFailure()) {
            return $scaled->getMessage();
        }
        if (!$scaled->getValue()) {
            return null;
        }

        foreach ([self::DETAILS_FIX, self::TITLES_FIX] as $sql) {
            $written = $runner->execute($sql, [], __METHOD__)->log($handler, __METHOD__);
            if ($written->isFailure()) {
                return $written->getMessage();
            }
        }

        return null;
    }
}
