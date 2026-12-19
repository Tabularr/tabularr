<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Waveform;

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
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * Keeps the waveform of each video in `runtime.cache_waveforms`, one for each media file,
 * compressed with `gzcompress()`, which takes from about 270 KB to about 310 KB for each hour, as
 * measured on a film, a lecture, and two episodes, and at most 360 KB for each hour, because nearly
 * every hundredth of a second of a soundtrack holds some sound, even a lecture's pauses.
 *
 * A waveform is given back only for the size and the modified time of the file it was read from,
 * so a replaced or edited file is read again, and only for the audio track it was read from, so a
 * subtitle in another language that draws another track reads that track and keeps it in place
 * of the first. {@see prune()} drops the waveforms not shown for
 * Audio Reading Retention's days, those of files gone from the library, and, past Most Space for
 * Audio Readings, the least recently shown first, as the speech profiles are kept.
 */
class WaveformStore
{
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly Config $config,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Keeps a waveform read from a media file of this size and modified time, replacing the one
     * kept for the file before.
     *
     * @return Result<null>
     */
    public function save(int $mediaFileId, int $fileSize, int $fileMtime, Waveform $waveform, int $readMs): Result
    {
        $packed = gzcompress($waveform->levels, 6);
        $now = DbClock::now();
        $saved = $this->runner->execute(
            'INSERT INTO runtime.cache_waveforms (media_file_id, file_size, file_mtime, audio_stream, levels, read_at, read_ms, used_at)
             VALUES (:id, :size, :mtime, :stream, :levels, :now, :read_ms, :now)
             ON CONFLICT (media_file_id) DO UPDATE SET file_size = excluded.file_size, file_mtime = excluded.file_mtime,
                    audio_stream = excluded.audio_stream, levels = excluded.levels, read_at = excluded.read_at,
                    read_ms = excluded.read_ms, used_at = excluded.used_at',
            [
                ':id' => [$mediaFileId, SQLITE3_INTEGER],
                ':size' => [$fileSize, SQLITE3_INTEGER],
                ':mtime' => [$fileMtime, SQLITE3_INTEGER],
                ':stream' => [$waveform->audioStream, SQLITE3_INTEGER],
                ':levels' => [$packed, SQLITE3_BLOB],
                ':now' => [$now, SQLITE3_TEXT],
                ':read_ms' => [$readMs, SQLITE3_INTEGER],
            ],
            'Keep the waveform of a video',
            self::category(),
        );

        return $saved->isFailure() ? $saved : Result::success('Kept the waveform of media file ' . $mediaFileId . '.', LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * The kept waveform of this audio track of this media file when it was read from a file of this
     * size and modified time, or null. A waveform given back counts as shown now.
     *
     * @param int $audioStream The track's place among the file's audio tracks, from 0.
     * @return Result<Waveform|null>
     */
    public function find(int $mediaFileId, int $fileSize, int $fileMtime, int $audioStream): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT audio_stream, levels FROM runtime.cache_waveforms
              WHERE media_file_id = :id AND file_size = :size AND file_mtime = :mtime AND audio_stream = :stream',
            [':id' => [$mediaFileId, SQLITE3_INTEGER], ':size' => [$fileSize, SQLITE3_INTEGER], ':mtime' => [$fileMtime, SQLITE3_INTEGER], ':stream' => [$audioStream, SQLITE3_INTEGER]],
            'Read the waveform of a video',
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();
        if ($found === null) {
            return Result::successWithNullableObject(null, Waveform::class, 'No waveform is kept for media file ' . $mediaFileId . '.', LogLevel::Debug);
        }
        $levels = gzuncompress(RowCast::string($found['levels']));
        if ($levels === false) {
            return Result::databaseFailure('The waveform kept for media file ' . $mediaFileId . ' could not be read.')->withCategory(self::category());
        }
        $used = $this->runner->execute(
            'UPDATE runtime.cache_waveforms SET used_at = :now WHERE media_file_id = :id',
            [':now' => [DbClock::now(), SQLITE3_TEXT], ':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'Note the use of a waveform',
            self::category(),
        );
        if ($used->isFailure()) {
            return $used;
        }

        return Result::successWithNullableObject(new Waveform($levels, RowCast::int($found['audio_stream'])), Waveform::class, 'Read the waveform of media file ' . $mediaFileId . '.', LogLevel::Debug);
    }

    /**
     * Drops the waveforms not shown for Audio Reading Retention's days, those of files gone from
     * the library, and then, while the rest take more than Most Space for Audio Readings, the
     * least recently shown, in one transaction.
     *
     * @return Result<int> How many waveforms it dropped.
     */
    public function prune(int $now): Result
    {
        $before = DbClock::fromTimestamp($now - $this->config->settingInt('speech_profiles.keep_days') * 86_400);
        $maxBytes = $this->config->settingInt('speech_profiles.max_mb') * 1024 * 1024;

        return $this->transactions->runSavepoint(function () use ($before, $maxBytes): Result {
            $old = $this->runner->execute(
                'DELETE FROM runtime.cache_waveforms WHERE used_at < :before',
                [':before' => [$before, SQLITE3_TEXT]],
                'Drop the waveforms not shown for a while',
                self::category(),
            );
            if ($old->isFailure()) {
                return $old;
            }
            $gone = $this->runner->execute(
                'DELETE FROM runtime.cache_waveforms WHERE NOT EXISTS (
                    SELECT 1 FROM media_files mf WHERE mf.id = cache_waveforms.media_file_id AND mf.deleted_at IS NULL)',
                [],
                'Drop the waveforms of files that are gone',
                self::category(),
            );
            if ($gone->isFailure()) {
                return $gone;
            }
            $over = $this->runner->execute(
                'DELETE FROM runtime.cache_waveforms WHERE media_file_id IN (
                    SELECT media_file_id FROM (
                        SELECT media_file_id, SUM(length(levels)) OVER (ORDER BY used_at DESC, media_file_id DESC) AS kept
                          FROM runtime.cache_waveforms)
                     WHERE kept > :max)',
                [':max' => [$maxBytes, SQLITE3_INTEGER]],
                'Drop the least recently shown waveforms past the size to keep',
                self::category(),
            );
            if ($over->isFailure()) {
                return $over;
            }
            $dropped = $old->getValue() + $gone->getValue() + $over->getValue();

            return Result::successWithInt($dropped, 'Dropped ' . $dropped . ' waveform(s).', LogLevel::Debug)->withCategory(self::category());
        }, 'waveforms');
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
