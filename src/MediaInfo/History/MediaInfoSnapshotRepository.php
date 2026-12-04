<?php

declare(strict_types=1);

namespace App\MediaInfo\History;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * The MediaInfo snapshots of replaced versions in `media_file_snapshots`, one row per version.
 *
 * {@see capture()} copies a version's curated `mediainfo_*` columns before Tier 1 deletes
 * them, {@see find()} answers a compare, and the history sweep and a purge delete rows. No
 * row is part of the identity chain, so deleting one never touches a version.
 */
class MediaInfoSnapshotRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase        $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface     $logger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Writes the snapshot of a version from its stored MediaInfo, replacing an older one.
     *
     * The value is false, and nothing is written, when the version has no MediaInfo of its
     * own bytes. A General row whose source size or mtime differs from the version's row was
     * probed from other bytes, such as a refresh that ran after the file changed at its path.
     *
     * @return Result<bool>
     */
    public function capture(int $mediaFileId, string $capturedAt): Result
    {
        $id = [':id' => [$mediaFileId, SQLITE3_INTEGER]];
        $category = LogCategory::forClass(self::class);

        // The General row is read only when it describes this version's bytes.
        $general = $this->runner->fetchOne(
            /* sql-identifier: MediaInfoSnapshotFields quotes its column constants */
            'SELECT ' . MediaInfoSnapshotFields::selectList(MediaInfoSnapshotFields::GENERAL) . ' FROM mediainfo_general_tracks
              WHERE media_file_id = :id
                AND EXISTS (SELECT 1 FROM media_files mf
                             WHERE mf.id = :id
                               AND mf.file_size = mediainfo_general_tracks.source_size
                               AND mf.file_mtime = mediainfo_general_tracks.source_mtime)',
            $id,
            'read snapshot general',
            $category,
        );
        if ($general->isFailure()) {
            return $general;
        }
        if ($general->getValue() === null) {
            return Result::successWithBool(false, 'Version ' . $mediaFileId . ' has no MediaInfo of its own bytes to keep.', LogLevel::Debug)
                ->withCategory($category);
        }

        $tracks = ['video' => [], 'audio' => [], 'text' => []];
        $trackSources = [
            'video' => ['mediainfo_video_tracks', MediaInfoSnapshotFields::VIDEO],
            'audio' => ['mediainfo_audio_tracks', MediaInfoSnapshotFields::AUDIO],
            'text'  => ['mediainfo_text_tracks', MediaInfoSnapshotFields::TEXT],
        ];
        foreach ($trackSources as $section => [$table, $columns]) {
            $read = $this->runner->fetchAll(
                /* sql-identifier: selectList() quotes the column constants, and the table names are literals above */
                'SELECT ' . MediaInfoSnapshotFields::selectList($columns) . ' FROM ' . $table . ' WHERE media_file_id = :id ORDER BY id',
                $id,
                'read snapshot ' . $section,
                $category,
            );
            if ($read->isFailure()) {
                return $read;
            }
            $tracks[$section] = $read->getValue();
        }

        $music = $this->runner->fetchOne(
            /* sql-identifier: MediaInfoSnapshotFields quotes its column constants */
            'SELECT ' . MediaInfoSnapshotFields::selectList(MediaInfoSnapshotFields::MUSIC) . ' FROM mediainfo_music_tags WHERE media_file_id = :id',
            $id,
            'read snapshot music',
            $category,
        );
        if ($music->isFailure()) {
            return $music;
        }

        $json = MediaInfoSnapshotCodec::encode($general->getValue(), $tracks['video'], $tracks['audio'], $tracks['text'], $music->getValue());
        if ($json === null) {
            return Result::invalidJsonFailure('Could not encode the MediaInfo snapshot of version ' . $mediaFileId . '.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $written = $this->runner->execute(
            'INSERT INTO media_file_snapshots (media_file_id, captured_at, snapshot_json)
             VALUES (:id, :captured_at, :snapshot_json)
             ON CONFLICT(media_file_id) DO UPDATE SET
                 captured_at   = excluded.captured_at,
                 snapshot_json = excluded.snapshot_json',
            [
                ':id'            => [$mediaFileId, SQLITE3_INTEGER],
                ':captured_at'   => [$capturedAt, SQLITE3_TEXT],
                ':snapshot_json' => [$json, SQLITE3_TEXT],
            ],
            'write MediaInfo snapshot',
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }

        return Result::successWithBool(true, 'Kept the MediaInfo of version ' . $mediaFileId . ' (' . strlen($json) . ' bytes).', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The snapshot of a version, or null when it has none.
     *
     * @return Result<MediaInfoSnapshot|null>
     */
    public function find(int $mediaFileId): Result
    {
        $found = $this->runner->fetchOne(
            'SELECT captured_at, snapshot_json FROM media_file_snapshots WHERE media_file_id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'find MediaInfo snapshot',
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return $found;
        }
        $row = $found->getValue();
        if ($row === null) {
            return Result::success('', LogLevel::Debug);
        }

        $record = MediaInfoSnapshotCodec::decode(RowCast::string($row['snapshot_json'] ?? ''), $mediaFileId, $problem);
        if ($record === null) {
            return Result::invalidJsonFailure('The MediaInfo snapshot of version ' . $mediaFileId . ' is unreadable: ' . $problem)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(
            new MediaInfoSnapshot($mediaFileId, RowCast::string($row['captured_at'] ?? ''), $record),
            '',
            LogLevel::Debug,
        );
    }

    /**
     * Deletes the snapshots of these versions, which a purge needs before it deletes them and
     * a restore needs for the version it makes live again.
     *
     * @param list<int> $mediaFileIds
     * @return Result<int>
     */
    public function deleteByMediaFileIds(array $mediaFileIds): Result
    {
        $deleted = 0;
        foreach (array_chunk($mediaFileIds, SettingsRegistry::TRASH_RECORD_DELETE_CHUNK) as $chunk) {
            $in = SqlFragment::placeholders($chunk, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
            $result = $this->runner->execute(
                'DELETE FROM media_file_snapshots WHERE media_file_id IN (' . $in->sql . ')',
                $in->bindings,
                'delete MediaInfo snapshots of files',
                LogCategory::forClass(self::class),
            );
            if ($result->isFailure()) {
                return $result;
            }
            $deleted += $result->getValue();
        }

        return Result::successWithInt($deleted, '', LogLevel::Debug);
    }

    /**
     * Deletes up to `$limit` snapshots taken at or before `$cutoff`, oldest first, so a sweep
     * holds the write lock for one batch at a time.
     *
     * @return Result<int>
     */
    public function deleteCapturedBy(string $cutoff, int $limit): Result
    {
        return $this->runner->execute(
            'DELETE FROM media_file_snapshots
              WHERE media_file_id IN (
                  SELECT media_file_id FROM media_file_snapshots
                   WHERE captured_at <= :cutoff
                   ORDER BY captured_at
                   LIMIT :limit)',
            [
                ':cutoff' => [$cutoff, SQLITE3_TEXT],
                ':limit'  => [$limit, SQLITE3_INTEGER],
            ],
            'delete expired MediaInfo snapshots',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Counts the snapshots and sums their stored bytes in one read, for Settings, Database.
     *
     * @return Result<MediaInfoSnapshotStorage>
     */
    public function measure(): Result
    {
        $result = $this->runner->fetchOne(
            'SELECT COUNT(*) AS snapshot_count,
                    COALESCE(SUM(length(CAST(snapshot_json AS BLOB)) + 2 * length(captured_at)), 0) AS value_bytes,
                    MIN(captured_at) AS oldest_captured_at
               FROM media_file_snapshots',
            [],
            'measure MediaInfo snapshots',
            LogCategory::forClass(self::class),
        );
        if ($result->isFailure()) {
            return $result;
        }

        return Result::successWithObject(MediaInfoSnapshotStorage::fromRow($result->getValue() ?? []), 'MediaInfo snapshots measured.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
