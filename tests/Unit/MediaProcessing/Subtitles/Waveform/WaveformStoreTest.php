<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Waveform;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Waveform\Waveform;
use App\MediaProcessing\Subtitles\Waveform\WaveformStore;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Waveform/WaveformStore.php
 *
 * The store gives a waveform back only while the file keeps the size and modified time it was
 * read with, keeps it compressed, and drops what Audio Reading Retention and Most Space for Audio
 * Readings no longer keep: waveforms not shown for its days, those of deleted files, and past its
 * size the least recently shown first.
 */
final class WaveformStoreTest extends TestCase
{
    private const int DAY = 86_400;

    private SqliteConnection $db;
    private WaveformStore $store;
    private int $keepDays = 90;
    private int $maxMb = 1024;
    private \App\MediaProcessing\Subtitles\Speech\AudioReadingSpace $space;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, deleted_at TEXT)');
        foreach ([1, 2, 3] as $id) {
            $this->db->exec("INSERT INTO media_files (id) VALUES ($id)");
        }
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnCallback(fn(string $key): int => match ($key) {
            'speech_profiles.keep_days' => $this->keepDays,
            'speech_profiles.max_mb' => $this->maxMb,
            default => self::fail('The store reads no other setting, but read ' . $key . '.'),
        });
        $this->store = new WaveformStore($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $config);
        $this->space = new \App\MediaProcessing\Subtitles\Speech\AudioReadingSpace($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $config);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAKeptWaveformComesBackWhileTheFileIsUnchanged(): void
    {
        $levels = str_repeat("\x10\x80\xF0", 20_000);
        self::assertTrue($this->store->save(1, 5000, 1_700_000_000, new Waveform($levels, 2), 3900)->isSuccess());

        $found = $this->store->find(1, 5000, 1_700_000_000, 2);

        self::assertTrue($found->isSuccess());
        self::assertEquals(new Waveform($levels, 2), $found->getValue());
        self::assertLessThan(strlen($levels) / 10, $this->value('SELECT length(levels) FROM runtime.cache_waveforms'), 'The levels are kept compressed.');
        self::assertSame(3900, $this->value('SELECT read_ms FROM runtime.cache_waveforms'));
    }

    public function testAFileThatChangedHasNoWaveform(): void
    {
        self::assertTrue($this->store->save(1, 5000, 1_700_000_000, new Waveform("\x01", 0), 10)->isSuccess());

        self::assertNull($this->store->find(1, 5001, 1_700_000_000, 0)->getValue());
        self::assertNull($this->store->find(1, 5000, 1_700_000_001, 0)->getValue());
        self::assertNull($this->store->find(2, 5000, 1_700_000_000, 0)->getValue());
    }

    public function testAWaveformOfAnotherAudioTrackIsNotGivenBack(): void
    {
        self::assertTrue($this->store->save(1, 5000, 1_700_000_000, new Waveform("\x01", 0), 10)->isSuccess());

        self::assertNull($this->store->find(1, 5000, 1_700_000_000, 1)->getValue());
        self::assertEquals(new Waveform("\x01", 0), $this->store->find(1, 5000, 1_700_000_000, 0)->getValue());
    }

    public function testAReadAgainReplacesTheKeptWaveform(): void
    {
        self::assertTrue($this->store->save(1, 5000, 1_700_000_000, new Waveform("\x01", 0), 10)->isSuccess());
        self::assertTrue($this->store->save(1, 6000, 1_700_000_500, new Waveform("\x02\x03", 1), 20)->isSuccess());

        self::assertEquals(new Waveform("\x02\x03", 1), $this->store->find(1, 6000, 1_700_000_500, 1)->getValue());
        self::assertSame(1, $this->value('SELECT COUNT(*) FROM runtime.cache_waveforms'));
    }

    public function testThePruneDropsWhatIsNotShownForTheDaysToKeepAndWhatIsGone(): void
    {
        $now = 1_800_000_000;
        foreach ([1, 2, 3] as $id) {
            self::assertTrue($this->store->save($id, 5000, 1_700_000_000, new Waveform("\x01", 0), 10)->isSuccess());
        }
        $this->usedAt(1, $now - 91 * self::DAY);
        $this->usedAt(2, $now - 89 * self::DAY);
        $this->usedAt(3, $now - self::DAY);
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-01-01 00:00:00' WHERE id = 3");

        $pruned = $this->store->prune($now);

        self::assertTrue($pruned->isSuccess());
        self::assertSame(2, $pruned->getValue());
        self::assertSame([2], $this->ids());
    }

    public function testPastTheSizeToKeepTheLeastRecentlyShownGoFirst(): void
    {
        $now = 1_800_000_000;
        $this->maxMb = 1;
        // Bytes that do not compress, so each waveform keeps about 450 KB.
        foreach ([1, 2, 3] as $id) {
            self::assertTrue($this->store->save($id, 5000, 1_700_000_000, new Waveform(random_bytes(450_000), 0), 10)->isSuccess());
        }
        $this->usedAt(1, $now - 3 * self::DAY);
        $this->usedAt(2, $now - self::DAY);
        $this->usedAt(3, $now - 2 * self::DAY);

        self::assertTrue($this->store->prune($now)->isSuccess());
        self::assertTrue($this->space->prune()->isSuccess(), 'The store leaves the size to the space it shares with the speech profiles.');

        self::assertSame([2, 3], $this->ids(), 'The two most recently shown waveforms fit in 1 MB, and the third is dropped.');
    }

    private function usedAt(int $id, int $time): void
    {
        $this->db->exec("UPDATE runtime.cache_waveforms SET used_at = '" . DbClock::fromTimestamp($time) . "' WHERE media_file_id = " . $id);
    }

    /** @return list<int> */
    private function ids(): array
    {
        $ids = [];
        $result = $this->db->query('SELECT media_file_id FROM runtime.cache_waveforms ORDER BY media_file_id');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $ids[] = RowCast::int($row[0]);
        }

        return $ids;
    }

    private function value(string $sql): mixed
    {
        return $this->db->querySingle($sql);
    }
}
