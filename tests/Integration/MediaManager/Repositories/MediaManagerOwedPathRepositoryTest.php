<?php

declare(strict_types=1);

namespace Tests\Integration\MediaManager\Repositories;

use App\Core\Database\SqliteRunnerFactory;
use App\Library\Owed\OwedWorkLedger;
use App\MediaManager\Models\MediaManagerOwedPath;
use App\MediaManager\Repositories\MediaManagerOwedPathRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** Pins the owed folders of moved titles against the migrated SQLite schema. */
final class MediaManagerOwedPathRepositoryTest extends TestCase
{
    use CreatesMigratedJobDatabase;

    private MediaManagerOwedPathRepository $repository;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->db->enableExceptions(false);
        $this->repository = new MediaManagerOwedPathRepository($this->library, $this->logger, new SqliteRunnerFactory(), new OwedWorkLedger($this->library, $this->logger, new SqliteRunnerFactory()));
        $this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr', 'Sonarr', 'sonarr'), (2, 'radarr', 'Radarr', 'radarr')");
        $this->db->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES
            (1, '/tv/ANIME-DUB/Show', 'series', '2026-11-11 10:00:00', '2026-11-11 10:00:00'),
            (2, '/tv/ANIME/Show', 'series', '2026-11-11 10:00:00', '2026-11-11 10:00:00'),
            (3, '/movies/Film', 'movie', '2026-11-11 10:00:00', '2026-11-11 10:00:00')");
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /**
     * A second move the service also missed keeps the folder the service still holds the item
     * at, and the row reads the title's current folder.
     */
    public function testASecondMissedMoveKeepsTheFolderTheServiceHolds(): void
    {
        self::assertTrue($this->repository->owe(1, 1, 5, '/tv/ANIME/Show', '2026-11-11 10:00:00')->isSuccess());
        self::assertTrue($this->repository->owe(1, 1, 5, '/tv/Between/Show', '2026-11-11 11:00:00')->isSuccess());

        self::assertEquals(
            [new MediaManagerOwedPath(1, 1, 5, '/tv/ANIME/Show', '/tv/ANIME-DUB/Show', '2026-11-11 10:00:00', null)],
            $this->repository->forItem(1, 5)->getValue(),
        );
    }

    /** Each connection and item reads only its own rows, oldest first. */
    public function testRowsAreReadPerConnectionAndItem(): void
    {
        self::assertTrue($this->repository->owe(3, 2, 9, '/movies/Old Film', '2026-11-11 12:00:00')->isSuccess());
        self::assertTrue($this->repository->owe(2, 1, 6, '/tv/Old', '2026-11-11 11:00:00')->isSuccess());
        self::assertTrue($this->repository->owe(1, 1, 5, '/tv/ANIME/Show', '2026-11-11 10:00:00')->isSuccess());

        self::assertSame([1, 2], array_map(static fn(MediaManagerOwedPath $row): int => $row->mediaTitleId, $this->repository->forConnection(1)->getValue()));
        self::assertSame([3], array_map(static fn(MediaManagerOwedPath $row): int => $row->mediaTitleId, $this->repository->forItem(2, 9)->getValue()));
        self::assertSame([], $this->repository->forItem(1, 9)->getValue());
    }

    public function testAnAttemptIsRecordedAndASentRowIsForgotten(): void
    {
        self::assertTrue($this->repository->owe(1, 1, 5, '/tv/ANIME/Show', '2026-11-11 10:00:00')->isSuccess());
        self::assertTrue($this->repository->owe(2, 1, 5, '/tv/Other', '2026-11-11 10:00:00')->isSuccess());

        self::assertTrue($this->repository->markAttempted(1, 1, 'Sonarr did not answer.', '2026-11-11 10:05:00')->isSuccess());
        self::assertSame('Sonarr did not answer.', $this->repository->forItem(1, 5)->getValue()[0]->lastError);

        self::assertTrue($this->repository->forget(1, 1)->isSuccess());
        self::assertSame([2], array_map(static fn(MediaManagerOwedPath $row): int => $row->mediaTitleId, $this->repository->forItem(1, 5)->getValue()));
    }
}
