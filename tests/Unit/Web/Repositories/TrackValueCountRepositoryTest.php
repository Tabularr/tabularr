<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Cache\CacheNamespace;
use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Tasks\TrackEdit\StreamKind;
use App\Web\Repositories\TrackValueCountRepository;
use PHPUnit\Framework\TestCase;

/**
 * The library's track languages and formats, most used first, through a real cache on an
 * in-memory database.
 */
final class TrackValueCountRepositoryTest extends TestCase
{
    private SqliteConnection $db;
    private VersionedCache $cache;
    private TrackValueCountRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        foreach (['mediainfo_video_tracks', 'mediainfo_audio_tracks', 'mediainfo_text_tracks'] as $table) {
            $this->db->exec("CREATE TABLE $table (id INTEGER PRIMARY KEY, media_file_id INTEGER, language_normalized TEXT, format TEXT, codec_id TEXT, channel_layout TEXT, format_level TEXT)");
        }
        $this->db->exec('CREATE TABLE cache_versions (namespace TEXT PRIMARY KEY, version INTEGER NOT NULL DEFAULT 0, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $this->cache = new VersionedCache(
            new CacheVersionRepository($mainDatabase, $logger, new SqliteRunnerFactory()),
            $logger,
            new DatabaseEpoch(sys_get_temp_dir() . '/versioned-cache-epoch-never-written'),
        );
        $this->repository = new TrackValueCountRepository($mainDatabase, $logger, new SqliteRunnerFactory(), $this->cache);
    }

    /** @param list<array{0: string|null, 1: string|null}> $rows language and format per track */
    private function seed(string $table, array $rows): void
    {
        foreach ($rows as [$language, $format]) {
            $statement = $this->db->prepare("INSERT INTO $table (media_file_id, language_normalized, format) VALUES (1, :language, :format)");
            self::assertNotFalse($statement);
            $statement->bindValue(':language', $language);
            $statement->bindValue(':format', $format);
            $statement->execute();
        }
    }

    public function testLanguagesAndFormatsComeMostUsedFirstWithoutBlanks(): void
    {
        $this->seed('mediainfo_audio_tracks', [
            ['EN', 'AAC'], ['JA', 'E-AC-3'], ['JA', 'E-AC-3'], ['TL', 'E-AC-3'], ['JA', ''], [null, 'MLP FBA'], ['', 'AAC'],
        ]);
        $this->seed('mediainfo_text_tracks', [['EN', 'PGS']]);

        $languages = $this->repository->languages(StreamKind::Audio);
        $formats = $this->repository->formats(StreamKind::Audio);

        self::assertTrue($languages->isSuccess());
        self::assertTrue($formats->isSuccess());
        self::assertSame(['JA', 'EN', 'TL'], $languages->getValue());
        self::assertSame(['E-AC-3', 'AAC', 'MLP FBA'], $formats->getValue());
        self::assertSame(['PGS'], $this->repository->formats(StreamKind::Text)->getValue());
    }

    public function testAListIsServedFromTheCacheUntilALibraryScanBumpsIt(): void
    {
        $this->seed('mediainfo_text_tracks', [['EN', 'PGS']]);
        self::assertSame(['EN'], $this->repository->languages(StreamKind::Text)->getValue());

        $this->seed('mediainfo_text_tracks', [['TL', 'PGS'], ['TL', 'PGS']]);
        self::assertSame(['EN'], $this->repository->languages(StreamKind::Text)->getValue());

        self::assertTrue($this->cache->bump(CacheNamespace::FIELD_POPULATION)->isSuccess());
        $this->cache->beginRequest();
        self::assertSame(['TL', 'EN'], $this->repository->languages(StreamKind::Text)->getValue());
    }

    public function testAFailedReadIsAFailureAndIsNotCached(): void
    {
        $this->db->exec('DROP TABLE mediainfo_audio_tracks');
        self::assertTrue($this->repository->formats(StreamKind::Audio)->isFailure());

        $this->db->exec('CREATE TABLE mediainfo_audio_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER, language_normalized TEXT, format TEXT)');
        $this->seed('mediainfo_audio_tracks', [['EN', 'FLAC']]);
        self::assertSame(['FLAC'], $this->repository->formats(StreamKind::Audio)->getValue());
    }

    /** @param list<array{0: string, 1: string|null}> $rows one value of `$column` per track, with its language */
    private function seedColumn(string $table, string $column, array $rows): void
    {
        foreach ($rows as [$value, $language]) {
            $statement = $this->db->prepare("INSERT INTO $table (media_file_id, $column, language_normalized) VALUES (1, :value, :language)");
            self::assertNotFalse($statement);
            $statement->bindValue(':value', $value);
            $statement->bindValue(':language', $language);
            $statement->execute();
        }
    }

    public function testChannelLayoutsAndFormatLevelsComeMostUsedFirstWithoutBlanks(): void
    {
        $this->seedColumn('mediainfo_audio_tracks', 'channel_layout', [['L R', null], ['C L R Ls Rs LFE', null], ['C L R Ls Rs LFE', null], ['', null]]);
        $this->seedColumn('mediainfo_video_tracks', 'format_level', [['4.1', null], ['5', null], ['5', null], ['', null]]);

        self::assertSame(['C L R Ls Rs LFE', 'L R'], $this->repository->channelLayouts()->getValue());
        self::assertSame(['5', '4.1'], $this->repository->formatLevels()->getValue());
    }

    public function testAllLanguagesSumTheThreeTrackTables(): void
    {
        $this->seed('mediainfo_video_tracks', [['JA', 'AVC']]);
        $this->seed('mediainfo_audio_tracks', [['JA', 'AAC'], ['EN', 'AAC']]);
        $this->seed('mediainfo_text_tracks', [['EN', 'PGS'], ['EN', 'PGS'], ['', 'PGS'], [null, 'PGS']]);

        self::assertSame(['EN', 'JA'], $this->repository->allLanguages()->getValue());
    }

    public function testSubtitleCodecsCountEachCodecAndFormatPair(): void
    {
        foreach ([['S_TEXT/UTF8', 'UTF-8'], ['S_HDMV/PGS', 'PGS'], ['S_HDMV/PGS', 'PGS'], [null, 'SubRip']] as [$codec, $format]) {
            $statement = $this->db->prepare('INSERT INTO mediainfo_text_tracks (media_file_id, codec_id, format) VALUES (1, :codec, :format)');
            self::assertNotFalse($statement);
            $statement->bindValue(':codec', $codec);
            $statement->bindValue(':format', $format);
            $statement->execute();
        }

        $pairs = $this->repository->subtitleCodecs()->getValue();

        self::assertSame(['codec_id' => 'S_HDMV/PGS', 'format' => 'PGS', 'tracks' => 2], $pairs[0]);
        self::assertContains(['codec_id' => '', 'format' => 'SubRip', 'tracks' => 1], $pairs);
        self::assertCount(3, $pairs);
    }

    /** Failed subtitle reads are retried after the missing table returns. */
    public function testFailedSubtitleCodecReadsAreNotCached(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE mediainfo_text_tracks'));
        self::assertTrue($this->repository->subtitleCodecs()->isDatabaseFailure());
        self::assertTrue($this->db->exec('CREATE TABLE mediainfo_text_tracks (codec_id TEXT, format TEXT)'));
        self::assertTrue($this->db->exec("INSERT INTO mediainfo_text_tracks VALUES ('S_TEXT/UTF8', 'UTF-8')"));
        $result = $this->repository->subtitleCodecs();
        self::assertTrue($result->isSuccess());
        self::assertSame([['codec_id' => 'S_TEXT/UTF8', 'format' => 'UTF-8', 'tracks' => 1]], $result->getValue());
    }

}
