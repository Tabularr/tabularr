<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;

/**
 * Most Space for Audio Readings, one space for the speech profiles in
 * `runtime.cache_speech_profiles` and the waveforms in `runtime.cache_waveforms` together, because
 * a setting named the most space is the most both take.
 *
 * Past that size the least recently used of either kind goes first: the two tables are ranked as
 * one by their last use, newest first, and every reading after the one that passes the size is
 * dropped, so an older reading never stays while a newer one of the other kind goes. Each store
 * drops by itself what Audio Reading Retention no longer keeps and what belongs to files that are
 * gone, and this runs after them.
 */
readonly class AudioReadingSpace
{
    private SqliteStatementRunner $runner;
    private SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private Config $config,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Drops the least recently used speech profiles and waveforms while the two together take
     * more than Most Space for Audio Readings, in one transaction.
     *
     * @return Result<int> How many readings it dropped.
     */
    public function prune(): Result
    {
        $maxBytes = $this->config->settingInt('speech_profiles.max_mb') * 1024 * 1024;

        return $this->transactions->runSavepoint(function () use ($maxBytes): Result {
            $over = $this->runner->fetchAll(
                "SELECT kind, media_file_id FROM (
                    SELECT kind, media_file_id, SUM(bytes) OVER (ORDER BY used_at DESC, kind DESC, media_file_id DESC) AS kept
                      FROM (SELECT 'profile' AS kind, media_file_id, used_at, length(profile) AS bytes FROM runtime.cache_speech_profiles
                            UNION ALL
                            SELECT 'waveform' AS kind, media_file_id, used_at, length(levels) AS bytes FROM runtime.cache_waveforms))
                  WHERE kept > :max",
                [':max' => [$maxBytes, SQLITE3_INTEGER]],
                'Find the least recently used audio readings past the space to keep',
                self::category(),
            );
            if ($over->isFailure()) {
                return $over;
            }
            $ids = ['profile' => [], 'waveform' => []];
            foreach ($over->getValue() as $row) {
                $ids[RowCast::string($row['kind'])][] = RowCast::int($row['media_file_id']);
            }
            $dropped = 0;
            foreach (['profile' => 'cache_speech_profiles', 'waveform' => 'cache_waveforms'] as $kind => $table) {
                if ($ids[$kind] === []) {
                    continue;
                }
                $deleted = $this->runner->execute(
                    /* sql-identifier: $table is one of the two fixed table names above */
                    "DELETE FROM runtime.{$table} WHERE media_file_id IN (SELECT value FROM json_each(:ids))",
                    [':ids' => ['[' . implode(',', $ids[$kind]) . ']', SQLITE3_TEXT]],
                    'Drop the least recently used audio readings past the space to keep',
                    self::category(),
                );
                if ($deleted->isFailure()) {
                    return $deleted;
                }
                $dropped += $deleted->getValue();
            }

            return Result::successWithInt($dropped, 'Dropped ' . CountFormatter::withNoun($dropped, 'audio reading', 'audio readings') . ' past the space to keep.', LogLevel::Debug)->withCategory(self::category());
        }, 'audio reading space');
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
