<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v356 to v357: a run keeps in `jobs.message_is_failure_count` whether its message is the failure
 * count sentence alone, which repeats the run's counts, so the Task Dashboard shows the run's
 * leading failure reason in its place without reading the words of the message.
 *
 * A run stored before is marked by the three wordings the Task Dashboard matched before this
 * version, which are kept here as they were, so each stored run shows the same leading reason
 * after the update as before it. Only a run that ended in an error shows a reason, so only those
 * are read, a batch of {@see self::BATCH} runs at a time in the order of their IDs, because a
 * database may hold any number of runs and an update step that read a whole result at once has
 * run out of memory. The runs of a batch that count their failures are marked in one statement,
 * and a second run of the step reads the runs again and marks the same ones.
 */
final readonly class V357JobMessageIsFailureCount implements MigrationStep
{
    /** How many runs a batch reads. */
    public const int BATCH = 500;

    /** `12 of 1,200 files failed, 1,188 were checked, and 3 changed.`, where a dot inside quotes is part of a safety policy's name. */
    private const string COUNTED = '/^[\d,]+ of [\d,]+ (?:files?|[a-z][a-z ]*?) failed(?:,? (?:and )?[\d,]+ (?:[^."]|"[^"]*")*)?\.$/';

    /** `12 files failed (0 checked of 12).`, before the sentence counted the total. */
    private const string UNCOUNTED = '/^[\d,]+ files? failed \(.*\)\.$/';

    /** `Finished with 12 error(s) (0 checked of 12).`, before the sentence named files. */
    private const string LEGACY = '/^Finished with [\d,]+ error\(s\) \(.*\)\.$/';

    public function __construct(private int $batch = self::BATCH) {}

    public function targetVersion(): int
    {
        return 357;
    }

    public function describe(): string
    {
        return 'Recording whether each task run\'s message is the sentence that counts its failures';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->addColumnIfMissing('jobs', 'message_is_failure_count', 'INTEGER NOT NULL DEFAULT 0')) {
            return Result::databaseFailure('Could not add jobs.message_is_failure_count: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $runner = new SqliteStatementRunner($db, $logger);
        $after = 0;
        $marked = 0;
        while (true) {
            $read = $runner->fetchAll(
                "SELECT id, error_message FROM jobs
                  WHERE id > :after AND status IN ('failed', 'completed_with_errors') AND error_message IS NOT NULL
                  ORDER BY id LIMIT :batch",
                [':after' => [$after, SQLITE3_INTEGER], ':batch' => [$this->batch, SQLITE3_INTEGER]],
                'V357JobMessageIsFailureCount read',
                $category,
            );
            if ($read->isFailure()) {
                return Result::databaseFailure('Could not read the messages of the task runs: ' . $read->getMessage())->withCategory($category);
            }
            $rows = $read->getValue();
            if ($rows === []) {
                break;
            }
            $counted = [];
            foreach ($rows as $row) {
                $id = RowCast::int($row['id'] ?? null);
                $after = max($after, $id);
                if (self::isFailureCountSentence(RowCast::string($row['error_message'] ?? null))) {
                    $counted[] = $id;
                }
            }
            if ($counted === []) {
                continue;
            }
            $marks = $runner->execute(
                'UPDATE jobs SET message_is_failure_count = 1 WHERE id IN (SELECT value FROM json_each(:counted))',
                [':counted' => [Json::encodeValue($counted) ?? '[]', SQLITE3_TEXT]],
                'V357JobMessageIsFailureCount mark',
                $category,
            );
            if ($marks->isFailure()) {
                return Result::databaseFailure('Could not mark the task runs whose message counts their failures: ' . $marks->getMessage())->withCategory($category);
            }
            $marked += count($counted);
        }
        $logger->info(sprintf('%d task runs keep the sentence that counts their failures as their message.', $marked), $category);

        return Result::success('Each task run records whether its message counts its failures.', LogLevel::Debug)->withCategory($category);
    }

    /** Whether a stored message is the failure count sentence in one of the wordings the Task Dashboard matched before. */
    private static function isFailureCountSentence(string $message): bool
    {
        $message = trim($message);

        return preg_match(self::COUNTED, $message) === 1
            || preg_match(self::UNCOUNTED, $message) === 1
            || preg_match(self::LEGACY, $message) === 1;
    }
}
