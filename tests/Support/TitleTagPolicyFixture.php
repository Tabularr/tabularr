<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Paths\TitlePathResolver;
use App\Library\TitleTags\TitleTagPolicyService;
use Override;
use PHPUnit\Framework\Assert;
use Tests\Support\Logging\SpyLogger;

/**
 * A real {@see TitleTagPolicyService} over an in-memory library database with the current
 * schema, for a test whose subject consults the safety policies.
 *
 * The service is `final`, and a double would answer whether a file is protected from
 * whatever the test told it. {@see protect()} seeds the rows a policy needs to cover one
 * file, so the guard runs its genuine query.
 */
final class TitleTagPolicyFixture
{
    public readonly SqliteConnection $db;
    public readonly TitleTagPolicyService $service;

    private static ?self $unprotected = null;

    /** @param array<string, string> $titlePaths The title folder of each file the test asks about by its folder. */
    public function __construct(array $titlePaths = [])
    {
        $this->db = new SqliteConnection(':memory:');
        Assert::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = new class ($this->db) extends MainDatabase {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct(private readonly SqliteConnection $handle) {}

            #[Override]
            public function getDb(): SqliteConnection
            {
                return $this->handle;
            }

            #[Override]
            public function getDatabasePath(): string
            {
                return ':memory:';
            }
        };
        $logger = new SpyLogger();
        $runnerFactory = new SqliteRunnerFactory();
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();

        $this->service = new TitleTagPolicyService(
            $mainDatabase,
            $logger,
            $runnerFactory,
            new MediaWriteTransaction($mainDatabase, $logger, $runnerFactory),
            self::titlePaths($titlePaths),
        );
    }

    /** A service over a library with no policy, for a subject that only has to be given one. */
    public static function unprotected(): TitleTagPolicyService
    {
        return (self::$unprotected ??= new self())->service;
    }

    /** A resolver that finds every file outside every library, so only library rows protect one. */
    public static function noTitlePaths(): TitlePathResolver
    {
        return self::titlePaths([]);
    }

    /** @param array<string, string> $titlePaths by file path */
    private static function titlePaths(array $titlePaths): TitlePathResolver
    {
        return new class ($titlePaths) extends TitlePathResolver {
            /**
             * @param array<string, string> $titlePaths
             * @noinspection PhpMissingParentConstructorInspection
             */
            public function __construct(private readonly array $titlePaths) {}

            #[Override]
            public function getTitlePath(string $realPath): string
            {
                return $this->titlePaths[$realPath] ?? '';
            }
        };
    }

    /** Makes `$filePath` a live file of a title that an enabled policy of `$policyType` tags. */
    public function protect(string $filePath, string $policyType = 'block_mutation', string $policyName = 'Keep it', ?string $titlePath = null): void
    {
        $now = '2026-09-23 00:00:00';
        $n = (int) $this->db->querySingle('SELECT COUNT(*) FROM media_titles') + 1;
        $statements = [
            "INSERT INTO tags (id, tag_key, label, label_normalized, created_at, updated_at)
             VALUES ({$n}, 'protected-{$n}', 'Protected {$n}', 'protected {$n}', '{$now}', '{$now}')",
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at)
             VALUES ({$n}, 'Title {$n}', '" . SqliteConnection::escapeString($titlePath ?? "/title-{$n}") . "', 'movie', '{$now}', '{$now}')",
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES ({$n}, {$n}, '{$now}', '{$now}')",
            "INSERT INTO media_title_tags (media_title_id, tag_id, source_kind, source_key, created_at, updated_at)
             VALUES ({$n}, {$n}, 'manual', 'manual', '{$now}', '{$now}')",
        ];
        foreach ($statements as $sql) {
            Assert::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
        }

        $file = $this->db->prepare(
            "INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES (:item, :path, :name, 'mkv', 1, 1, :now)",
        );
        Assert::assertNotFalse($file, $this->db->lastErrorMsg());
        $file->bindValue(':item', $n, SQLITE3_INTEGER);
        $file->bindValue(':path', $filePath, SQLITE3_TEXT);
        $file->bindValue(':name', basename($filePath), SQLITE3_TEXT);
        $file->bindValue(':now', $now, SQLITE3_TEXT);
        Assert::assertNotFalse($file->execute(), $this->db->lastErrorMsg());

        $saved = $this->service->save(null, $policyName . ($n > 1 ? ' ' . $n : ''), $policyType, true, [$n]);
        Assert::assertTrue($saved->isSuccess(), $saved->getMessage());
    }
}
