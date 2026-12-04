<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every connection answers PATH_LAST_PART, which the Folder Name field reads, a connection a
 * test opens by itself included.
 */
final class SqliteConnectionPathLastPartTest extends TestCase
{
    /** @return iterable<string, array{string|null, string|null}> */
    public static function paths(): iterable
    {
        yield 'a folder' => ['/Movies/Alien', 'Alien'];
        yield 'a top folder' => ['/Movies', 'Movies'];
        yield 'a name with no slash' => ['Alien', 'Alien'];
        yield 'a trailing slash' => ['/Movies/', ''];
        yield 'nothing' => ['', ''];
        yield 'no value' => [null, null];
        yield 'a name of other scripts' => ['/Anime/進撃の巨人 (2013)', '進撃の巨人 (2013)'];
    }

    #[DataProvider('paths')]
    public function testEveryConnectionAnswersThePartAfterTheLastSlash(?string $path, ?string $expected): void
    {
        $db = new SqliteConnection(':memory:');
        $statement = $db->prepare('SELECT ' . SqliteConnection::PATH_LAST_PART . '(:path)');
        self::assertNotFalse($statement, $db->lastErrorMsg());
        $statement->bindValue(':path', $path, $path === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);

        self::assertIsArray($row);
        self::assertSame($expected, $row[0]);
        $db->close();
    }
}
