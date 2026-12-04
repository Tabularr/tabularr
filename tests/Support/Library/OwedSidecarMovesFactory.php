<?php

declare(strict_types=1);

namespace Tests\Support\Library;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Library\Rename\OwedSidecarMoveRepository;
use PHPUnit\Framework\Assert;
use Tests\Support\Logging\SpyLogger;

/** The sidecars tasks wrote down before they moved a video, kept in an in-memory runtime database. */
final class OwedSidecarMovesFactory
{
    public readonly SqliteConnection $db;
    public readonly OwedSidecarMoveRepository $repository;

    public function __construct()
    {
        $this->db = new SqliteConnection(':memory:');
        Assert::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        foreach (RuntimeSchema::owedSidecarMoveStatements() as $statement) {
            Assert::assertTrue($this->db->exec($statement));
        }
        $database = new class ($this->db) extends MainDatabase {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct(private readonly SqliteConnection $connection) {}

            #[\Override]
            public function getDb(): SqliteConnection
            {
                return $this->connection;
            }
        };
        $this->repository = new OwedSidecarMoveRepository($database, new SpyLogger(), new SqliteRunnerFactory());
    }

    /** A repository of its own, for a test that does not read what was written down. */
    public static function repository(): OwedSidecarMoveRepository
    {
        return (new self())->repository;
    }

    /** How many videos have sidecar moves written down. */
    public function count(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.media_file_owed_sidecar_moves');
    }
}
