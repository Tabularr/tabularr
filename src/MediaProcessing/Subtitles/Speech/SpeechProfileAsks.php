<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Library\Owed\OwedWorkLedger;

/**
 * Keeps the videos whose speech profile something asked for as rows of the reason
 * {@see OwedWorkLedger::SPEECH_PROFILE} in the owed work ledger, which Read Audio for Subtitle Checks
 * reads one at a time, the latest ask first.
 *
 * An ask that is read leaves, and one that cannot be read stays with the reason, so the video is
 * not read again until something asks again. An ask made again while its read runs keeps the new
 * time, and the read that ends then leaves it, because it may ask for another track. A waiting ask
 * has no attempts and a refused one has one, so the ledger's index of the asks finds the waiting
 * ones by their attempts, the latest first. A statement that reads that index names the reason in
 * its text, because SQLite reads a partial index only for a condition written in the statement.
 */
class SpeechProfileAsks
{
    private readonly SqliteStatementRunner $runner;

    /** The columns of an ask, as {@see SpeechProfileAsk::fromRow()} reads them, from the ledger row `o`. */
    private const string ASK = "o.subject_id AS media_file_id, json_extract(o.detail, '$.subtitle_language') AS subtitle_language,
                    json_extract(o.detail, '$.audio_stream') AS audio_stream, o.written_at AS asked_at,
                    CASE WHEN mf.deleted_at IS NULL THEN mf.file_path END AS file_path, mf.file_size, mf.file_mtime";

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly OwedWorkLedger $ledger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Asks for the profile of this media file, for a subtitle in this language and, when a person
     * chose one, from this audio track. An ask made before, read or refused, is asked again.
     *
     * @return Result<int>
     */
    public function ask(int $mediaFileId, ?string $subtitleLanguage, ?int $audioStream): Result
    {
        return $this->ledger->write(fn(int $seq): Result => $this->runner->execute(
            "INSERT INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, attempts, written_at, written_seq)
             VALUES (:reason, '', :id, '', json_object('subtitle_language', :language, 'audio_stream', :stream), 0, :now, :seq)
             ON CONFLICT (reason, source, subject_id, subject_path) DO UPDATE SET detail = excluded.detail, attempts = 0,
                    written_at = excluded.written_at, written_seq = excluded.written_seq",
            [
                ':reason' => [OwedWorkLedger::SPEECH_PROFILE, SQLITE3_TEXT],
                ':id' => [$mediaFileId, SQLITE3_INTEGER],
                ':language' => [$subtitleLanguage, $subtitleLanguage === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':stream' => [$audioStream, $audioStream === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':now' => [DbClock::now(), SQLITE3_TEXT],
                ':seq' => [$seq, SQLITE3_INTEGER],
            ],
            'Ask for the speech profile of a video',
            self::category(),
        ), 'Ask for the speech profile of a video');
    }

    /**
     * The latest ask that is neither read nor refused, with its file as the last scan recorded
     * it, or null when none waits.
     *
     * @return Result<SpeechProfileAsk|null>
     */
    public function next(): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT ' . self::ASK . "
               FROM scan_owed_work_items o
               LEFT JOIN media_files mf ON mf.id = o.subject_id
              WHERE o.reason = 'speech-profile' AND o.attempts = 0
              ORDER BY o.written_at DESC, o.subject_id DESC",
            [],
            'Read the next video whose speech profile is asked for',
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject($found === null ? null : SpeechProfileAsk::fromRow($found), SpeechProfileAsk::class, '', LogLevel::Debug);
    }

    /**
     * The ask for this media file's profile, with its file as the last scan recorded it, or null
     * when none is kept, which a task that reads a profile itself takes.
     *
     * @return Result<SpeechProfileAsk|null>
     */
    public function of(int $mediaFileId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT ' . self::ASK . '
               FROM scan_owed_work_items o
               LEFT JOIN media_files mf ON mf.id = o.subject_id
              WHERE o.reason = :reason AND o.subject_id = :id',
            [':reason' => [OwedWorkLedger::SPEECH_PROFILE, SQLITE3_TEXT], ':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'Read the ask for the speech profile of a video',
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject($found === null ? null : SpeechProfileAsk::fromRow($found), SpeechProfileAsk::class, '', LogLevel::Debug);
    }

    /**
     * Whether an ask for this media file's profile waits to be read, neither read nor refused.
     *
     * @return Result<bool>
     */
    public function waits(int $mediaFileId): Result
    {
        $count = $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = :reason AND subject_id = :id AND attempts = 0',
            [':reason' => [OwedWorkLedger::SPEECH_PROFILE, SQLITE3_TEXT], ':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'Look for a waiting ask for the speech profile of a video',
            self::category(),
        );

        return $count->isFailure() ? $count : Result::successWithBool($count->getValue() > 0, '', LogLevel::Debug);
    }

    /**
     * How many asks wait to be read.
     *
     * @return Result<int>
     */
    public function owedCount(): Result
    {
        return $this->runner->fetchScalarInt(
            "SELECT COUNT(*) FROM scan_owed_work_items WHERE reason = 'speech-profile' AND attempts = 0",
            [],
            'Count the videos whose speech profile is asked for',
            self::category(),
        );
    }

    /**
     * The time of the latest waiting ask and how many wait, as one text that changes whenever an
     * ask is made or leaves, or an empty string when none waits.
     *
     * @return Result<string>
     */
    public function owedState(): Result
    {
        $row = $this->runner->fetchOne(
            "SELECT MAX(written_at) AS latest, COUNT(*) AS waiting FROM scan_owed_work_items WHERE reason = 'speech-profile' AND attempts = 0",
            [],
            'Read whether a speech profile is asked for',
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue() ?? [];
        $waiting = RowCast::int($found['waiting'] ?? 0);

        return Result::successWithString($waiting === 0 ? '' : RowCast::string($found['latest'] ?? '') . '|' . $waiting, '', LogLevel::Debug);
    }

    /**
     * Takes away an ask that was read, unless it was asked again since. An ask is the same ask
     * only with the same time and audio track, because `asked_at` counts whole seconds and a
     * person can ask for another track in the second a read began.
     *
     * @return Result<int>
     */
    public function done(SpeechProfileAsk $ask): Result
    {
        return $this->runner->execute(
            "DELETE FROM scan_owed_work_items
              WHERE reason = :reason AND subject_id = :id AND written_at = :asked_at AND json_extract(detail, '$.audio_stream') IS :stream",
            [
                ':reason' => [OwedWorkLedger::SPEECH_PROFILE, SQLITE3_TEXT],
                ':id' => [$ask->mediaFileId, SQLITE3_INTEGER],
                ':asked_at' => [$ask->askedAt, SQLITE3_TEXT],
                ':stream' => [$ask->audioStream, $ask->audioStream === null ? SQLITE3_NULL : SQLITE3_INTEGER],
            ],
            'Take away a read ask for a speech profile',
            self::category(),
        );
    }

    /**
     * Keeps an ask that could not be read with the reason, unless it was asked again since, as
     * {@see done()} tells.
     *
     * @return Result<int>
     */
    public function refuse(SpeechProfileAsk $ask, SpeechProfileRefusal $refusal): Result
    {
        return $this->ledger->write(fn(int $seq): Result => $this->runner->execute(
            "UPDATE scan_owed_work_items SET attempts = 1, detail = json_set(detail, '$.refused_kind', :kind, '$.refused_at', :now), written_seq = :seq
              WHERE reason = :reason AND subject_id = :id AND written_at = :asked_at AND json_extract(detail, '$.audio_stream') IS :stream",
            [
                ':reason' => [OwedWorkLedger::SPEECH_PROFILE, SQLITE3_TEXT],
                ':seq' => [$seq, SQLITE3_INTEGER],
                ':kind' => [$refusal->value, SQLITE3_TEXT],
                ':now' => [DbClock::now(), SQLITE3_TEXT],
                ':id' => [$ask->mediaFileId, SQLITE3_INTEGER],
                ':asked_at' => [$ask->askedAt, SQLITE3_TEXT],
                ':stream' => [$ask->audioStream, $ask->audioStream === null ? SQLITE3_NULL : SQLITE3_INTEGER],
            ],
            'Keep why a speech profile could not be read',
            self::category(),
        ), 'Keep why a speech profile could not be read');
    }

    /**
     * Why the last ask for this media file's profile could not be read, or null when it was read,
     * waits, or was never made.
     *
     * @return Result<SpeechProfileRefusal|null>
     */
    public function refusalOf(int $mediaFileId): Result
    {
        $row = $this->runner->fetchOne(
            "SELECT json_extract(detail, '$.refused_kind') AS refused_kind FROM scan_owed_work_items WHERE reason = :reason AND subject_id = :id AND attempts = 1",
            [':reason' => [OwedWorkLedger::SPEECH_PROFILE, SQLITE3_TEXT], ':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'Read why a speech profile could not be read',
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableObject(
            $found === null ? null : SpeechProfileRefusal::tryFrom(RowCast::string($found['refused_kind'])),
            SpeechProfileRefusal::class,
            '',
            LogLevel::Debug,
        );
    }

    /**
     * Takes away the refused asks older than this time, and every ask whose file is gone.
     *
     * @return Result<int>
     */
    public function prune(string $before): Result
    {
        return $this->runner->execute(
            "DELETE FROM scan_owed_work_items
              WHERE reason = :reason
                AND ((attempts = 1 AND json_extract(detail, '$.refused_at') < :before)
                     OR NOT EXISTS (SELECT 1 FROM media_files mf WHERE mf.id = scan_owed_work_items.subject_id AND mf.deleted_at IS NULL))",
            [':reason' => [OwedWorkLedger::SPEECH_PROFILE, SQLITE3_TEXT], ':before' => [$before, SQLITE3_TEXT]],
            'Take away old refused asks for speech profiles',
            self::category(),
        );
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
