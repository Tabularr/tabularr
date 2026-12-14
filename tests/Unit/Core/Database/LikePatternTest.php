<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\LikePattern;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SQLite3;

/** What a person types matches as it is written under `ESCAPE '\'`, wildcards included. */
final class LikePatternTest extends TestCase
{
    public function testEscapesTheWildcardsAndTheEscapeCharacterBackslashFirst(): void
    {
        self::assertSame('50\\% of a\\_b in C:\\\\TV', LikePattern::escape('50% of a_b in C:\\TV'));
        self::assertSame('%a\\_b%', LikePattern::contains('a_b'));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function searches(): iterable
    {
        yield 'percent' => ['%', ['50% done']];
        yield 'underscore' => ['_', ['a_b']];
        yield 'backslash' => ['\\', ['C:\\TV']];
        yield 'an escape sequence typed as text' => ['\\%', []];
        yield 'plain text' => ['done', ['50% done']];
    }

    /** @param list<string> $expected */
    #[DataProvider('searches')]
    public function testAPatternMatchesOnlyTextHoldingTheValueAsWritten(string $search, array $expected): void
    {
        $db = new SQLite3(':memory:');
        $db->exec('CREATE TABLE t (v TEXT)');
        foreach (['50% done', 'a_b', 'axb', 'C:\\TV', 'plain'] as $value) {
            $insert = $db->prepare('INSERT INTO t (v) VALUES (:v)');
            self::assertNotFalse($insert);
            $insert->bindValue(':v', $value, SQLITE3_TEXT);
            $insert->execute();
        }
        $select = $db->prepare("SELECT v FROM t WHERE v LIKE :p ESCAPE '\\' ORDER BY rowid");
        self::assertNotFalse($select);
        $select->bindValue(':p', LikePattern::contains($search), SQLITE3_TEXT);
        $result = $select->execute();
        self::assertNotFalse($result);
        $found = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $found[] = is_string($row['v'] ?? null) ? $row['v'] : '';
        }
        $db->close();

        self::assertSame($expected, $found);
    }
}
