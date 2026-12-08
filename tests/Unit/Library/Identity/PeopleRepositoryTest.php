<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Library\Identity\PeopleRepository;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use Tests\Support\MediaServerSatelliteDatabase;

final class PeopleRepositoryTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private string $now = '2026-07-10 00:00:00';

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
    }

    public function testFindOrCreatePersonCreatesThenDedupesByName(): void
    {
        $id1 = $this->people()->findOrCreateByMusicBrainzIdOrName('Makoto Shinkai', null, $this->now);
        self::assertGreaterThan(0, $id1);
        // Same name → same row (no duplicate).
        $id2 = $this->people()->findOrCreateByMusicBrainzIdOrName('Makoto Shinkai', null, $this->now);
        self::assertSame($id1, $id2);
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM people'));
    }

    public function testANameThatDiffersOnlyByCaseFindsTheSamePerson(): void
    {
        $id = $this->people()->findOrCreateByMusicBrainzIdOrName('Wong Kar-wai', null, $this->now);

        self::assertSame($id, $this->people()->findOrCreateByMusicBrainzIdOrName('Wong Kar-Wai', null, $this->now));
        self::assertSame($id, $this->people()->findOrCreateByMusicBrainzIdOrName('WONG KAR-WAI', null, $this->now));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM people'));
    }

    /**
     * Two artists whose names differ only by case keep separate rows when their MusicBrainz
     * ids differ. Each spelling finds its own row, and a third spelling finds the lowest id,
     * so the answer never depends on which spelling a pass met first.
     */
    public function testTheExactSpellingWinsAmongCaseVariantsAndThenTheLowestId(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO people (id, name, musicbrainz_artist_id, created_at, updated_at) VALUES
            (7, 'NIGHTMARE', 'mb-jp', '{$this->now}', '{$this->now}'),
            (3, 'Nightmare', 'mb-us', '{$this->now}', '{$this->now}')");

        self::assertSame(7, $this->people()->findOrCreateByMusicBrainzIdOrName('NIGHTMARE', null, $this->now));
        self::assertSame(3, $this->people()->findOrCreateByMusicBrainzIdOrName('Nightmare', null, $this->now));
        self::assertSame(3, $this->people()->findOrCreateByMusicBrainzIdOrName('nightmare', null, $this->now));
        self::assertSame(2, $this->rowCount('SELECT COUNT(*) FROM people'));
    }

    public function testTheNameLookupSeeksTheCaseInsensitiveIndex(): void
    {
        $sql = (new ReflectionClassConstant(PeopleRepository::class, 'NAME_LOOKUP_SQL'))->getValue();
        self::assertIsString($sql);

        $plan = [];
        $result = $this->db()->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan[] = Cast::toString($row['detail'] ?? '');
        }

        self::assertContains('SEARCH people USING INDEX idx_people_name_nocase (name=?)', $plan, implode(' | ', $plan));
    }

    /**
     * A Jellyfin or Emby credit finds its person by name and takes no key. Its photo address fills
     * a person with none, replaces one only where the sync allows it, which it does for its own
     * connection's address and not for another server's, and never replaces a Plex person's
     * photo. A later Plex credit with a key adopts the row and gives it Plex's photo.
     */
    public function testAServerPersonIsFoundByNameAndKeepsAPhotoTheSyncMayNotReplace(): void
    {
        $people = $this->people();
        $own = static fn(string $stored): bool => str_starts_with($stored, 'jellyfin://jellyfin_main/');

        $id = $people->findOrCreateServerPerson('Ava Stone', 'jellyfin://jellyfin_main/Items/p1/Images/Primary?tag=a', $own);
        self::assertSame($id, $people->findOrCreateServerPerson('AVA STONE', 'jellyfin://jellyfin_main/Items/p1/Images/Primary?tag=b', $own));
        self::assertSame('jellyfin://jellyfin_main/Items/p1/Images/Primary?tag=b', $this->scalar('SELECT photo_url FROM people WHERE id = ' . $id), 'its own address moves with the photo');

        self::assertSame($id, $people->findOrCreateServerPerson('Ava Stone', 'emby://emby_main/Items/9/Images/Primary?tag=c', static fn(string $stored): bool => str_starts_with($stored, 'emby://emby_main/')));
        self::assertSame('jellyfin://jellyfin_main/Items/p1/Images/Primary?tag=b', $this->scalar('SELECT photo_url FROM people WHERE id = ' . $id), 'another server in use keeps its address');
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM people WHERE mediaserver_person_key IS NULL AND id = ' . $id), 'a server credit gives no key');

        self::assertSame($id, $people->findOrCreatePlexPerson('Ava Stone', 'plex-7', 'https://metadata-static.plex.tv/ava.jpg'));
        self::assertSame($id, $people->findOrCreateServerPerson('Ava Stone', 'jellyfin://jellyfin_main/Items/p1/Images/Primary?tag=d', static fn(string $stored): bool => true));
        self::assertSame('https://metadata-static.plex.tv/ava.jpg', $this->scalar('SELECT photo_url FROM people WHERE id = ' . $id), 'a Plex person keeps the photo Plex gave');
        self::assertSame('plex-7', $this->scalar('SELECT mediaserver_person_key FROM people WHERE id = ' . $id));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM people'));
        self::assertSame(0, $people->findOrCreateServerPerson('  ', null, $own));
    }

    public function testPlexKeyWinsOverAConflictingName(): void
    {
        $people = $this->people();
        $keyed = $people->findOrCreatePlexPerson('Original Name', 'person-key', 'https://metadata-static.plex.tv/original.jpg');
        $other = $people->findOrCreateByMusicBrainzIdOrName('New Name', null, $this->now);

        self::assertSame($keyed, $people->findOrCreatePlexPerson('New Name', 'person-key', 'https://metadata-static.plex.tv/new.jpg'));
        self::assertNotSame($other, $keyed);
        self::assertSame('https://metadata-static.plex.tv/new.jpg', $this->scalar('SELECT photo_url FROM people WHERE id = ' . $keyed));
        self::assertSame(2, $this->rowCount('SELECT COUNT(*) FROM people'));
    }

    public function testPlexKeyBackfillsTheExistingCaseInsensitiveNameMatch(): void
    {
        $id = $this->people()->findOrCreateByMusicBrainzIdOrName('An Actor', null, $this->now);

        self::assertSame($id, $this->people()->findOrCreatePlexPerson('AN ACTOR', 'first-key', 'https://metadata-static.plex.tv/actor.jpg'));
        self::assertSame('first-key', $this->scalar('SELECT mediaserver_person_key FROM people WHERE id = ' . $id));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM people'));
    }

    /**
     * A name already claimed by another Plex key is a second person with that name. Sharing
     * the row would hand both actors whichever photo the sync met last.
     */
    public function testASecondPlexKeyWithTheSameNameIsADifferentPerson(): void
    {
        $people = $this->people();
        $first = $people->findOrCreatePlexPerson('An Actor', 'first-key', 'https://metadata-static.plex.tv/first.jpg');
        $second = $people->findOrCreatePlexPerson('An Actor', 'second-key', 'https://metadata-static.plex.tv/second.jpg');

        self::assertNotSame($first, $second);
        self::assertSame($first, $people->findOrCreatePlexPerson('An Actor', 'first-key', null));
        self::assertSame('https://metadata-static.plex.tv/first.jpg', $this->scalar('SELECT photo_url FROM people WHERE id = ' . $first));
        self::assertSame('https://metadata-static.plex.tv/second.jpg', $this->scalar('SELECT photo_url FROM people WHERE id = ' . $second));
    }

    public function testACreditWithoutAKeyNeverReplacesAKeyedPersonsPhoto(): void
    {
        $people = $this->people();
        $id = $people->findOrCreatePlexPerson('An Actor', 'person-key', 'https://metadata-static.plex.tv/keyed.jpg');
        $recent = $this->stampPerson($id, 3600);

        self::assertSame($id, $people->findOrCreatePlexPerson('An Actor', null, 'https://example.test/other.jpg'));
        self::assertSame('https://metadata-static.plex.tv/keyed.jpg', $this->scalar('SELECT photo_url FROM people WHERE id = ' . $id));
        self::assertSame($recent, $this->scalar('SELECT updated_at FROM people WHERE id = ' . $id));
    }

    public function testPlexPhotoWritesOnlyWhenThePhotoChanges(): void
    {
        $people = $this->people();
        $photo = 'https://metadata-static.plex.tv/actor.jpg';
        $id = $people->findOrCreatePlexPerson('An Actor', 'person-key', $photo);
        $recent = $this->stampPerson($id, 3600);

        self::assertSame($id, $people->findOrCreatePlexPerson('An Actor', 'person-key', $photo));
        self::assertSame($recent, $this->scalar('SELECT updated_at FROM people WHERE id = ' . $id));
        $before = DbClock::now();
        self::assertSame($id, $people->findOrCreatePlexPerson('An Actor', 'person-key', $photo . '?v=2'));
        self::assertSame($photo . '?v=2', $this->scalar('SELECT photo_url FROM people WHERE id = ' . $id));
        $written = $this->scalar('SELECT updated_at FROM people WHERE id = ' . $id);
        self::assertGreaterThanOrEqual($before, $written);
        self::assertSame($id, $people->findOrCreatePlexPerson('An Actor', null, null));
        self::assertSame($photo . '?v=2', $this->scalar('SELECT photo_url FROM people WHERE id = ' . $id));
        self::assertSame($written, $this->scalar('SELECT updated_at FROM people WHERE id = ' . $id));
    }

    /**
     * A resolve stamps a row older than half the sweep's grace with the real clock, and
     * leaves a younger row unwritten, so a repeat sync within the half still writes nothing.
     */
    public function testAPlexResolveStampsOnlyARowOlderThanHalfTheGrace(): void
    {
        $people = $this->people();
        $halfGrace = SettingsRegistry::UNLINKED_PERSON_GRACE_HOURS * 1800;
        $young = $people->findOrCreatePlexPerson('Young Actor', 'young-key', null);
        $old = $people->findOrCreatePlexPerson('Old Actor', 'old-key', null);
        $youngStamp = $this->stampPerson($young, $halfGrace - 60);
        $this->stampPerson($old, $halfGrace + 60);
        $before = DbClock::now();

        self::assertSame($young, $people->findOrCreatePlexPerson('Young Actor', 'young-key', null));
        self::assertSame($old, $people->findOrCreatePlexPerson('Old Actor', 'old-key', null));

        self::assertSame($youngStamp, $this->scalar('SELECT updated_at FROM people WHERE id = ' . $young));
        self::assertGreaterThanOrEqual($before, $this->scalar('SELECT updated_at FROM people WHERE id = ' . $old));
    }

    /** A person a credit names is never in the sweep's reach, so an old row of theirs is not stamped either. */
    public function testAPlexResolveNeverStampsAPersonACreditNames(): void
    {
        $people = $this->people();
        $this->db()->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Movie', '{$this->now}', '{$this->now}')");
        $credited = $people->findOrCreatePlexPerson('Credited Actor', 'credited-key', null);
        self::assertTrue($people->replaceTitlePeople(1, [['person_id' => $credited, 'role_kind' => 'actor', 'character_name' => null, 'sort_order' => 0]], $this->now)->isSuccess());
        $stamp = $this->stampPerson($credited, SettingsRegistry::UNLINKED_PERSON_GRACE_HOURS * 1800 + 60);

        self::assertSame($credited, $people->findOrCreatePlexPerson('Credited Actor', 'credited-key', null));

        self::assertSame($stamp, $this->scalar('SELECT updated_at FROM people WHERE id = ' . $credited));
    }

    public function testANewPlexPersonCarriesTheRealClock(): void
    {
        $before = DbClock::now();
        $id = $this->people()->findOrCreatePlexPerson('Fresh Actor', 'fresh-key', null);

        self::assertGreaterThanOrEqual($before, $this->scalar('SELECT created_at FROM people WHERE id = ' . $id));
        self::assertGreaterThanOrEqual($before, $this->scalar('SELECT updated_at FROM people WHERE id = ' . $id));
    }

    /** Sets a person's `updated_at` to `$secondsAgo` before the real clock and returns it. */
    private function stampPerson(int $id, int $secondsAgo): string
    {
        $stamp = DbClock::fromTimestamp(time() - $secondsAgo);
        $this->db()->exec("UPDATE people SET updated_at = '{$stamp}' WHERE id = {$id}");

        return $stamp;
    }

    public function testPlexPersonWithoutRemoteFieldsUsesTheExistingNameRule(): void
    {
        $id = $this->people()->findOrCreateByMusicBrainzIdOrName('An Actor', null, $this->now);

        self::assertSame($id, $this->people()->findOrCreatePlexPerson('an actor', null, null));
        self::assertSame(0, $this->people()->findOrCreatePlexPerson(' ', 'key', 'photo'));
    }

    public function testReplaceTitlePeopleInsertsAndReplaces(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Movie', '{$this->now}', '{$this->now}')");
        $actor = $this->people()->findOrCreateByMusicBrainzIdOrName('Kenji Mizuhashi', null, $this->now);
        $director = $this->people()->findOrCreateByMusicBrainzIdOrName('Makoto Shinkai', null, $this->now);

        self::assertTrue($this->people()->replaceTitlePeople(1, [
            ['person_id' => $actor, 'role_kind' => 'actor', 'character_name' => null, 'sort_order' => 0],
            ['person_id' => $director, 'role_kind' => 'director', 'character_name' => null, 'sort_order' => 0],
        ], $this->now)->isSuccess());
        self::assertSame(2, $this->rowCount('SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 1'));

        // Re-sync with a smaller cast → old links are replaced, not accumulated.
        self::assertTrue($this->people()->replaceTitlePeople(1, [
            ['person_id' => $director, 'role_kind' => 'director', 'character_name' => null, 'sort_order' => 0],
        ], $this->now)->isSuccess());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 1'));
        self::assertSame('director', $this->scalar("SELECT role_kind FROM media_title_people WHERE media_title_id = 1"));
    }

    /**
     * A sync records its media server connection on each credit it writes. A second server in use
     * leaves the credits the first one wrote, and takes them over once the first is turned off.
     */
    public function testReplaceTitlePeopleRecordsTheServerConnection(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Movie', '{$this->now}', '{$this->now}')");
        $db->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (4, 'plex-4', 'Plex A', 'plex', 1), (5, 'plex-5', 'Plex B', 'plex', 1)");
        $lead = $this->people()->findOrCreateByMusicBrainzIdOrName('Lead', null, $this->now);
        $friend = $this->people()->findOrCreateByMusicBrainzIdOrName('Friend', null, $this->now);
        $cast = [['person_id' => $lead, 'role_kind' => 'actor', 'character_name' => 'Hero', 'sort_order' => 0]];
        $servers = fn(): string => $this->scalar("SELECT GROUP_CONCAT(person_id || ':' || IFNULL(server_connection_id, 'none'), ',')
            FROM (SELECT person_id, server_connection_id FROM media_title_people WHERE media_title_id = 1 ORDER BY person_id)");

        self::assertTrue($this->people()->replaceTitlePeople(1, $cast, $this->now, serverConnectionId: 4)->isSuccess());
        self::assertSame($lead . ':4', $servers());

        self::assertTrue($this->people()->replaceTitlePeople(1, $cast, $this->now, serverConnectionId: 5)->isSuccess());
        self::assertSame($lead . ':4', $servers(), 'Plex A is in use, so its credit stays its own.');

        $db->exec('UPDATE connections SET enabled = 0 WHERE id = 4');
        $cast[] = ['person_id' => $friend, 'role_kind' => 'actor', 'character_name' => null, 'sort_order' => 1];
        self::assertTrue($this->people()->replaceTitlePeople(1, $cast, $this->now, serverConnectionId: 5)->isSuccess());
        self::assertSame($lead . ':5,' . $friend . ':5', $servers());
    }

    /**
     * A repeat sync of the same cast writes nothing, and a changed cast writes only the credits
     * that differ, so an unchanged credit keeps its id and its stamp.
     */
    public function testReplaceTitlePeopleWritesOnlyTheCreditsThatDiffer(): void
    {
        $this->db()->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/Movie', '{$this->now}', '{$this->now}')");
        [$lead, $friend, $rival, $newcomer] = array_map(
            fn(string $name): int => $this->people()->findOrCreateByMusicBrainzIdOrName($name, null, $this->now),
            ['Lead', 'Friend', 'Rival', 'Newcomer'],
        );
        $cast = [
            ['person_id' => $lead, 'role_kind' => 'actor', 'character_name' => 'Hero', 'sort_order' => 0],
            ['person_id' => $friend, 'role_kind' => 'actor', 'character_name' => 'Friend', 'sort_order' => 1],
            ['person_id' => $rival, 'role_kind' => 'actor', 'character_name' => 'Rival', 'sort_order' => 2],
        ];
        self::assertSame(3, $this->people()->replaceTitlePeople(1, $cast, $this->now)->getValue());
        $leadCredit = $this->scalar("SELECT id FROM media_title_people WHERE person_id = {$lead}");

        $same = $this->people()->replaceTitlePeople(1, $cast, '2026-07-11 00:00:00');
        self::assertTrue($same->isSuccess());
        self::assertSame(0, $same->getValue());
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM media_title_people WHERE updated_at <> '{$this->now}'"));

        $cast[1]['character_name'] = 'Best Friend';
        $cast[2] = ['person_id' => $newcomer, 'role_kind' => 'actor', 'character_name' => null, 'sort_order' => 2];
        self::assertSame(2, $this->people()->replaceTitlePeople(1, $cast, '2026-07-12 00:00:00')->getValue(), 'one credit updated and one inserted');

        self::assertSame($leadCredit, $this->scalar("SELECT id FROM media_title_people WHERE person_id = {$lead}"));
        self::assertSame($this->now, $this->scalar("SELECT updated_at FROM media_title_people WHERE person_id = {$lead}"));
        self::assertSame('Best Friend', $this->scalar("SELECT character_name FROM media_title_people WHERE person_id = {$friend}"));
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM media_title_people WHERE person_id = {$rival}"));
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM media_title_people WHERE person_id = {$newcomer}"));
    }

    public function testReplaceTitlePeopleWithEmptyClearsLinks(): void
    {
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (2, '/lib/M2', '{$this->now}', '{$this->now}')");
        $p = $this->people()->findOrCreateByMusicBrainzIdOrName('Someone', null, $this->now);
        self::assertTrue($this->people()->replaceTitlePeople(2, [['person_id' => $p, 'role_kind' => 'actor', 'character_name' => null, 'sort_order' => 0]], $this->now)->isSuccess());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 2'));

        self::assertTrue($this->people()->replaceTitlePeople(2, [], $this->now)->isSuccess());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM media_title_people WHERE media_title_id = 2'));
        // The person row itself is never auto-deleted.
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM people'));
    }

    /**
     * A person is kept while any credit anywhere still names them, and removed the
     * moment none does.
     *
     * `deleteUnreferencedPeople()` is unscopeable by design. It asks "whose credits are
     * all gone?" over the whole table. So the only thing standing between it and a
     * shared vocabulary is the pair of NOT EXISTS probes, one per credit grain. A
     * person credited only at the entry grain (a track composer) is the case a
     * title-only probe silently deletes.
     */
    public function testAPersonSurvivesOnAnEntryCreditAloneAndGoesWhenTheLastCreditDoes(): void
    {
        $this->seedTitleChain(1, '/lib/Album', '/lib/Album/01.flac');
        $entryId = (int) $this->db()->querySingle('SELECT id FROM media_entries WHERE media_title_id = 1');

        $people = $this->people();
        $titleCredited = $people->findOrCreateByMusicBrainzIdOrName('Title Credited', null, $this->now);
        $entryCredited = $people->findOrCreateByMusicBrainzIdOrName('Entry Credited', null, $this->now);
        $uncredited = $people->findOrCreateByMusicBrainzIdOrName('Uncredited', null, $this->now);
        self::assertTrue($people->upsertTitleCredit(1, $titleCredited, 'actor', $this->now));
        self::assertTrue($people->upsertEntryCredit($entryId, $entryCredited, 'composer', null, 0, $this->now));

        $first = $people->deleteUnreferencedPeople();

        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertSame(1, $first->getValue(), 'Only the person nothing credits goes.');
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM people WHERE id = ' . $titleCredited));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM people WHERE id = ' . $entryCredited), 'An entry-grain credit alone keeps a person.');
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM people WHERE id = ' . $uncredited));

        $this->db()->exec('DELETE FROM media_entry_people');
        $second = $people->deleteUnreferencedPeople();

        self::assertSame(1, $second->getValue());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM people WHERE id = ' . $entryCredited));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM people WHERE id = ' . $titleCredited), 'The title-grain credit still holds its person.');
    }
}
