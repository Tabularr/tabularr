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
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;

/**
 * Keeps the checks of subtitles against the speech in `runtime.cache_speech_checks`: the ones
 * asked for, which wait while `checked_at` is empty, and what each found.
 */
class SpeechCheckStore
{
    /** The columns a {@see SpeechCheckRow} reads, with the video's path while its file is in the library. */
    private const string SELECT = 'SELECT c.subject_key, c.media_file_id, c.video_stamp, c.subtitle_path, c.stream_order, c.unique_id, c.subtitle_language,
                                          c.audio_stream, c.new_subtitle_id, c.asked_by_person, c.asked_at, c.checked_at, c.result_json,
                                          CASE WHEN mf.deleted_at IS NULL THEN mf.file_path END AS video_path
                                     FROM runtime.cache_speech_checks c
                                     LEFT JOIN media_files mf ON mf.id = c.media_file_id';

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Asks for a check of this subject. A check asked before is asked again, so it waits and its
     * answer goes, unless `$onlyNew`, which leaves a check that is kept or waits as it is.
     *
     * While a check waits, `result_json` holds the speeds a person asked it to try, or nothing
     * when the aligner chooses them, so the run that takes the check tries what was asked.
     *
     * @param int|null $audioStream The audio track a person chose, or null when the language chooses it.
     * @param list<SubtitleSpeed>|null $speeds The speeds a person chose for the check to try, or null when the aligner chooses them.
     * @return Result<bool> Whether the subject waits for a check now that did not before.
     */
    public function ask(SpeechCheckSubject $subject, ?int $audioStream, bool $byPerson, bool $onlyNew = false, ?array $speeds = null): Result
    {
        $conflict = $onlyNew ? 'DO NOTHING' : 'DO UPDATE SET audio_stream = excluded.audio_stream, asked_at = excluded.asked_at,
                    asked_by_person = MAX(asked_by_person, excluded.asked_by_person),
                    new_subtitle_id = COALESCE(excluded.new_subtitle_id, new_subtitle_id), checked_at = NULL, result_json = excluded.result_json';
        $asked = SpeechCheckRow::askedJson($speeds);
        $written = $this->runner->execute(
            'INSERT INTO runtime.cache_speech_checks (subject_key, media_file_id, video_stamp, subtitle_path, stream_order, unique_id, subtitle_language,
                    audio_stream, new_subtitle_id, asked_by_person, asked_at, checked_at, result_json)
             VALUES (:key, :video, :stamp, :path, :stream_order, :unique_id, :language, :audio, :row, :person, :now, NULL, :asked)
             ON CONFLICT (subject_key) ' . $conflict,
            [
                ':key' => [$subject->key(), SQLITE3_TEXT],
                ':video' => [$subject->videoId, SQLITE3_INTEGER],
                ':stamp' => [$subject->videoStamp, SQLITE3_TEXT],
                ':path' => [$subject->filePath, $subject->filePath === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':stream_order' => [$subject->streamOrder, $subject->streamOrder === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':unique_id' => [$subject->uniqueId, $subject->uniqueId === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':language' => [$subject->languageCode, $subject->languageCode === '' ? SQLITE3_NULL : SQLITE3_TEXT],
                ':audio' => [$audioStream, $audioStream === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':row' => [$subject->newSubtitleId, $subject->newSubtitleId === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':person' => [$byPerson ? 1 : 0, SQLITE3_INTEGER],
                ':now' => [DbClock::now(), SQLITE3_TEXT],
                ':asked' => [$asked, $asked === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ],
            'Ask for a check of a subtitle against the audio',
            self::category(),
        );
        if ($written->isFailure()) {
            return $written;
        }

        return Result::successWithBool($written->getValue() > 0, '', LogLevel::Debug);
    }

    /**
     * The kept checks of these subjects, by key, the waiting ones too.
     *
     * @param list<string> $keys
     * @return Result<array<string, SpeechCheckRow>>
     */
    public function find(array $keys): Result
    {
        if ($keys === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $rows = $this->runner->fetchAll(
            '/* bulk-read-allow: one row for each key asked for, a page of New Subtitles at most */ ' . self::SELECT . ' WHERE c.subject_key IN (SELECT value FROM json_each(:keys))',
            [':keys' => [Json::encodeValue(array_values($keys)) ?? '[]', SQLITE3_TEXT]],
            'Read the checks of subtitles against the audio',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $found = [];
        foreach ($rows->getValue() as $row) {
            $check = SpeechCheckRow::fromRow($row);
            $found[$check->key] = $check;
        }

        return Result::successWithArray($found, '', LogLevel::Debug);
    }

    /**
     * The checks that wait, the latest asked first.
     *
     * @return Result<list<SpeechCheckRow>>
     */
    public function owed(int $limit): Result
    {
        $rows = $this->runner->fetchAll(
            self::SELECT . ' WHERE c.checked_at IS NULL ORDER BY c.asked_at DESC, c.media_file_id DESC LIMIT :limit',
            [':limit' => [$limit, SQLITE3_INTEGER]],
            'List the checks of subtitles against the audio that wait',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(SpeechCheckRow::fromRow(...), $rows->getValue()), '', LogLevel::Debug);
    }

    /**
     * The time of the latest waiting check and how many wait, as one text that changes whenever
     * a check is asked for or ends, or an empty string when none waits.
     *
     * @return Result<string>
     */
    public function owedState(): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT MAX(asked_at) AS latest, COUNT(*) AS waiting FROM runtime.cache_speech_checks WHERE checked_at IS NULL',
            [],
            'Read whether a check against the audio waits',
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
     * Whether a check that a person asked for waits, as one asked from Sync to Audio does.
     *
     * @return Result<bool>
     */
    public function personWaits(): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT EXISTS(SELECT 1 FROM runtime.cache_speech_checks WHERE checked_at IS NULL AND asked_by_person = 1) AS waits',
            [],
            'Read whether a check a person asked for waits',
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }

        return Result::successWithBool(RowCast::int(($row->getValue() ?? [])['waits'] ?? 0) === 1, '', LogLevel::Debug);
    }

    /**
     * Keeps what a check found, unless the check was asked for again since it was taken. An ask
     * is the same ask only with the same time, audio track, and speeds, because `asked_at` counts
     * whole seconds and a person can ask from another track in the second a run took the check.
     *
     * @return Result<int>
     */
    public function save(SpeechCheckRow $row, SpeechCheck $check): Result
    {
        $asked = SpeechCheckRow::askedJson($row->speeds);

        return $this->runner->execute(
            'UPDATE runtime.cache_speech_checks SET checked_at = :now, result_json = :json
              WHERE subject_key = :key AND asked_at = :asked_at AND checked_at IS NULL AND audio_stream IS :audio AND result_json IS :asked',
            [
                ':now' => [DbClock::now(), SQLITE3_TEXT],
                ':json' => [$check->toJson(), SQLITE3_TEXT],
                ':key' => [$row->key, SQLITE3_TEXT],
                ':asked_at' => [$row->askedAt, SQLITE3_TEXT],
                ':audio' => [$row->audioStream, $row->audioStream === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':asked' => [$asked, $asked === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ],
            'Keep what a check against the audio found',
            self::category(),
        );
    }

    /**
     * Takes away one check, as for a subtitle whose cues cannot be read, which has nothing to
     * check, unless it was asked for again since it was taken, as {@see save()} tells.
     *
     * @return Result<int>
     */
    public function forget(SpeechCheckRow $row): Result
    {
        $asked = SpeechCheckRow::askedJson($row->speeds);

        return $this->runner->execute(
            'DELETE FROM runtime.cache_speech_checks
              WHERE subject_key = :key AND asked_at = :asked_at AND checked_at IS NULL AND audio_stream IS :audio AND result_json IS :asked',
            [
                ':key' => [$row->key, SQLITE3_TEXT],
                ':asked_at' => [$row->askedAt, SQLITE3_TEXT],
                ':audio' => [$row->audioStream, $row->audioStream === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':asked' => [$asked, $asked === null ? SQLITE3_NULL : SQLITE3_TEXT],
            ],
            'Take away a check against the audio',
            self::category(),
        );
    }

    /**
     * Makes a waiting check a person's, as when a person opens Sync to Audio on a subtitle whose
     * check a setting asked for, so Read Audio for Subtitle Checks keeps it while New Subtitles is off.
     *
     * @return Result<int>
     */
    public function claimForPerson(string $key): Result
    {
        return $this->runner->execute(
            'UPDATE runtime.cache_speech_checks SET asked_by_person = 1 WHERE subject_key = :key AND checked_at IS NULL AND asked_by_person = 0',
            [':key' => [$key, SQLITE3_TEXT]],
            'Make a waiting check against the audio a person\'s',
            self::category(),
        );
    }

    /**
     * Takes away every waiting check that a setting asked for and no person did, with the speech
     * profile asks of the videos that only such checks wait for, and answers how many checks it
     * took away. Read Audio for Subtitle Checks calls it while New Subtitles is off, so an ask made before
     * New Subtitles was turned off reads nothing. A profile ask of a video that no check waits
     * for came from a person, such as the Sync to Audio step, and stays.
     *
     * @return Result<int>
     */
    public function dropSettingAsks(): Result
    {
        $owed = $this->runner->execute(
            "DELETE FROM scan_owed_work_items
              WHERE reason = 'speech-profile' AND attempts = 0
                AND subject_id IN (SELECT media_file_id FROM runtime.cache_speech_checks
                                       WHERE checked_at IS NULL
                                       GROUP BY media_file_id
                                      HAVING MAX(asked_by_person) = 0)",
            [],
            'Take away the speech profile asks only a setting made',
            self::category(),
        );
        if ($owed->isFailure()) {
            return $owed;
        }

        return $this->runner->execute(
            'DELETE FROM runtime.cache_speech_checks WHERE checked_at IS NULL AND asked_by_person = 0',
            [],
            'Take away the checks against the audio only a setting asked for',
            self::category(),
        );
    }

    /**
     * Takes away the checks asked for before this time, and every check whose video is gone.
     *
     * @return Result<int>
     */
    public function prune(string $before): Result
    {
        return $this->runner->execute(
            'DELETE FROM runtime.cache_speech_checks
              WHERE asked_at < :before
                 OR NOT EXISTS (SELECT 1 FROM media_files mf WHERE mf.id = cache_speech_checks.media_file_id AND mf.deleted_at IS NULL)',
            [':before' => [$before, SQLITE3_TEXT]],
            'Take away old checks against the audio',
            self::category(),
        );
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
