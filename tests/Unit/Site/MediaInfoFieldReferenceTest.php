<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\MediaInfo\Parsing\MediaInfoFieldNames;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once __DIR__ . '/../../../tools/export-mediainfo-field-reference.php';

/**
 * Holds the manual's MediaInfo fields page to the column catalog, and its measured Misc keys
 * to the fields the app now stores in columns.
 */
final class MediaInfoFieldReferenceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string REPOSITORY = __DIR__ . '/../../..';

    public function testThePageMatchesTheCatalogAndTheMeasurement(): void
    {
        self::assertSame(
            mediainfo_reference_page(self::REPOSITORY),
            (string) file_get_contents(self::REPOSITORY . '/' . MEDIAINFO_REFERENCE_PAGE),
            "The MediaInfo fields page is stale. Run:\n    php tools/export-mediainfo-field-reference.php\n",
        );
    }

    /**
     * The measurement file keeps its date, and the page names none, because a reader takes a
     * date beside a measured number for an internal note.
     */
    public function testThePageNamesNoMeasurementDate(): void
    {
        $measurement = mediainfo_reference_measurement(self::REPOSITORY);

        self::assertStringNotContainsString($measurement['measured_on'], mediainfo_reference_page(self::REPOSITORY));
    }

    /**
     * A key promoted to a column leaves `misc` on the next read of each file, so a measured
     * list still naming it would send a reader to ask for a column that exists.
     */
    public function testNoMeasuredMiscKeyHasAColumnNow(): void
    {
        $measurement = mediainfo_reference_measurement(self::REPOSITORY);
        self::assertSame(array_keys(MEDIAINFO_REFERENCE_KINDS), array_keys($measurement['kinds']));

        foreach ($measurement['kinds'] as $group => $kind) {
            $stored = array_keys(MediaInfoFieldNames::forGroup($group));
            self::assertNotSame([], $kind['misc']);
            self::assertSame(
                [],
                array_values(array_intersect(array_keys($kind['misc']), $stored)),
                sprintf("A measured %s Misc key now has a column. Measure again:\n    php tools/export-mediainfo-field-reference.php --measure=<database copy>\n", $group),
            );
        }
    }

    public function testTheMeasurementIsDatedAndCountsTracks(): void
    {
        $measurement = mediainfo_reference_measurement(self::REPOSITORY);

        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $measurement['measured_on']);
        self::assertGreaterThan(0, $measurement['files']);
        foreach ($measurement['kinds'] as $group => $kind) {
            self::assertGreaterThan(0, $kind['tracks'], $group);
            foreach ([...array_keys($kind['misc']), ...array_keys($kind['extra'])] as $key) {
                self::assertStringStartsNotWith('_', (string) $key, 'A key starting with _ is the app\'s own marker.');
            }
        }
    }

    public function testTheWrittenPartEndsAtTheFirstTrackKindHeading(): void
    {
        $page = "Intro.\n\n## Ask\n\nText.\n\n## General\n\nOld table.\n";

        self::assertSame("Intro.\n\n## Ask\n\nText.\n\n", mediainfo_reference_written_part($page));
        self::assertSame("Only prose.\n", mediainfo_reference_written_part("Only prose.\n\n"));
    }

    public function testTheMeasureCountsKeysPerTrackAndWritesNothingBesideTheDatabase(): void
    {
        $directory = $this->createTemporaryDirectory('field-reference');
        $database = $directory . '/library.db';
        $db = new \SQLite3($database);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY)');
        $db->exec('INSERT INTO media_files (id) VALUES (1), (2), (3)');
        foreach (array_keys(MEDIAINFO_REFERENCE_KINDS) as $group) {
            $db->exec("CREATE TABLE mediainfo_{$group}_tracks (misc_json TEXT, extra_json TEXT)");
        }
        $db->exec(<<<'SQL'
            INSERT INTO mediainfo_video_tracks (misc_json, extra_json) VALUES
                ('{"MaxCLL":"1000","_ffprobe":"1"}', '{"VENDOR_ID":"x"}'),
                ('{"MaxCLL":"400","Standard":"PAL","Stored_Height":"1088"}', NULL),
                ('not json', '[]')
            SQL);
        $db->exec(<<<'SQL'
            INSERT INTO mediainfo_general_tracks (misc_json, extra_json) VALUES
                ('{"Comment":"a","File_Created_Date":"2024-12-01 13:21:07 UTC"}', '{"ARTIST":"x","ALBUM":"y"}')
            SQL);
        $db->close();
        self::assertSame(['library.db'], self::filesIn($directory));

        $measurement = mediainfo_reference_measure($database, '2026-11-12');

        self::assertSame(['library.db'], self::filesIn($directory), 'The measure wrote beside the database.');
        // A key that now has a column, or that the parser drops, is left out of Misc.
        self::assertSame(3, $measurement['files']);
        self::assertSame(['tracks' => 3, 'misc' => ['MaxCLL' => 2, 'Standard' => 1], 'extra' => ['VENDOR_ID' => 1], 'extra_names' => 1], $measurement['kinds']['video']);
        self::assertSame(['tracks' => 1, 'misc' => ['Comment' => 1], 'extra' => [], 'extra_names' => 2], $measurement['kinds']['general']);
    }

    /** An exact count would describe the one library the measurement read. */
    public function testEveryCountIsRoundedToTwoDigits(): void
    {
        self::assertSame(0, mediainfo_reference_rounded(0));
        self::assertSame(99, mediainfo_reference_rounded(99));
        self::assertSame(110, mediainfo_reference_rounded(114));
        self::assertSame(140_000, mediainfo_reference_rounded(143_310));

        $measurement = mediainfo_reference_measurement(self::REPOSITORY);
        $counts = [$measurement['files']];
        foreach ($measurement['kinds'] as $kind) {
            array_push($counts, $kind['tracks'], $kind['extra_names'], ...array_values($kind['misc']), ...array_values($kind['extra']));
        }
        self::assertSame(array_map(mediainfo_reference_rounded(...), $counts), $counts);
    }

    /** The committed file describes a library a fifth the size of the one measured. */
    public function testTheWrittenMeasurementDividesEachCountByFiveBeforeRoundingIt(): void
    {
        self::assertSame(5, MEDIAINFO_REFERENCE_SCALE);
        self::assertSame(100_000, mediainfo_reference_scaled(500_000, 5));
        self::assertSame(2_500, mediainfo_reference_scaled(12_345, 5));
        self::assertSame(1, mediainfo_reference_scaled(7, 5));
        self::assertSame(3, mediainfo_reference_scaled(3, 1));
    }

    public function testTheMeasureRefusesACopyWhoseWriteAheadLogHoldsChanges(): void
    {
        $directory = $this->createTemporaryDirectory('field-reference');
        $database = $directory . '/library.db';
        (new \SQLite3($database))->close();
        file_put_contents($database . '-wal', 'pages');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('library.db-wal holds changes the measure would skip');
        mediainfo_reference_measure($database, '2026-11-12');
    }

    /** @return list<string> */
    private static function filesIn(string $directory): array
    {
        $names = array_values(array_diff(scandir($directory) ?: [], ['.', '..']));
        sort($names);

        return $names;
    }

    public function testTheBuildersCallTextTracksSubtitle(): void
    {
        $source = (string) file_get_contents(self::REPOSITORY . '/web/assets/js/app/source-options.js');

        self::assertStringContainsString('text: "Subtitle"', $source, 'The page names the text source as the builders do.');
        self::assertSame('Subtitle', MEDIAINFO_REFERENCE_KINDS['text']['source']);
    }
}
