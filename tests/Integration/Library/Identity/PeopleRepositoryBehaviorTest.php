<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ResultStatus;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\DbClock;
use App\Library\Identity\PeopleRepository;
use App\Tasks\Housekeeping\UnlinkedPeopleSweeper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaServerSatelliteDatabase;

final class PeopleRepositoryBehaviorTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private const string NOW = '2026-10-06 12:00:00';
    private MainDatabase $peopleDatabase;
    private PeopleRepository $repository;

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $this->peopleDatabase = $this->mainDatabase();
        $this->repository = new PeopleRepository($this->peopleDatabase, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
        $this->seedTitleChain(1, '/Media/First', '/Media/First/one.mkv');
        $this->seedTitleChain(2, '/Media/Second', '/Media/Second/two.mkv');
    }

    public function testReplacingOneTitleKeepsTheSharedPersonAndTheOtherTitlesCredit(): void
    {
        $person = $this->repository->findOrCreatePlexPerson('Shared Person', 'shared', 'photo');
        $link = ['person_id' => $person, 'role_kind' => 'actor', 'character_name' => 'Character', 'sort_order' => 4];
        self::assertTrue($this->repository->replaceTitlePeople(1, [$link], self::NOW)->isSuccess());
        self::assertTrue($this->repository->replaceTitlePeople(2, [$link], self::NOW)->isSuccess());
        self::assertTrue($this->repository->replaceTitlePeople(1, [], self::NOW)->isSuccess());
        $result = $this->repository->deleteUnreferencedPeople();

        self::assertSame(
            [ResultStatus::Success, 0, 1, 'Character', '4', 'shared', 'photo'],
            [
                $result->getStatus(),
                $result->getValue(),
                $this->rowCount('SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 2'),
                $this->scalar('SELECT character_name FROM media_title_people WHERE media_title_id = 2'),
                $this->scalar('SELECT sort_order FROM media_title_people WHERE media_title_id = 2'),
                $this->scalar('SELECT mediaserver_person_key FROM people'),
                $this->scalar('SELECT photo_url FROM people'),
            ],
        );
        self::assertTrue($this->repository->replaceTitlePeople(2, [], self::NOW)->isSuccess());
        $result = $this->repository->deleteUnreferencedPeople();
        self::assertSame([ResultStatus::Success, 1, 0], [$result->getStatus(), $result->getValue(), $this->rowCount('SELECT COUNT(*) FROM people')]);
    }

    public function testAFailedReplacementRestoresTheOldCredit(): void
    {
        $person = $this->repository->findOrCreateByMusicBrainzIdOrName('Existing', null, self::NOW);
        $this->repository->upsertTitleCredit(1, $person, 'actor', self::NOW);
        $this->db()->exec("CREATE TRIGGER refuse_credit BEFORE INSERT ON media_title_people WHEN NEW.role_kind = 'director' BEGIN SELECT RAISE(ABORT, 'credit refused'); END");
        self::assertTrue($this->repository->replaceTitlePeople(1, [['person_id' => $person, 'role_kind' => 'director', 'character_name' => null, 'sort_order' => 0]], self::NOW)->isFailure());
        self::assertSame(['1', 'actor'], [$this->scalar('SELECT COUNT(*) FROM media_title_people'), $this->scalar('SELECT role_kind FROM media_title_people')]);
    }

    public function testMusicBrainzBackfillKeepsTheSharedPersonAndFindsItById(): void
    {
        $person = $this->repository->findOrCreateByMusicBrainzIdOrName('Shared Artist', null, self::NOW);
        $resolved = $this->repository->findOrCreateByMusicBrainzIdOrName('SHARED ARTIST', 'mb-artist', '2026-10-06 13:00:00');
        self::assertSame(
            [$person, 'mb-artist', '2026-10-06 13:00:00', $person, 1],
            [
                $resolved,
                $this->scalar('SELECT musicbrainz_artist_id FROM people'),
                $this->scalar('SELECT updated_at FROM people'),
                $this->repository->findOrCreateByMusicBrainzIdOrName('Changed Name', 'mb-artist', self::NOW),
                $this->rowCount('SELECT COUNT(*) FROM people'),
            ],
        );
    }

    #[DataProvider('purgeFailures')]
    public function testPurgeFailuresReturnADatabaseFailure(bool $execute): void
    {
        $this->repository->findOrCreateByMusicBrainzIdOrName('Uncredited', null, self::NOW);
        if ($execute) {
            $this->db()->exec("CREATE TRIGGER refuse_person_delete BEFORE DELETE ON people BEGIN SELECT RAISE(ABORT, 'person delete refused'); END");
        } else {
            $this->peopleDatabase->getDb()->exec('ALTER TABLE media_title_people RENAME TO unavailable_title_people');
        }
        $result = $this->repository->deleteUnreferencedPeople();
        self::assertSame([ResultStatus::Failure, ResultSubtype::DatabaseFailure, 1], [$result->getStatus(), $result->getSubtype(), $this->rowCount('SELECT COUNT(*) FROM people')]);
    }

    /** @return iterable<string, array{bool}> */
    public static function purgeFailures(): iterable
    {
        yield 'prepare' => [false];
        yield 'execute' => [true];
    }

    public function testInvalidPersonLinksAreSkippedWithoutLosingAValidCredit(): void
    {
        $person = $this->repository->findOrCreateByMusicBrainzIdOrName('Valid Person', null, self::NOW);
        $links = [];
        foreach ([0, -1, $person] as $id) {
            $links[] = ['person_id' => $id, 'role_kind' => 'actor', 'character_name' => null, 'sort_order' => 0];
        }
        self::assertTrue($this->repository->replaceTitlePeople(1, $links, self::NOW)->isSuccess());
        self::assertTrue($this->repository->replaceTitlePeople(0, $links, self::NOW)->isSuccess());
        self::assertSame([1, (string) $person], [$this->rowCount('SELECT COUNT(*) FROM media_title_people'), $this->scalar('SELECT person_id FROM media_title_people')]);
    }

    /**
     * The Plex sync resolves a person on its own connection and writes the credit after, and
     * Prune History and Logs sweeps on another connection between the two. The person was
     * created by an earlier pass two days ago and no credit names them, as the people a
     * title's second Plex item leaves behind.
     */
    public function testTheSweepBetweenAPlexResolveAndItsCreditWriteKeepsThePersonAndTheCredit(): void
    {
        $twoDaysAgo = DbClock::fromTimestamp(time() - 2 * 86400);
        $this->db()->exec("INSERT INTO people (id, name, mediaserver_person_key, created_at, updated_at) VALUES (54076, 'Stale Person', 'stale-key', '{$twoDaysAgo}', '{$twoDaysAgo}')");
        $sync = new PeopleRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
        $sweeper = new UnlinkedPeopleSweeper(
            new PeopleRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
        );

        $person = $sync->findOrCreatePlexPerson('Stale Person', 'stale-key', null);
        $swept = $sweeper->run();
        $written = $sync->replaceTitlePeople(1, [['person_id' => $person, 'role_kind' => 'actor', 'character_name' => 'Self', 'sort_order' => 0]], self::NOW);

        self::assertSame(
            [54076, 1, 1],
            [$person, $this->rowCount('SELECT COUNT(*) FROM people WHERE id = 54076'), $this->rowCount('SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 1 AND person_id = 54076')],
        );
        self::assertSame([0, 1], [$swept->getValue(), $written->getValue()]);
    }

    /** A person the sweep deletes between the resolve's read and its write is created anew. */
    public function testAPersonDeletedBetweenTheReadAndTheStampIsCreatedAgain(): void
    {
        $twoDaysAgo = DbClock::fromTimestamp(time() - 2 * 86400);
        $this->db()->exec("INSERT INTO people (id, name, mediaserver_person_key, created_at, updated_at) VALUES (54076, 'Stale Person', 'stale-key', '{$twoDaysAgo}', '{$twoDaysAgo}')");
        // The trigger deletes the row the stamp is about to write and skips the stamp, as the
        // sweep's DELETE committing between the two statements leaves it.
        $this->db()->exec('CREATE TRIGGER swept_first BEFORE UPDATE ON people BEGIN DELETE FROM people WHERE id = OLD.id; SELECT RAISE(IGNORE); END');

        $person = $this->repository->findOrCreatePlexPerson('Stale Person', 'stale-key', null);

        self::assertNotSame(54076, $person);
        self::assertSame(
            ['stale-key', 0],
            [$this->scalar('SELECT mediaserver_person_key FROM people WHERE id = ' . $person), $this->rowCount('SELECT COUNT(*) FROM people WHERE id = 54076')],
        );
    }

    /** A credit write SQLite refuses is a failure Result naming the error, and counts nothing. */
    public function testACreditForADeletedPersonIsAFailureNamingTheForeignKey(): void
    {
        $result = $this->repository->replaceTitlePeople(1, [['person_id' => 999, 'role_kind' => 'actor', 'character_name' => null, 'sort_order' => 0]], self::NOW);

        self::assertSame([ResultStatus::Failure, ResultSubtype::DatabaseFailure], [$result->getStatus(), $result->getSubtype()]);
        self::assertStringContainsString('FOREIGN KEY', $result->getMessage());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM media_title_people'));
    }

    #[DataProvider('creditFailures')]
    public function testUnavailableCreditTablesReturnFalse(bool $entry): void
    {
        $person = $this->repository->findOrCreateByMusicBrainzIdOrName('Person', null, self::NOW);
        $this->peopleDatabase->getDb()->exec($entry ? 'ALTER TABLE media_entry_people RENAME TO unavailable_entry_people' : 'ALTER TABLE media_title_people RENAME TO unavailable_title_people');
        self::assertFalse($entry ? $this->repository->upsertEntryCredit(1, $person, 'composer', null, 0, self::NOW) : $this->repository->upsertTitleCredit(1, $person, 'actor', self::NOW));
    }

    /** @return iterable<string, array{bool}> */
    public static function creditFailures(): iterable
    {
        yield 'title' => [false];
        yield 'entry' => [true];
    }
}
