<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

use App\Config\SettingsRegistry;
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
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * Keeps what Tesseract read of each image-based track in `runtime.cache_ocr_readings`, one row for each
 * track, whichever task read it, so a person who checks the text later can be told how sure Tesseract was.
 *
 * A row names no file. A subtitle finds its reading by the times its cues start at and by its words, so it
 * finds it through a rename, an edit, a save, and Accept, and a track read again takes the place of its
 * earlier reading. Tabularr can lose every row, and a subtitle without one is only a subtitle whose
 * words have no confidence.
 *
 * {@see prune()} deletes the readings no one has opened for
 * {@see SettingsRegistry::OCR_READING_KEEP_DAYS} days, and {@see save()} the ones opened longest ago while
 * all of them take more than {@see SettingsRegistry::OCR_READING_MAX_BYTES}, because a run over a whole
 * library can read thousands of tracks before the next prune.
 */
class OcrReadingStore
{
    /** How many readings that share starts with a subtitle are compared with it. */
    private const int CANDIDATES = 8;

    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    /** @param int $maxBytes A seam for tests. Production takes the registry value. */
    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly int $maxBytes = SettingsRegistry::OCR_READING_MAX_BYTES,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Keeps a reading in place of an earlier one of the same track.
     *
     * @return Result<null>
     */
    public function save(OcrReading $reading): Result
    {
        $packed = $reading->packed();
        if ($packed === null) {
            return Result::invalidJsonFailure('Could not encode what Tesseract read for storage.')->withCategory(self::category());
        }
        $starts = OcrReading::keptStarts(array_column(array_filter($reading->cues, static fn(array $cue): bool => trim($cue['repaired']) !== ''), 'start'));

        return $this->transactions->runSavepoint(function () use ($reading, $packed, $starts): Result {
            $gone = $this->delete('track_key = :key', [':key' => [$reading->trackKey, SQLITE3_TEXT]]);
            if ($gone->isFailure()) {
                return $gone;
            }
            $now = DbClock::now();
            $saved = $this->runner->execute(
                'INSERT INTO runtime.cache_ocr_readings (track_key, language, cue_count, cues, bytes, read_at, used_at)
                 VALUES (:key, :language, :count, :cues, :bytes, :now, :now)',
                [
                    ':key' => [$reading->trackKey, SQLITE3_TEXT],
                    ':language' => [$reading->language, SQLITE3_TEXT],
                    ':count' => [count($reading->cues), SQLITE3_INTEGER],
                    ':cues' => [$packed, SQLITE3_BLOB],
                    ':bytes' => [strlen($packed), SQLITE3_INTEGER],
                    ':now' => [$now, SQLITE3_TEXT],
                ],
                'Keep what Tesseract read of a track',
                self::category(),
            );
            if ($saved->isFailure()) {
                return $saved;
            }
            foreach ($starts as $start) {
                $kept = $this->runner->execute(
                    'INSERT INTO runtime.cache_ocr_reading_starts (start_ms, reading_id)
                     SELECT :start, id FROM runtime.cache_ocr_readings WHERE track_key = :key',
                    [':start' => [$start, SQLITE3_INTEGER], ':key' => [$reading->trackKey, SQLITE3_TEXT]],
                    'Keep a start of a track Tesseract read',
                    self::category(),
                );
                if ($kept->isFailure()) {
                    return $kept;
                }
            }
            $room = $this->makeRoom();

            return $room->isFailure() ? $room : Result::success('Kept what Tesseract read of ' . CountFormatter::withNoun(count($reading->cues), 'cue', 'cues') . '.', LogLevel::Debug)->withCategory(self::category());
        }, 'ocr_reading');
    }

    /**
     * The reading a subtitle came from, or null when none is kept. A reading given back counts as opened now.
     *
     * @param list<array{start: int, text: string}> $cues The subtitle's cues.
     * @return Result<OcrReading|null>
     */
    public function find(array $cues): Result
    {
        $starts = OcrReading::keptStarts(array_column($cues, 'start'));
        if ($starts === []) {
            return Result::successWithNullableObject(null, OcrReading::class, 'A subtitle with no cue has no reading.', LogLevel::Debug);
        }
        $names = [];
        $params = [':limit' => [self::CANDIDATES, SQLITE3_INTEGER]];
        foreach ($starts as $index => $start) {
            $names[] = ':s' . $index;
            $params[':s' . $index] = [$start, SQLITE3_INTEGER];
        }
        $rows = $this->runner->fetchAll(
            /* sql-identifier: only the placeholders of the bound starts */
            'SELECT r.id, r.track_key, r.language, r.cues
               FROM (SELECT reading_id, COUNT(*) AS shared FROM runtime.cache_ocr_reading_starts
                      WHERE start_ms IN (' . implode(', ', $names) . ') GROUP BY reading_id ORDER BY shared DESC, reading_id DESC LIMIT :limit) s
               JOIN runtime.cache_ocr_readings r ON r.id = s.reading_id
              ORDER BY s.shared DESC, r.id DESC',
            $params,
            'Find what Tesseract read of a subtitle',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $best = null;
        $bestId = 0;
        $likeness = 0.0;
        foreach ($rows->getValue() as $row) {
            $reading = OcrReading::fromPacked(RowCast::string($row['track_key']), RowCast::string($row['language']), RowCast::string($row['cues']));
            $like = $reading?->likeness($cues) ?? 0.0;
            if ($like > $likeness) {
                [$best, $bestId, $likeness] = [$reading, RowCast::int($row['id']), $like];
            }
        }
        if ($best === null) {
            return Result::successWithNullableObject(null, OcrReading::class, 'No reading is kept for the subtitle.', LogLevel::Debug);
        }
        $used = $this->runner->execute(
            'UPDATE runtime.cache_ocr_readings SET used_at = :now WHERE id = :id',
            [':now' => [DbClock::now(), SQLITE3_TEXT], ':id' => [$bestId, SQLITE3_INTEGER]],
            'Note the use of what Tesseract read',
            self::category(),
        );

        return $used->isFailure() ? $used : Result::successWithNullableObject($best, OcrReading::class, 'Found what Tesseract read of the subtitle.', LogLevel::Debug);
    }

    /**
     * Deletes the readings no one opened for {@see SettingsRegistry::OCR_READING_KEEP_DAYS} days.
     *
     * @return Result<int> How many it deleted.
     */
    public function prune(int $now): Result
    {
        $before = DbClock::fromTimestamp($now - SettingsRegistry::OCR_READING_KEEP_DAYS * 86_400);

        return $this->transactions->runSavepoint(fn(): Result => $this->delete('used_at < :before', [':before' => [$before, SQLITE3_TEXT]]), 'ocr_readings');
    }

    /**
     * Deletes the readings opened longest ago until the rest take no more than the space they may.
     *
     * @return Result<int>
     */
    private function makeRoom(): Result
    {
        return $this->delete(
            'id IN (SELECT id FROM (SELECT id, SUM(bytes) OVER (ORDER BY used_at DESC, id DESC) AS upto FROM runtime.cache_ocr_readings) WHERE upto > :most)',
            [':most' => [$this->maxBytes, SQLITE3_INTEGER]],
        );
    }

    /**
     * @param literal-string $which
     * @param array<string, array{0: int|string, 1: int}> $params
     * @return Result<int> How many readings it deleted.
     */
    private function delete(string $which, array $params): Result
    {
        $starts = $this->runner->execute(
            /* sql-identifier: $which is a literal condition of this class */
            'DELETE FROM runtime.cache_ocr_reading_starts WHERE reading_id IN (SELECT id FROM runtime.cache_ocr_readings WHERE ' . $which . ')',
            $params,
            'Delete the starts of readings no longer kept',
            self::category(),
        );
        if ($starts->isFailure()) {
            return $starts;
        }
        $readings = $this->runner->execute(
            /* sql-identifier: $which is a literal condition of this class */
            'DELETE FROM runtime.cache_ocr_readings WHERE ' . $which,
            $params,
            'Delete readings no longer kept',
            self::category(),
        );
        if ($readings->isFailure()) {
            return $readings;
        }

        return Result::successWithInt($readings->getValue(), 'Deleted ' . CountFormatter::withNoun($readings->getValue(), 'reading', 'readings') . ' of Tesseract.', LogLevel::Debug)->withCategory(self::category());
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
