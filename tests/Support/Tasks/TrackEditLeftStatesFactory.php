<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\ResultHandler;
use App\Tasks\TrackEdit\TrackEditLeftStateRepository;
use App\Tasks\TrackEdit\TrackEditRepeatGuard;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackSnapshotService;
use PHPUnit\Framework\Assert;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\TrackRecipes;

/** The tracks Edit Tracks left, kept in an in-memory runtime database. */
final class TrackEditLeftStatesFactory
{
    public readonly SqliteConnection $db;
    public readonly TrackEditLeftStateRepository $repository;

    public function __construct()
    {
        $this->db = new SqliteConnection(':memory:');
        Assert::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        foreach (RuntimeSchema::trackEditLeftStateStatements() as $statement) {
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
        $this->repository = new TrackEditLeftStateRepository($database, new SpyLogger(), new SqliteRunnerFactory());
    }

    /** The guard of a schedule's launch, which remembers the tracks it left here. */
    public function guard(TrackRecipes $recipes): TrackEditRepeatGuard
    {
        return new TrackEditRepeatGuard($recipes->compiler(), $recipes->languages(), $this->repository, new TrackSnapshotService(new TrackLanguageNormalizer($recipes->languages())), new ResultHandler(new SpyLogger()));
    }

    /** How many ways of leaving a file's tracks are remembered. */
    public function count(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.task_track_edit_left_states');
    }
}
