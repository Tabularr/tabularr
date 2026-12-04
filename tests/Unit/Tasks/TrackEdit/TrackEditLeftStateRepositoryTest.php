<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Tasks\TrackEdit\TrackEditLeftStateRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * The tracks a run left are found again for the same presets only, remembering them twice keeps one
 * row, a run that finds them keeps the row from the prune, and the prune deletes the rows no run has
 * found since its cutoff.
 */
final class TrackEditLeftStateRepositoryTest extends TestCase
{
    public function testARememberedStateIsFoundForItsPresetsOnly(): void
    {
        [$db, $repository] = self::repository();

        self::assertFalse($repository->wasLeft('presets', 'tracks', 50)->getValue(), 'nothing is remembered at first');
        self::assertTrue($repository->remember('presets', 'tracks', 100)->isSuccess());
        self::assertTrue($repository->remember('presets', 'tracks', 200)->isSuccess(), 'remembering again is no failure');

        self::assertTrue($repository->wasLeft('presets', 'tracks', 150)->getValue());
        self::assertFalse($repository->wasLeft('other presets', 'tracks', 150)->getValue(), 'other presets left nothing');
        self::assertFalse($repository->wasLeft('presets', 'other tracks', 150)->getValue(), 'the presets left no other tracks');
        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM runtime.task_track_edit_left_states'));
        self::assertSame(200, $db->querySingle('SELECT left_at FROM runtime.task_track_edit_left_states'), 'the row keeps the newest time');
    }

    public function testARunThatFindsTheTracksKeepsTheirRowFromThePrune(): void
    {
        [$db, $repository] = self::repository();
        self::assertTrue($repository->remember('presets', 'found', 100)->isSuccess());
        self::assertTrue($repository->remember('presets', 'forgotten', 100)->isSuccess());
        self::assertTrue($repository->remember('presets', 'recent', 400)->isSuccess());

        self::assertTrue($repository->wasLeft('presets', 'found', 300)->getValue());
        self::assertTrue($repository->wasLeft('presets', 'recent', 300)->getValue(), 'an older run never moves the time back');
        $deleted = $repository->deleteLeftBefore(250);

        self::assertSame(1, $deleted->getValue());
        self::assertSame('{"found":300,"recent":400}', $db->querySingle('SELECT json_group_object(state_key, left_at) FROM (SELECT * FROM runtime.task_track_edit_left_states ORDER BY state_key)'));
    }

    /** @return array{SqliteConnection, TrackEditLeftStateRepository} */
    private static function repository(): array
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        foreach (RuntimeSchema::trackEditLeftStateStatements() as $statement) {
            self::assertTrue($db->exec($statement));
        }
        $database = new class ($db) extends MainDatabase {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct(private readonly SqliteConnection $connection) {}

            #[\Override]
            public function getDb(): SqliteConnection
            {
                return $this->connection;
            }
        };

        return [$db, new TrackEditLeftStateRepository($database, new SpyLogger(), new SqliteRunnerFactory())];
    }
}
