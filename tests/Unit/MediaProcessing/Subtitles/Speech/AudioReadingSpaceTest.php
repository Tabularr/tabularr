<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Speech\AudioReadingSpace;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Speech/AudioReadingSpace.php
 *
 * Most Space for Audio Readings is one space for the speech profiles and the waveforms together,
 * and past it the least recently used of either goes first.
 */
final class AudioReadingSpaceTest extends TestCase
{
    private const int MB = 1024 * 1024;
    private const int NOW = 1_800_000_000;

    private SqliteConnection $db;
    private AudioReadingSpace $space;
    private int $maxMb = 16;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnCallback(fn(string $key): int => match ($key) {
            'speech_profiles.max_mb' => $this->maxMb,
            default => self::fail('The space reads no other setting, but read ' . $key . '.'),
        });
        $this->space = new AudioReadingSpace($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $config);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testTheSpeechProfilesAndTheWaveformsShareOneSpace(): void
    {
        $this->profile(1, 9 * self::MB, 1);
        $this->waveform(2, 9 * self::MB, 2);
        $this->profile(3, 1 * self::MB, 3);

        $pruned = $this->space->prune();

        self::assertTrue($pruned->isSuccess());
        self::assertSame(2, $pruned->getValue());
        self::assertSame(['profile 1'], $this->kept(), 'Each kind fits in 16 MB alone, but together the least recently used go.');
    }

    public function testAtTheSmallestSpaceItsWholeSizeIsKeptAndOneByteMoreDropsTheOldest(): void
    {
        $this->profile(1, 8 * self::MB, 1);
        $this->waveform(2, 8 * self::MB, 2);

        self::assertSame(0, $this->space->prune()->getValue());
        self::assertSame(['profile 1', 'waveform 2'], $this->kept());

        $this->waveform(3, 1, 3);

        self::assertSame(1, $this->space->prune()->getValue());
        self::assertSame(['profile 1', 'waveform 2'], $this->kept());
    }

    public function testAtTheLargestSpaceNothingIsDropped(): void
    {
        $this->maxMb = 102_400;
        $this->profile(1, 9 * self::MB, 1);
        $this->waveform(2, 9 * self::MB, 2);

        self::assertSame(0, $this->space->prune()->getValue());
        self::assertSame(['profile 1', 'waveform 2'], $this->kept());
    }

    public function testAnOlderReadingGoesBeforeANewerOneOfTheOtherKind(): void
    {
        $this->waveform(1, 10 * self::MB, 1);
        $this->profile(2, 10 * self::MB, 2);
        $this->waveform(3, 1 * self::MB, 3);

        self::assertTrue($this->space->prune()->isSuccess());

        self::assertSame(['waveform 1'], $this->kept(), 'The older waveform goes with the profile, though alone it would fit.');
    }

    private function profile(int $id, int $bytes, int $daysAgo): void
    {
        $this->db->exec("INSERT INTO runtime.cache_speech_profiles (media_file_id, file_size, file_mtime, audio_stream, audio_layout, audio_codec, audio_title, track_reason, channel, top_db, profile, read_at, read_ms, used_at)
            VALUES ($id, 1, 1, 0, 'stereo', 'aac', '', 'default', 'downmix', 0, zeroblob($bytes), '2026-01-01 00:00:00', 1, '" . DbClock::fromTimestamp(self::NOW - $daysAgo * 86_400) . "')");
    }

    private function waveform(int $id, int $bytes, int $daysAgo): void
    {
        $this->db->exec("INSERT INTO runtime.cache_waveforms (media_file_id, file_size, file_mtime, audio_stream, levels, read_at, read_ms, used_at)
            VALUES ($id, 1, 1, 0, zeroblob($bytes), '2026-01-01 00:00:00', 1, '" . DbClock::fromTimestamp(self::NOW - $daysAgo * 86_400) . "')");
    }

    /** @return list<string> */
    private function kept(): array
    {
        $kept = [];
        $result = $this->db->query("SELECT 'profile ' || media_file_id FROM runtime.cache_speech_profiles UNION ALL SELECT 'waveform ' || media_file_id FROM runtime.cache_waveforms ORDER BY 1");
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $kept[] = RowCast::string($row[0]);
        }

        return $kept;
    }
}
