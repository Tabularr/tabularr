<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Fields;

use App\Core\Database\SqliteConnection;
use App\MediaTable\Fields\FilePathParts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Root Directory field, which `FilePathParts::rootSql()` answers, is the first folder of a
 * path with what comes before it: the leading slash of a Linux or macOS path, the drive of a
 * Windows path, and the server and share of a network share. A file that sits in the top folder
 * has no first folder, so the field is empty for it.
 */
final class FilePathPartsTest extends TestCase
{
    /** @return iterable<string, array{string|null, string|null}> */
    public static function paths(): iterable
    {
        yield 'a Linux path' => ['/media/Movies/Alien (1979)/Alien.mkv', '/media'];
        yield 'a file one folder deep' => ['/m/x.mkv', '/m'];
        yield 'a file in the top folder' => ['/a.mkv', null];
        yield 'a Windows drive path' => ['C:/Movies/Alien/Alien.mkv', 'C:/Movies'];
        yield 'a lower case drive' => ['d:/TV/Show/S01E01.mkv', 'd:/TV'];
        yield 'a file in the top folder of a drive' => ['D:/a.mkv', null];
        yield 'a network share' => ['//nas/share/Movies/Alien/a.mkv', '//nas/share/Movies'];
        yield 'a file one folder deep on a share' => ['//nas/share/Movies/a.mkv', '//nas/share/Movies'];
        yield 'a file in the top folder of a share' => ['//nas/share/a.mkv', null];
        yield 'a server with no share' => ['//nas/a.mkv', null];
        yield 'names of other scripts' => ['/media/Mövies/Ünï/é.mkv', '/media'];
        yield 'nothing' => ['', null];
        yield 'no value' => [null, null];
    }

    #[DataProvider('paths')]
    public function testRootIsTheFirstFolderWithItsDriveOrShare(?string $path, ?string $expected): void
    {
        $db = new SqliteConnection(':memory:');
        $statement = $db->prepare('SELECT ' . FilePathParts::rootSql(':path'));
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
