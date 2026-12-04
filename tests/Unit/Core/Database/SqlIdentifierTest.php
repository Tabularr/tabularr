<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one place a table, column or alias name is quoted before it is interpolated.
 *
 * The refusal is checked against a live SQLite connection as well as against the string,
 * because what makes it safe is not its shape but that the engine reads it as a name it does
 * not have rather than as anything executable.
 */
final class SqlIdentifierTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function validNames(): array
    {
        return [
            'a table'            => ['media_files', '"media_files"'],
            'a column'           => ['file_path', '"file_path"'],
            'an alias prefix'    => ['mf.file_path', '"mf"."file_path"'],
            'a schema prefix'    => ['runtime.job_logs', '"runtime"."job_logs"'],
            'a leading score'    => ['_internal', '"_internal"'],
            'digits after a letter' => ['v2_index', '"v2_index"'],
            'mixed case'         => ['Cache_MediaInfo', '"Cache_MediaInfo"'],
        ];
    }

    #[DataProvider('validNames')]
    public function testQuotesAName(string $name, string $expected): void
    {
        self::assertSame($expected, (string) SqlIdentifier::quote($name));
        self::assertTrue(SqlIdentifier::isValid($name));
    }

    /** @return array<string, array{string}> */
    public static function refusedNames(): array
    {
        return [
            'empty'                 => [''],
            'a leading digit'       => ['9lives'],
            'a space'               => ['media files'],
            'a closing quote'       => ['media_files"'],
            'a statement separator' => ['media_files; DROP TABLE users'],
            'a comment opener'      => ['media_files /*'],
            'two dots'              => ['a.b.c'],
            'a trailing dot'        => ['media_files.'],
            'a hyphen'              => ['media-files'],
            'a NUL byte'            => ["media_files\0"],
            'a newline'             => ["media_files\nDROP"],
            'a quoted injection'    => ['" UNION SELECT token FROM api_tokens --'],
        ];
    }

    #[DataProvider('refusedNames')]
    public function testRefusesAnythingThatIsNotAName(string $name): void
    {
        self::assertFalse(SqlIdentifier::isValid($name));
        self::assertSame(SqlIdentifier::REFUSED, (string) SqlIdentifier::quote($name));
    }

    /**
     * The refusal is a quoted identifier, so SQLite reads it as a name. A statement carrying
     * one fails at prepare with a message that names its own cause, and it can never be read
     * as a string literal or as a second statement.
     */
    public function testARefusedNameFailsThePrepareRatherThanRunning(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY)');

        $quoted = SqlIdentifier::quote('media_files; DROP TABLE media_files');
        $statement = @$db->prepare('SELECT id FROM ' . $quoted);

        self::assertFalse($statement, 'a refused name must not produce a runnable statement.');
        self::assertStringContainsString('sql identifier refused', $db->lastErrorMsg());

        $survived = $db->querySingle(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'media_files'",
        );
        self::assertSame(1, $survived, 'the refused statement must not have run.');

        $db->close();
    }

    /**
     * A quoted name is the same table as the bare one, which is what makes quoting a pass
     * over existing SQL rather than a change to it.
     */
    public function testAQuotedNameReachesTheSameTable(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY)');
        $db->exec('INSERT INTO media_files (id) VALUES (7)');

        self::assertSame(
            7,
            $db->querySingle('SELECT id FROM ' . SqlIdentifier::quote('media_files')),
        );

        $db->close();
    }
}
