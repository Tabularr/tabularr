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
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechChannel;
use App\MediaProcessing\Subtitles\Speech\SpeechProfile;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileAsks;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileRefusal;
use App\MediaProcessing\Subtitles\Speech\SpeechProfiles;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileStore;
use App\MediaProcessing\Subtitles\Speech\SpeechTrackChoice;
use App\MediaProcessing\Subtitles\Speech\SpeechTrackReason;
use PHPUnit\Framework\TestCase;

/**
 * The store gives a profile back only while the file's row keeps the size and modified time the
 * profile was read with, keeps it compressed, and drops what Audio Reading Retention no longer keeps:
 * profiles unused for its days, profiles of changed or deleted files, and past its size the least
 * recently used first. An ask waits, newest first, until it is read or refused.
 */
final class SpeechProfileStoreTest extends TestCase
{
    private const int DAY = 86_400;

    private SqliteConnection $db;
    private SpeechProfileStore $store;
    private SpeechProfileAsks $asks;
    private SpeechProfiles $profiles;
    private int $keepDays = 90;
    private int $maxMb = 1024;
    private \App\MediaProcessing\Subtitles\Speech\AudioReadingSpace $space;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        \Tests\Support\RuntimeOwedWorkViews::createWithLedger($this->db);
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER, file_path TEXT NOT NULL, file_size INTEGER NOT NULL, file_mtime INTEGER NOT NULL, deleted_at TEXT)');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnCallback(fn(string $key): int => match ($key) {
            'speech_profiles.keep_days' => $this->keepDays,
            'speech_profiles.max_mb' => $this->maxMb,
            default => self::fail('The store reads no other setting, but read ' . $key . '.'),
        });
        $logger = self::createStub(LoggerInterface::class);
        $this->store = new SpeechProfileStore($main, $logger, new SqliteRunnerFactory(), $config);
        $this->space = new \App\MediaProcessing\Subtitles\Speech\AudioReadingSpace($main, $logger, new SqliteRunnerFactory(), $config);
        $this->asks = new SpeechProfileAsks($main, $logger, new SqliteRunnerFactory(), new \App\Library\Owed\OwedWorkLedger($main, $logger, new SqliteRunnerFactory()));
        $this->profiles = new SpeechProfiles($this->store, $this->asks, new LanguageUtils(), $config, new ResultHandler($logger));
        foreach ([1, 2, 3] as $id) {
            $this->db->exec("INSERT INTO media_files (id, file_path, file_size, file_mtime) VALUES ($id, '/media/$id.mkv', 1000, 1700000000)");
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAKeptProfileComesBackWhileTheFileIsUnchanged(): void
    {
        $this->keep(1, str_repeat("\x10\xF0", 50_000));

        $found = $this->profiles->profile(1);

        self::assertTrue($found->isSuccess());
        $profile = $found->getValue();
        self::assertInstanceOf(SpeechProfile::class, $profile);
        self::assertSame(str_repeat("\x10\xF0", 50_000), $profile->bytes);
        self::assertSame(-12.5, $profile->topDb);
        self::assertSame(SpeechChannel::Center, $profile->channel);
        self::assertSame(2, $profile->track->index);
        self::assertSame('JA', $profile->track->language);
        self::assertLessThan(1_000, (int) $this->db->querySingle('SELECT length(profile) FROM runtime.cache_speech_profiles'), 'It is kept compressed.');
    }

    /** A file replaced at its path, or edited, has another size or time, and its old profile is not its speech. */
    public function testAReplacedOrEditedFileGetsNoProfileBack(): void
    {
        $this->keep(1, 'abc');
        $this->keep(2, 'abc');
        $this->keep(3, 'abc');
        $this->db->exec('UPDATE media_files SET file_size = 2000 WHERE id = 1');
        $this->db->exec('UPDATE media_files SET file_mtime = 1700000099 WHERE id = 2');
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-12-09 00:00:00' WHERE id = 3");

        foreach ([1, 2, 3] as $id) {
            self::assertNull($this->profiles->profile($id)->getValue(), 'Media file ' . $id . ' changed.');
        }
    }

    public function testAnAskWaitsUntilItIsReadAndAKeptProfileAnswersTheNextAsk(): void
    {
        self::assertTrue($this->profiles->ask(1, 'English')->getValue(), 'Nothing is kept, so the file waits.');
        $ask = $this->asks->next()->getValue();
        self::assertNotNull($ask);
        self::assertSame('EN', $ask->subtitleLanguage);
        self::assertSame('/media/1.mkv', $ask->filePath);

        $this->keep(1, 'abc');
        self::assertTrue($this->asks->done($ask)->isSuccess());

        self::assertNull($this->asks->next()->getValue());
        self::assertFalse($this->profiles->ask(1, 'en')->getValue(), 'The kept profile answers it.');
        self::assertTrue($this->profiles->ask(1, 'en', 0)->getValue(), 'Another track is asked for and read again.');
    }

    /** The latest ask is read first, so the subtitle a person just looked at is not left behind a backlog. */
    public function testTheLatestAskIsReadFirst(): void
    {
        $this->askAt(1, '2026-12-09 10:00:00');
        $this->askAt(3, '2026-12-09 10:05:00');
        $this->askAt(2, '2026-12-09 10:02:00');

        $order = [];
        while (($ask = $this->asks->next()->getValue()) !== null) {
            $order[] = $ask->mediaFileId;
            self::assertTrue($this->asks->done($ask)->isSuccess());
        }

        self::assertSame([3, 2, 1], $order);
    }

    public function testARefusedAskIsNotReadAgainUntilItIsAskedAgain(): void
    {
        self::assertTrue($this->profiles->ask(1, 'en')->isSuccess());
        $ask = $this->asks->next()->getValue();
        self::assertNotNull($ask);
        self::assertTrue($this->asks->refuse($ask, SpeechProfileRefusal::OnlyDubs)->isSuccess());

        self::assertNull($this->asks->next()->getValue());
        self::assertSame(SpeechProfileRefusal::OnlyDubs, $this->profiles->refusal(1)->getValue());
        self::assertSame('', $this->asks->owedState()->getValue());

        self::assertTrue($this->profiles->ask(1, 'en', 0)->isSuccess());
        self::assertSame(1, $this->asks->next()->getValue()?->mediaFileId);
        self::assertNull($this->profiles->refusal(1)->getValue());
    }

    /** An ask made again while its read runs keeps the new time, and the read that ends leaves it. */
    public function testAnAskMadeAgainDuringItsReadStays(): void
    {
        $this->askAt(1, '2026-12-09 10:00:00');
        $taken = $this->asks->next()->getValue();
        self::assertNotNull($taken);
        $this->askAt(1, '2026-12-09 10:01:00');

        self::assertTrue($this->asks->done($taken)->isSuccess());

        self::assertSame('2026-12-09 10:01:00', $this->asks->next()->getValue()?->askedAt);
    }

    public function testProfilesNotUsedForTheDaysToKeepAreDropped(): void
    {
        $now = 1_800_000_000;
        $this->keep(1, 'a');
        $this->keep(2, 'b');
        $this->usedAt(1, $now - 91 * self::DAY);
        $this->usedAt(2, $now - 89 * self::DAY);

        self::assertSame(1, $this->store->prune($now)->getValue());
        self::assertSame([2], $this->keptIds());

        $this->keepDays = 30;
        self::assertSame(1, $this->store->prune($now)->getValue());
        self::assertSame([], $this->keptIds());
    }

    /**
     * Past the size to keep, which the store leaves to the space it shares with the waveforms, the
     * least recently used go first, and a use counts as recent.
     */
    public function testPastTheSizeTheLeastRecentlyUsedAreDroppedFirst(): void
    {
        // The real time, because a use stamps the profile with it.
        $now = time();
        $this->maxMb = 16;
        // Random bytes do not compress, so each profile takes about 6 MB of the 16.
        foreach ([1, 2, 3] as $id) {
            $this->keep($id, random_bytes(6 * 1024 * 1024));
            $this->usedAt($id, $now - (10 - $id) * self::DAY);
        }
        // A sync uses the oldest, which makes it the most recently used.
        self::assertTrue($this->profiles->profile(1)->isSuccess());

        self::assertSame(0, $this->store->prune($now)->getValue(), 'The store drops none for the size itself.');
        self::assertSame(1, $this->space->prune()->getValue());
        self::assertSame([1, 3], $this->keptIds(), 'Media file 2 was the least recently used.');
    }

    public function testThePruneDropsProfilesAndAsksOfFilesThatAreGone(): void
    {
        $now = 1_800_000_000;
        $this->keep(1, 'a');
        $this->keep(2, 'b');
        self::assertTrue($this->profiles->ask(3, 'en')->isSuccess());
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-12-09 00:00:00' WHERE id IN (1, 3)");

        self::assertSame(2, $this->profiles->prune($now)->getValue());
        self::assertSame([2], $this->keptIds());
        self::assertSame('', $this->asks->owedState()->getValue());
    }

    private function keep(int $id, string $bytes): void
    {
        $track = new SpeechAudioTrack(2, 'eac3', 6, '5.1(side)', 'JA', 'Japanese');
        $saved = $this->store->save($id, 1000, 1700000000, new SpeechProfile($bytes, -12.5, $track, SpeechChannel::Center), new SpeechTrackChoice($track, SpeechTrackReason::OriginalLanguage, 'JA', true), 4_200);
        self::assertTrue($saved->isSuccess());
    }

    private function usedAt(int $id, int $at): void
    {
        $this->db->exec("UPDATE runtime.cache_speech_profiles SET used_at = '" . DbClock::fromTimestamp($at) . "' WHERE media_file_id = " . $id);
    }

    private function askAt(int $id, string $at): void
    {
        self::assertTrue($this->asks->ask($id, null, null)->isSuccess());
        $this->db->exec("UPDATE owed_speech_profiles SET asked_at = '" . $at . "' WHERE media_file_id = " . $id);
    }

    /** @return list<int> */
    private function keptIds(): array
    {
        $ids = [];
        $rows = $this->db->query('SELECT media_file_id FROM runtime.cache_speech_profiles ORDER BY media_file_id');
        self::assertNotFalse($rows);
        while (is_array($row = $rows->fetchArray(SQLITE3_NUM))) {
            self::assertIsInt($row[0]);
            $ids[] = $row[0];
        }

        return $ids;
    }
}
