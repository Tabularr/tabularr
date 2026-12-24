<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Ocr;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DbClock;
use App\MediaProcessing\Subtitles\Ocr\OcrReading;
use App\MediaProcessing\Subtitles\Ocr\OcrReadingStore;
use App\MediaProcessing\Subtitles\Ocr\PictureCue;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Ocr/OcrReadingStore.php
 *
 * A subtitle finds what Tesseract read of its track by the times of its cues and by its words, whatever
 * its file is called and whatever a person changed in it, and never finds the reading of another track.
 */
final class OcrReadingStoreTest extends TestCase
{
    private const array ENGLISH = ['Good evening.', 'The ferry leaves at noon.', 'Where is my hat?', 'Nobody saw the lantern.', 'We should go home now.', 'It is raining again.', 'Close the door, please.', 'I heard a bell.'];
    private const array FRENCH = ['Bonsoir.', 'Le ferry part à midi.', 'Où est mon chapeau ?', "Personne n'a vu la lanterne.", 'Nous devrions rentrer.', 'Il pleut encore.', 'Fermez la porte.', "J'ai entendu une cloche."];

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAReadingComesBackWithItsTextBeforeAndAfterTheRepairsAndItsWords(): void
    {
        $reading = new OcrReading('key', 'eng', [
            ['start' => 1000, 'end' => 2000, 'read' => 'lt is late.', 'repaired' => 'It is late.', 'words' => [['lt', 41, 3, 2, 12, 20, 0], ['is', 96, 20, 2, 14, 20, 0], ['late.', 95, 40, 2, 40, 20, 0]]],
            ['start' => 3000, 'end' => 4000, 'read' => '', 'repaired' => '', 'words' => []],
        ]);

        self::assertTrue($this->store()->save($reading)->isSuccess());

        self::assertEquals($reading, $this->store()->find([['start' => 1000, 'text' => 'It is late.']])->getValue());
    }

    public function testAnEditedSubtitleStillFindsItsReading(): void
    {
        $store = $this->store();
        self::assertTrue($store->save(self::reading('english', self::ENGLISH))->isSuccess());
        // A person corrected a word, moved a cue, took another out, and put in one of their own.
        $cues = [];
        foreach (self::cues(self::ENGLISH) as $index => $cue) {
            $cues[] = match ($index) {
                1 => ['start' => $cue['start'], 'text' => 'The Ferry leaves at <i>noon</i>.'],
                3 => ['start' => $cue['start'] + 250, 'text' => $cue['text']],
                5 => ['start' => 99_000, 'text' => 'My own words.'],
                default => $cue,
            };
        }

        self::assertSame('english', $store->find($cues)->getValue()?->trackKey);
    }

    public function testTheTrackOfAnotherLanguageAtTheSameTimesIsNeverTaken(): void
    {
        $store = $this->store();
        self::assertTrue($store->save(self::reading('french', self::FRENCH))->isSuccess());

        self::assertNull($store->find(self::cues(self::ENGLISH))->getValue());

        self::assertTrue($store->save(self::reading('english', self::ENGLISH))->isSuccess());

        self::assertSame('english', $store->find(self::cues(self::ENGLISH))->getValue()?->trackKey);
        self::assertSame('french', $store->find(self::cues(self::FRENCH))->getValue()?->trackKey);
    }

    public function testASubtitleOfAnotherVideoAndOneWithNoCueFindNone(): void
    {
        $store = $this->store();
        self::assertTrue($store->save(self::reading('english', self::ENGLISH))->isSuccess());

        self::assertNull($store->find(self::cues(self::ENGLISH, 77_777))->getValue());
        self::assertNull($store->find([])->getValue());
    }

    public function testATrackReadAgainTakesThePlaceOfItsEarlierReading(): void
    {
        $store = $this->store();
        self::assertTrue($store->save(self::reading('english', self::ENGLISH))->isSuccess());
        self::assertTrue($store->save(self::reading('english', ['Good evening!', ...array_slice(self::ENGLISH, 1)]))->isSuccess());

        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_ocr_readings'));
        self::assertSame(8, $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_ocr_reading_starts'));
        self::assertSame('Good evening!', $store->find(self::cues(self::ENGLISH))->getValue()?->cues[0]['read'] ?? null);
    }

    public function testReadingsNoOneOpenedForHalfAYearAreDeletedWithTheirStarts(): void
    {
        $store = $this->store();
        self::assertTrue($store->save(self::reading('old', self::FRENCH))->isSuccess());
        self::assertTrue($store->save(self::reading('opened', self::ENGLISH))->isSuccess());
        $now = time();
        $long = DbClock::fromTimestamp($now - (SettingsRegistry::OCR_READING_KEEP_DAYS + 1) * 86_400);
        $this->db->exec("UPDATE runtime.cache_ocr_readings SET used_at = '$long', read_at = '$long'");
        self::assertTrue($store->find(self::cues(self::ENGLISH))->isSuccess());

        self::assertSame(1, $store->prune($now)->getValue());
        self::assertSame('opened', $this->db->querySingle('SELECT track_key FROM runtime.cache_ocr_readings'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_ocr_reading_starts WHERE reading_id NOT IN (SELECT id FROM runtime.cache_ocr_readings)'));
    }

    public function testPastTheSpaceTheyMayTakeTheOnesOpenedLongestAgoGo(): void
    {
        self::assertTrue($this->store()->save(self::reading('first', self::ENGLISH))->isSuccess());
        $bytes = (int) $this->db->querySingle('SELECT bytes FROM runtime.cache_ocr_readings');
        $this->db->exec("UPDATE runtime.cache_ocr_readings SET used_at = '2026-01-01 00:00:00'");
        $store = $this->store($bytes * 2 + 50);
        self::assertTrue($store->save(self::reading('second', self::ENGLISH, 50_000))->isSuccess());
        self::assertTrue($store->save(self::reading('third', self::ENGLISH, 90_000))->isSuccess());

        self::assertSame('second,third', $this->db->querySingle('SELECT group_concat(track_key) FROM (SELECT track_key FROM runtime.cache_ocr_readings ORDER BY id)'));
    }

    public function testATracksKeyChangesWithItsPicturesAndItsLanguageAlone(): void
    {
        $cues = [new PictureCue(1000, 2000, 30, 20, str_repeat("\x80", 600)), new PictureCue(3000, 4000, 40, 20, str_repeat("\x80", 800))];
        $wider = [$cues[0], new PictureCue(3000, 4000, 41, 20, str_repeat("\x80", 820))];

        self::assertSame(OcrReading::trackKeyOf($cues, 'eng'), OcrReading::trackKeyOf([$cues[0]->endingAt(2500), $cues[1]], 'eng'));
        self::assertNotSame(OcrReading::trackKeyOf($cues, 'eng'), OcrReading::trackKeyOf($wider, 'eng'));
        self::assertNotSame(OcrReading::trackKeyOf($cues, 'eng'), OcrReading::trackKeyOf($cues, 'fra'));
    }

    private function store(int $maxBytes = SettingsRegistry::OCR_READING_MAX_BYTES): OcrReadingStore
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return new OcrReadingStore($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), $maxBytes);
    }

    /** @param list<string> $texts */
    private static function reading(string $key, array $texts, int $from = 1000): OcrReading
    {
        return new OcrReading($key, 'eng', array_map(
            static fn(array $cue): array => ['start' => $cue['start'], 'end' => $cue['start'] + 900, 'read' => $cue['text'], 'repaired' => $cue['text'], 'words' => []],
            self::cues($texts, $from),
        ));
    }

    /**
     * @param list<string> $texts
     * @return list<array{start: int, text: string}>
     */
    private static function cues(array $texts, int $from = 1000): array
    {
        return array_map(static fn(string $text, int $index): array => ['start' => $from + $index * 2417, 'text' => $text], $texts, array_keys($texts));
    }
}
