<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Support;

use App\Core\Database\SqliteConnection;
use App\MediaServer\Support\MediaServerCalendarDay;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the day a stored release date names, in SQL and in PHP. */
final class MediaServerCalendarDayTest extends TestCase
{
    protected function tearDown(): void
    {
        date_default_timezone_set('UTC');
    }

    #[DataProvider('dates')]
    public function testADateNamesOneDayWhereverItIsRead(string $stored, string $day): void
    {
        $db = new SqliteConnection(':memory:');
        $stmt = $db->prepare('SELECT ' . MediaServerCalendarDay::sql('stored') . ' FROM (SELECT :stored AS stored)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':stored', $stored, SQLITE3_TEXT);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        self::assertSame([$day], $result->fetchArray(SQLITE3_NUM));
        $result->finalize();
        $db->close();

        foreach (['America/Los_Angeles', 'UTC', 'Asia/Manila'] as $zone) {
            date_default_timezone_set($zone);
            self::assertSame($day, MediaServerCalendarDay::of($stored), $zone);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function dates(): array
    {
        return [
            'Plex'                             => ['2006-10-06', '2006-10-06'],
            'UTC'                              => ['2006-10-06 00:00:00', '2006-10-06'],
            'California, summer'               => ['2006-10-06 07:00:00', '2006-10-06'],
            'Hawaii'                           => ['2006-10-06 10:00:00', '2006-10-06'],
            'Berlin, summer'                   => ['2006-10-05 22:00:00', '2006-10-06'],
            'Manila'                           => ['2006-10-05 16:00:00', '2006-10-06'],
            'India'                            => ['2006-10-05 18:30:00', '2006-10-06'],
            'New Zealand, summer'              => ['2006-12-31 11:00:00', '2007-01-01'],
            'the moment a file was made'       => ['2006-10-05 17:14:59', '2006-10-05'],
            'an evening that is no midnight'   => ['2006-10-05 17:15:00', '2006-10-05'],
            'the last day of February'         => ['2024-02-28 23:00:00', '2024-02-29'],
        ];
    }

    public function testAValueThatIsNoDateIsShownAsItIs(): void
    {
        self::assertSame('', MediaServerCalendarDay::of(' '));
        self::assertSame('soon', MediaServerCalendarDay::of('soon'));
    }
}
