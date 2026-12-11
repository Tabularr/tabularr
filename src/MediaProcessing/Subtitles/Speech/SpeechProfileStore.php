<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Config\Config;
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
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;

/**
 * Keeps the speech profile of each video in `runtime.cache_speech_profiles`, one for each media
 * file, compressed with `gzcompress()` at {@see SettingsRegistry::SPEECH_PROFILE_COMPRESSION_LEVEL},
 * which takes about 255 KB for each hour of audio.
 *
 * A profile is given back only while the file's row keeps the size and the modified time the
 * profile was read with, so a replaced or edited file is read again rather than lined up with the
 * speech of the file it replaced. Each profile given back for a sync counts as a use, and
 * {@see prune()} drops the profiles not used for Audio Reading Retention's days and, past Most
 * Space for Speech Profiles, the least recently used first.
 */
class SpeechProfileStore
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
     * Keeps a profile read from a media file of this size and modified time, replacing the one
     * kept for the file before.
     *
     * @return Result<null>
     */
    public function save(int $mediaFileId, int $fileSize, int $fileMtime, SpeechProfile $profile, SpeechTrackChoice $choice, int $readMs): Result
    {
        $packed = gzcompress($profile->bytes, SettingsRegistry::SPEECH_PROFILE_COMPRESSION_LEVEL);
        $now = DbClock::now();
        $track = $profile->track;
        $saved = $this->runner->execute(
            'INSERT INTO runtime.cache_speech_profiles (media_file_id, file_size, file_mtime, audio_stream, audio_language, audio_layout,
                    audio_codec, audio_title, track_reason, original_language, has_original_track, channel, top_db, profile, read_at, read_ms, used_at)
             VALUES (:id, :size, :mtime, :stream, :language, :layout, :codec, :title, :reason, :original, :has_original, :channel, :top_db,
                    :profile, :now, :read_ms, :now)
             ON CONFLICT (media_file_id) DO UPDATE SET file_size = excluded.file_size, file_mtime = excluded.file_mtime,
                    audio_stream = excluded.audio_stream, audio_language = excluded.audio_language, audio_layout = excluded.audio_layout,
                    audio_codec = excluded.audio_codec, audio_title = excluded.audio_title, track_reason = excluded.track_reason,
                    original_language = excluded.original_language, has_original_track = excluded.has_original_track,
                    channel = excluded.channel, top_db = excluded.top_db, profile = excluded.profile, read_at = excluded.read_at,
                    read_ms = excluded.read_ms, used_at = excluded.used_at',
            [
                ':id' => [$mediaFileId, SQLITE3_INTEGER],
                ':size' => [$fileSize, SQLITE3_INTEGER],
                ':mtime' => [$fileMtime, SQLITE3_INTEGER],
                ':stream' => [$track->index, SQLITE3_INTEGER],
                ':language' => [$track->language, $track->language === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':layout' => [$track->layout, SQLITE3_TEXT],
                ':codec' => [$track->codec, SQLITE3_TEXT],
                ':title' => [$track->title, SQLITE3_TEXT],
                ':reason' => [$choice->reason->value, SQLITE3_TEXT],
                ':original' => [$choice->originalLanguage, $choice->originalLanguage === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ':has_original' => [$choice->hasOriginalTrack === null ? null : (int) $choice->hasOriginalTrack, $choice->hasOriginalTrack === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                ':channel' => [$profile->channel->value, SQLITE3_TEXT],
                ':top_db' => [$profile->topDb, SQLITE3_FLOAT],
                ':profile' => [$packed, SQLITE3_BLOB],
                ':now' => [$now, SQLITE3_TEXT],
                ':read_ms' => [$readMs, SQLITE3_INTEGER],
            ],
            'Keep the speech profile of a video',
            self::category(),
        );

        return $saved->isFailure() ? $saved : Result::success('Kept the speech profile of media file ' . $mediaFileId . '.', LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * The kept profile of this media file, while the file's row keeps the size and the modified
     * time it was read with, or null. A profile given back counts as used now.
     *
     * @return Result<SpeechProfile|null>
     */
    public function find(int $mediaFileId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT p.audio_stream, p.audio_language, p.audio_layout, p.audio_codec, p.audio_title, p.channel, p.top_db, p.profile
               FROM runtime.cache_speech_profiles p
               JOIN media_files mf ON mf.id = p.media_file_id AND mf.deleted_at IS NULL
                AND mf.file_size = p.file_size AND mf.file_mtime = p.file_mtime
              WHERE p.media_file_id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'Read the speech profile of a video',
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();
        if ($found === null) {
            return Result::successWithNullableObject(null, SpeechProfile::class, 'No speech profile is kept for media file ' . $mediaFileId . '.', LogLevel::Debug);
        }
        $bytes = gzuncompress(RowCast::string($found['profile']));
        $channel = SpeechChannel::tryFrom(RowCast::string($found['channel']));
        if ($bytes === false || $channel === null) {
            return Result::databaseFailure('The speech profile kept for media file ' . $mediaFileId . ' could not be read.')->withCategory(self::category());
        }
        $used = $this->runner->execute(
            'UPDATE runtime.cache_speech_profiles SET used_at = :now WHERE media_file_id = :id',
            [':now' => [DbClock::now(), SQLITE3_TEXT], ':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'Note the use of a speech profile',
            self::category(),
        );
        if ($used->isFailure()) {
            return $used;
        }
        $track = new SpeechAudioTrack(
            RowCast::int($found['audio_stream']),
            RowCast::string($found['audio_codec']),
            0,
            RowCast::string($found['audio_layout']),
            RowCast::nullableString($found['audio_language']),
            RowCast::string($found['audio_title']),
        );

        return Result::successWithObject(new SpeechProfile($bytes, RowCast::float($found['top_db']), $track, $channel), 'Read the speech profile of media file ' . $mediaFileId . '.', LogLevel::Debug);
    }

    /**
     * Which audio track the kept profile of this media file was read from, while the file is
     * unchanged, or null when none is kept. It is no use of the profile.
     *
     * @return Result<int|null>
     */
    public function keptStream(int $mediaFileId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT p.audio_stream FROM runtime.cache_speech_profiles p
               JOIN media_files mf ON mf.id = p.media_file_id AND mf.deleted_at IS NULL
                AND mf.file_size = p.file_size AND mf.file_mtime = p.file_mtime
              WHERE p.media_file_id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'Look for the speech profile of a video',
            self::category(),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithNullableInt(
            $found === null ? null : RowCast::int($found['audio_stream']),
            ($found === null ? 'No speech profile is kept' : 'A speech profile is kept') . ' for media file ' . $mediaFileId . '.',
            LogLevel::Debug,
        );
    }

    /**
     * Drops the profiles no sync used for Audio Reading Retention's days, those of files that are
     * gone or were replaced, and then, while the rest take more than Most Space for Speech
     * Profiles, the least recently used, in one transaction.
     *
     * @return Result<int> How many profiles it dropped.
     */
    public function prune(int $now): Result
    {
        $before = DbClock::fromTimestamp($now - $this->config->settingInt('speech_profiles.keep_days') * 86_400);
        $maxBytes = $this->config->settingInt('speech_profiles.max_mb') * 1024 * 1024;

        return $this->transactions->runSavepoint(function () use ($before, $maxBytes): Result {
            $old = $this->runner->execute(
                'DELETE FROM runtime.cache_speech_profiles WHERE used_at < :before',
                [':before' => [$before, SQLITE3_TEXT]],
                'Drop the speech profiles not used for a while',
                self::category(),
            );
            if ($old->isFailure()) {
                return $old;
            }
            $gone = $this->runner->execute(
                'DELETE FROM runtime.cache_speech_profiles WHERE NOT EXISTS (
                    SELECT 1 FROM media_files mf WHERE mf.id = cache_speech_profiles.media_file_id AND mf.deleted_at IS NULL
                       AND mf.file_size = cache_speech_profiles.file_size AND mf.file_mtime = cache_speech_profiles.file_mtime)',
                [],
                'Drop the speech profiles of files that changed or are gone',
                self::category(),
            );
            if ($gone->isFailure()) {
                return $gone;
            }
            $over = $this->runner->execute(
                'DELETE FROM runtime.cache_speech_profiles WHERE media_file_id IN (
                    SELECT media_file_id FROM (
                        SELECT media_file_id, SUM(length(profile)) OVER (ORDER BY used_at DESC, media_file_id DESC) AS kept
                          FROM runtime.cache_speech_profiles)
                     WHERE kept > :max)',
                [':max' => [$maxBytes, SQLITE3_INTEGER]],
                'Drop the least recently used speech profiles past the size to keep',
                self::category(),
            );
            if ($over->isFailure()) {
                return $over;
            }
            $dropped = $old->getValue() + $gone->getValue() + $over->getValue();

            return Result::successWithInt($dropped, 'Dropped ' . $dropped . ' speech profile(s).', LogLevel::Debug)->withCategory(self::category());
        }, 'speech profiles');
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
