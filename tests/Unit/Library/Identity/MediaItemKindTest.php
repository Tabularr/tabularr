<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Library\Identity\MediaItemKind;
use PHPUnit\Framework\TestCase;

/**
 * The `media_items.kind` CHECK in {@see CurrentSchema} spells the values literally, so this
 * pins it to {@see MediaItemKind}. A value added to one and not the other fails here rather
 * than as a constraint failure on the first write.
 */
final class MediaItemKindTest extends TestCase
{
    public function testTheFreshSchemaAcceptsEveryKindAndNothingElse(): void
    {
        $db = new SqliteConnection(':memory:');
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db);
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();

        $sql = $db->querySingle("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'media_items'");
        self::assertIsString($sql);
        if (preg_match("/kind TEXT NOT NULL DEFAULT '([a-z]+)' CHECK \\(kind IN \\(([^)]*)\\)\\)/", $sql, $match) !== 1) {
            self::fail('media_items.kind carries no default and CHECK list: ' . $sql);
        }

        self::assertSame(MediaItemKind::MEDIA, $match[1], 'The column default is the title kind.');
        $listed = array_map(static fn(string $value): string => trim($value, " '"), explode(',', $match[2]));
        self::assertSame(MediaItemKind::all(), $listed);

        $db->close();
    }
}
