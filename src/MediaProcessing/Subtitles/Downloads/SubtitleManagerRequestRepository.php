<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;

/**
 * Reads and writes `runtime.media_subtitle_requests`, the requests the New Subtitles page sends
 * a subtitle manager, so a row says that it waits for one while a task sends it, and what it did
 * once it ended.
 *
 * The subtitle as it was before a sync is kept compressed in the row, because the sync rewrites
 * the file in place and keeps no copy, and the row's Compare shows it beside the file as it is.
 * A request older than {@see SettingsRegistry::SUBTITLE_MANAGER_REQUEST_KEEP_DAYS} days is
 * deleted when the next one is added, so the table holds what a person may still look at.
 */
class SubtitleManagerRequestRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Adds a waiting request for each of these New Subtitles rows and their subtitle files, and
     * deletes the requests older than the days they are kept.
     *
     * @param array<int, int> $fileIds the subtitle file of each row, by the row's id
     * @return Result<list<int>> the ids of the requests, in the order of the rows
     */
    public function add(SubtitleManagerRequestAction $action, array $fileIds, int $now): Result
    {
        $pruned = $this->runner->execute(
            'DELETE FROM runtime.media_subtitle_requests WHERE asked_at < :before AND state <> :waiting',
            [':before' => [$now - SettingsRegistry::SUBTITLE_MANAGER_REQUEST_KEEP_DAYS * 86400, SQLITE3_INTEGER], ':waiting' => [SubtitleManagerRequestState::Waiting->value, SQLITE3_TEXT]],
            'Delete the old requests to subtitle managers',
            self::category(),
        );
        if ($pruned->isFailure()) {
            return $pruned;
        }
        $ids = [];
        foreach ($fileIds as $newSubtitleId => $fileId) {
            $added = $this->runner->executeReturning(
                'INSERT INTO runtime.media_subtitle_requests (new_subtitle_id, media_file_id, action, state, asked_at) VALUES (:row, :file, :action, :waiting, :now) RETURNING id',
                [
                    ':row' => [$newSubtitleId, SQLITE3_INTEGER],
                    ':file' => [$fileId, SQLITE3_INTEGER],
                    ':action' => [$action->value, SQLITE3_TEXT],
                    ':waiting' => [SubtitleManagerRequestState::Waiting->value, SQLITE3_TEXT],
                    ':now' => [$now, SQLITE3_INTEGER],
                ],
                'Add a request to a subtitle manager',
                self::category(),
            );
            if ($added->isFailure()) {
                return $added;
            }
            $ids[] = RowCast::int($added->getValue()[0]['id'] ?? null);
        }

        return Result::successWithArray($ids);
    }

    /**
     * The newest request of each of these New Subtitles rows, by the row's id, when it is about
     * the subtitle file the row lists now.
     *
     * New Subtitles lists the next subtitle Bazarr downloads for a video in the row the earlier
     * one left, so a request about the earlier file is left out, and a finished sync names the
     * file it wrote, through {@see followFile()}.
     *
     * @param array<int, int> $fileOfRow the media file each row lists, by the row's id
     * @return Result<array<int, SubtitleManagerRequest>>
     */
    public function latestOf(array $fileOfRow): Result
    {
        $list = Json::encodeValue(array_keys($fileOfRow));
        if ($fileOfRow === [] || $list === null) {
            return Result::successWithArray([]);
        }
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM runtime.media_subtitle_requests r
              WHERE r.id IN (SELECT max(id) FROM runtime.media_subtitle_requests
                              WHERE new_subtitle_id IN (SELECT value FROM json_each(:rows)) GROUP BY new_subtitle_id)',
            [':rows' => [$list, SQLITE3_TEXT]],
            NameMark::fromStars('Read the newest request of *New Subtitles* rows'),
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $latest = [];
        foreach ($rows->getValue() as $row) {
            $request = SubtitleManagerRequest::fromRow($row);
            if ($request !== null && $request->mediaFileId === ($fileOfRow[$request->newSubtitleId] ?? null)) {
                $latest[$request->newSubtitleId] = $request;
            }
        }

        return Result::successWithArray($latest);
    }

    /**
     * These requests, in the order of their ids.
     *
     * @param list<int> $ids
     * @return Result<list<SubtitleManagerRequest>>
     */
    public function byIds(array $ids): Result
    {
        $list = Json::encodeValue(array_values(array_unique($ids)));
        if ($ids === [] || $list === null) {
            return Result::successWithArray([]);
        }
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM runtime.media_subtitle_requests r WHERE r.id IN (SELECT value FROM json_each(:ids)) ORDER BY r.id',
            [':ids' => [$list, SQLITE3_TEXT]],
            'Read requests to subtitle managers',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_values(array_filter(array_map(SubtitleManagerRequest::fromRow(...), $rows->getValue()))));
    }

    /**
     * Ends a request with what happened, and for a sync with what it moved.
     *
     * @return Result<int>
     */
    public function end(int $id, SubtitleManagerRequestState $state, string $message, int $now, ?int $offsetMs = null, ?SubtitleSpeed $speed = null): Result
    {
        return $this->runner->execute(
            'UPDATE runtime.media_subtitle_requests SET state = :state, message = :message, ended_at = :now, offset_ms = :offset, speed = :speed WHERE id = :id',
            [
                ':state' => [$state->value, SQLITE3_TEXT],
                ':message' => [$message, SQLITE3_TEXT],
                ':now' => [$now, SQLITE3_INTEGER],
                ':offset' => $offsetMs === null ? [null, SQLITE3_NULL] : [$offsetMs, SQLITE3_INTEGER],
                ':speed' => $speed === null ? [null, SQLITE3_NULL] : [$speed->value, SQLITE3_TEXT],
                ':id' => [$id, SQLITE3_INTEGER],
            ],
            'End a request to a subtitle manager',
            self::category(),
        );
    }

    /**
     * Names the file a finished sync wrote as the request's file, because the sync's version is
     * recorded as a new media file that the row then lists.
     *
     * @return Result<int>
     */
    public function followFile(int $id, int $mediaFileId): Result
    {
        return $this->runner->execute(
            'UPDATE runtime.media_subtitle_requests SET media_file_id = :file WHERE id = :id',
            [':file' => [$mediaFileId, SQLITE3_INTEGER], ':id' => [$id, SQLITE3_INTEGER]],
            'Follow the file a sync wrote',
            self::category(),
        );
    }

    /**
     * Keeps the subtitle as it was before a sync, for the row's Compare.
     *
     * @return Result<int>
     */
    public function keepBefore(int $id, string $text, string $extension): Result
    {
        $packed = gzencode($text, 6);
        if ($packed === false) {
            return Result::runtimeFailure('Could not compress the subtitle before its sync.')->withCategory(self::category());
        }

        return $this->runner->execute(
            'UPDATE runtime.media_subtitle_requests SET before_text = :text, extension = :extension WHERE id = :id',
            [':text' => [$packed, SQLITE3_BLOB], ':extension' => [$extension, SQLITE3_TEXT], ':id' => [$id, SQLITE3_INTEGER]],
            'Keep a subtitle before its sync',
            self::category(),
        );
    }

    /**
     * The subtitle as it was before the sync of a request, and its extension, or an empty array
     * when the request kept none.
     *
     * @return Result<array{text?: string, extension?: string}>
     */
    public function before(int $id): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT before_text, extension FROM runtime.media_subtitle_requests WHERE id = :id AND before_text IS NOT NULL',
            [':id' => [$id, SQLITE3_INTEGER]],
            'Read a subtitle before its sync',
            self::category(),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $row = $rows->getValue()[0] ?? null;
        $text = $row === null ? false : gzdecode(RowCast::string($row['before_text'] ?? null));

        return Result::successWithArray($row === null || $text === false ? [] : ['text' => $text, 'extension' => RowCast::string($row['extension'] ?? null)]);
    }

    /**
     * Ends every request still waiting from before this time, as a task that stopped left them,
     * so no row waits for an answer that never comes.
     *
     * @return Result<int>
     */
    public function endStale(int $before, string $message, int $now): Result
    {
        return $this->runner->execute(
            'UPDATE runtime.media_subtitle_requests SET state = :failed, message = :message, ended_at = :now WHERE state = :waiting AND asked_at < :before',
            [
                ':failed' => [SubtitleManagerRequestState::Failed->value, SQLITE3_TEXT],
                ':message' => [$message, SQLITE3_TEXT],
                ':now' => [$now, SQLITE3_INTEGER],
                ':waiting' => [SubtitleManagerRequestState::Waiting->value, SQLITE3_TEXT],
                ':before' => [$before, SQLITE3_INTEGER],
            ],
            'End the requests to subtitle managers left waiting',
            self::category(),
        );
    }

    private const string COLUMNS = 'r.id, r.new_subtitle_id, r.media_file_id, r.action, r.state, r.asked_at, r.ended_at, r.message, r.offset_ms, r.speed, r.before_text IS NOT NULL AS kept_before';

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
