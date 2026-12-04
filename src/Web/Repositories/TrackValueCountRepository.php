<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Tasks\TrackEdit\StreamKind;

/**
 * Reads the values the library's tracks carry, most used first, for the Tracks Preset
 * Builder's suggestions and the library half of the value catalogs.
 *
 * Each query groups one column of one `mediainfo_*_tracks` table. A language or format
 * column is answered from its covering index. The four lists the builder reads took 190 ms
 * together on the 710,000 audio and 447,000 subtitle tracks of the live copy on 2026-10-02,
 * and the unindexed `format_level` took 582 ms, so every list is cached under
 * {@see CacheNamespace::FIELD_POPULATION}, which a full library scan that changed something bumps.
 */
class TrackValueCountRepository
{
    /** The track table of each track type. */
    private const array TABLES = [
        'video' => 'mediainfo_video_tracks',
        'audio' => 'mediainfo_audio_tracks',
        'text' => 'mediainfo_text_tracks',
    ];

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase                     $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory              $runnerFactory,
        private readonly VersionedCache  $cache,
    ) {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The language codes tracks of the type carry, as stored in `language_normalized`, most
     * used first.
     *
     * @return Result<list<string>>
     */
    public function languages(StreamKind $kind): Result
    {
        return $this->values($kind, 'language_normalized');
    }

    /**
     * The MediaInfo format names tracks of the type carry, most used first.
     *
     * @return Result<list<string>>
     */
    public function formats(StreamKind $kind): Result
    {
        return $this->values($kind, 'format');
    }

    /**
     * The MediaInfo channel layouts audio tracks carry, such as `L R C LFE Ls Rs`, most
     * used first.
     *
     * @return Result<list<string>>
     */
    public function channelLayouts(): Result
    {
        return $this->values(StreamKind::Audio, 'channel_layout');
    }

    /**
     * The MediaInfo format levels video tracks carry, such as `4.1`, most used first.
     *
     * @return Result<list<string>>
     */
    public function formatLevels(): Result
    {
        return $this->values(StreamKind::Video, 'format_level');
    }

    /**
     * The language codes tracks of every type carry, as stored in `language_normalized`,
     * most used first across all three track tables.
     *
     * @return Result<list<string>>
     */
    public function allLanguages(): Result
    {
        /** @var Result<list<string>> */
        return $this->cache->get(
            CacheNamespace::FIELD_POPULATION,
            'track_values.all.language_normalized',
            $this->readAllLanguages(...),
            static fn(Result $read): bool => $read->isSuccess(),
        );
    }

    /**
     * Each codec id and format pair subtitle tracks carry, with its track count, most used
     * first. A subtitle file extension is resolved from the pair.
     *
     * @return Result<list<array{codec_id: string, format: string, tracks: int}>>
     */
    public function subtitleCodecs(): Result
    {
        /** @var Result<list<array{codec_id: string, format: string, tracks: int}>> */
        return $this->cache->get(
            CacheNamespace::FIELD_POPULATION,
            'track_values.text.codec_format',
            $this->readSubtitleCodecs(...),
            static fn(Result $read): bool => $read->isSuccess(),
        );
    }

    /**
     * @param 'language_normalized'|'format'|'channel_layout'|'format_level' $column
     * @return Result<list<string>>
     */
    private function values(StreamKind $kind, string $column): Result
    {
        /** @var Result<list<string>> */
        return $this->cache->get(
            CacheNamespace::FIELD_POPULATION,
            "track_values.{$kind->value}.$column",
            fn(): Result => $this->read($kind, $column),
            static fn(Result $read): bool => $read->isSuccess(),
        );
    }

    /**
     * @param 'language_normalized'|'format'|'channel_layout'|'format_level' $column
     * @return Result<list<string>>
     */
    private function read(StreamKind $kind, string $column): Result
    {
        $table = self::TABLES[$kind->value];
        $rows = $this->runner->fetchAll(
            "SELECT $column AS value, COUNT(*) AS tracks FROM $table
              WHERE $column IS NOT NULL AND $column != ''
              GROUP BY $column
              ORDER BY tracks DESC, value
              LIMIT 500",
            [],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $values = [];
        foreach ($rows->getValue() as $row) {
            $values[] = Cast::toString($row['value'] ?? '');
        }

        /** @var Result<list<string>> $result */
        $result = Result::successWithArray($values);
        return $result;
    }

    /** @return Result<list<string>> */
    private function readAllLanguages(): Result
    {
        $parts = [];
        foreach (self::TABLES as $table) {
            $parts[] = "SELECT language_normalized AS value, COUNT(*) AS tracks FROM $table
                         WHERE language_normalized IS NOT NULL AND language_normalized != ''
                         GROUP BY language_normalized";
        }
        $rows = $this->runner->fetchAll(
            'SELECT value, SUM(tracks) AS tracks FROM (' . implode(' UNION ALL ', $parts) . ')
              GROUP BY value
              ORDER BY tracks DESC, value
              LIMIT 500',
            [],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $values = [];
        foreach ($rows->getValue() as $row) {
            $values[] = Cast::toString($row['value'] ?? '');
        }

        /** @var Result<list<string>> $result */
        $result = Result::successWithArray($values);
        return $result;
    }

    /** @return Result<list<array{codec_id: string, format: string, tracks: int}>> */
    private function readSubtitleCodecs(): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT COALESCE(codec_id, '') AS codec_id, COALESCE(format, '') AS format, COUNT(*) AS tracks
               FROM mediainfo_text_tracks
              GROUP BY codec_id, format
              ORDER BY tracks DESC
              LIMIT 500",
            [],
            __METHOD__,
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $pairs = [];
        foreach ($rows->getValue() as $row) {
            $pairs[] = [
                'codec_id' => Cast::toString($row['codec_id'] ?? ''),
                'format'   => Cast::toString($row['format'] ?? ''),
                'tracks'   => Cast::toInt($row['tracks'] ?? 0),
            ];
        }

        /** @var Result<list<array{codec_id: string, format: string, tracks: int}>> $result */
        $result = Result::successWithArray($pairs);
        return $result;
    }
}
