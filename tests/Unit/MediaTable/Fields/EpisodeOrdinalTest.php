<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\Core\Database\SqliteConnection;
use App\MediaTable\Fields\EpisodeOrdinal;
use PHPUnit\Framework\TestCase;

/** Pins the number a season and an episode pack into, in SQL and in PHP. */
final class EpisodeOrdinalTest extends TestCase
{
    public function testEveryNumberSortsAfterTheOneBeforeItAndUnpacksToItsParts(): void
    {
        $db = new SqliteConnection(':memory:');
        $last = -1.0;
        foreach ([[0, 2], [1, 0], [1, 5], [1, 998], [1, 999], [1, 1000], [1, 1001], [1, 1002], [1, 9999], [1, 999_999], [2, 0], [2, 1], [2, 2000], [21, 1], [1999, 4], [2024, 1234], [2025, 1]] as [$volume, $entry]) {
            $value = $db->querySingle('SELECT ' . EpisodeOrdinal::sql((string) $volume, (string) $entry));
            self::assertIsNumeric($value);
            self::assertGreaterThan($last, (float) $value, "S{$volume}E{$entry}");
            self::assertSame(['volume' => $volume, 'entry' => $entry], EpisodeOrdinal::unpack($value));
            // A cell holds the value as text, and a rule as the decimal a person or a list gave.
            self::assertSame(['volume' => $volume, 'entry' => $entry], EpisodeOrdinal::unpack((string) $value));
            $last = (float) $value;
        }
        $db->close();
    }

    /** A saved rule's number and the SQL number are one double, so equality finds the episode. */
    public function testTheDecimalARuleHoldsEqualsTheNumberInSql(): void
    {
        $db = new SqliteConnection(':memory:');
        foreach ([0, 1, 7, 36, 2024] as $volume) {
            for ($entry = 1000; $entry < 12_000; $entry += 37) {
                $decimal = (string) ($volume * 1000 + 999) . '.' . rtrim(sprintf('%06d', $entry), '0');
                $stmt = $db->prepare('SELECT CAST(' . EpisodeOrdinal::sql((string) $volume, (string) $entry) . ' AS REAL) IN (:number)');
                self::assertNotFalse($stmt);
                $stmt->bindValue(':number', (float) $decimal, SQLITE3_FLOAT);
                $result = $stmt->execute();
                self::assertNotFalse($result);
                self::assertSame([1], $result->fetchArray(SQLITE3_NUM), $decimal);
                $result->finalize();
            }
        }
        $db->close();
    }

    /** A number up to 999 is the one a saved filter and style already hold. */
    public function testANumberUpTo999IsTheWholeNumberItWas(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertSame(1005, $db->querySingle('SELECT ' . EpisodeOrdinal::sql('1', '5')));
        self::assertSame(2999, $db->querySingle('SELECT ' . EpisodeOrdinal::sql('2', '999')));
        self::assertSame(7, $db->querySingle('SELECT ' . EpisodeOrdinal::sql('NULL', '7')));
        self::assertSame(3000, $db->querySingle('SELECT ' . EpisodeOrdinal::sql('3', 'NULL')));
        self::assertSame(1999.001001, $db->querySingle('SELECT ' . EpisodeOrdinal::sql('1', '1001')));
        $db->close();
    }
}
