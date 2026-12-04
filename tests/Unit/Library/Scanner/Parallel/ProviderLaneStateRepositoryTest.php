<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner\Parallel;

use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Library\Scanner\Parallel\ProviderLaneStateRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The saved state of a metadata provider lane that ended its process to wait: one row per scan
 * run and lane, read back as it was saved, deleted with its scan, and deleted by a later scan's
 * start when the scanning process that saved it is gone.
 */
final class ProviderLaneStateRepositoryTest extends LibraryMutationDatabaseTest
{
    private ProviderLaneStateRepository $states;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach (RuntimeSchema::providerLaneStateStatements() as $sql) {
            $this->exec($sql);
        }
        $this->states = new ProviderLaneStateRepository($this->main, $this->logger, $this->factory);
    }

    public function testAStateIsReadBackAsItWasSavedAndASecondSaveReplacesIt(): void
    {
        $owner = new ProcessIdentity(41, 'mark-41');
        $first = ['rounds' => ['scope' => [1, 2]], 'passes' => [['connection' => 'tmdb', 'conversions' => ['movie:imdb:tt1' => '603']]], 'inbox' => 12];
        self::assertTrue($this->states->save('run-a', 'tmdb', $owner, $first)->isSuccess());
        self::assertSame($first, $this->states->load('run-a', 'tmdb')->getValue());

        $second = ['rounds' => ['scope' => [1, 2, 3]], 'passes' => [], 'inbox' => 40];
        self::assertTrue($this->states->save('run-a', 'tmdb', $owner, $second)->isSuccess());
        self::assertSame($second, $this->states->load('run-a', 'tmdb')->getValue());
        self::assertSame([], $this->states->load('run-a', 'thetvdb')->getValue(), 'Another lane has none.');
        self::assertSame([['n' => 1]], $this->rows('SELECT COUNT(*) AS n FROM runtime.scan_provider_lane_states'));
    }

    public function testAScanDeletesOnlyItsOwnStates(): void
    {
        $owner = new ProcessIdentity(41, 'mark-41');
        $this->states->save('run-a', 'tmdb', $owner, ['inbox' => 1])->getValue();
        $this->states->save('run-a', 'thetvdb', $owner, ['inbox' => 1])->getValue();
        $this->states->save('run-b', 'tmdb', $owner, ['inbox' => 1])->getValue();

        self::assertSame(2, $this->states->forgetRun('run-a')->getValue());

        self::assertSame([], $this->states->load('run-a', 'tmdb')->getValue());
        self::assertSame(['inbox' => 1], $this->states->load('run-b', 'tmdb')->getValue());
    }

    /**
     * A scan killed before its end could not delete its states, so the next scan's start deletes
     * those of every scanning process that is gone, and keeps its own and those of a process that
     * runs or cannot be confirmed gone, because deleting a running scan's state costs it its rounds.
     */
    public function testAScanStartDeletesTheStatesOfScansWhoseProcessIsGone(): void
    {
        $this->states->save('run-killed', 'tmdb', new ProcessIdentity(11, 'gone'), ['inbox' => 1])->getValue();
        $this->states->save('run-killed', 'thetvdb', new ProcessIdentity(11, 'gone'), ['inbox' => 1])->getValue();
        $this->states->save('run-running', 'tmdb', new ProcessIdentity(12, 'alive'), ['inbox' => 1])->getValue();
        $this->states->save('run-unsure', 'tmdb', new ProcessIdentity(13, ''), ['inbox' => 1])->getValue();
        $this->states->save('run-new', 'tmdb', new ProcessIdentity(11, 'gone'), ['inbox' => 1])->getValue();
        $presence = static fn(ProcessIdentity $owner): ProcessPresence => match ($owner->startMark) {
            'gone' => ProcessPresence::Gone,
            'alive' => ProcessPresence::Running,
            default => ProcessPresence::Unconfirmed,
        };

        self::assertSame(2, $this->states->forgetRunsOfEndedScans('run-new', $presence)->getValue());

        self::assertSame([], $this->states->load('run-killed', 'tmdb')->getValue());
        self::assertSame(['inbox' => 1], $this->states->load('run-running', 'tmdb')->getValue());
        self::assertSame(['inbox' => 1], $this->states->load('run-unsure', 'tmdb')->getValue());
        self::assertSame(['inbox' => 1], $this->states->load('run-new', 'tmdb')->getValue(), 'The starting scan keeps its own.');
    }

    public function testAStateThatIsNotJsonReadsAsNone(): void
    {
        $this->exec("INSERT INTO runtime.scan_provider_lane_states (run_key, lane, state_json, saved_at) VALUES ('run-a', 'tmdb', 'not json', '2026-11-29 00:00:00')");

        self::assertSame([], $this->states->load('run-a', 'tmdb')->getValue());
    }
}
