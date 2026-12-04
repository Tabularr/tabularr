<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Library\Identity\PeopleRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/** Pins person adoption and refuses failed photo updates without losing identity. */
final class PeopleRepositoryMutationTest extends LibraryMutationDatabaseTest
{
    public function testMusicBrainzNameTrimmingAndKeylessAdoptionRetainTheTimestamp(): void
    {
        $repo = $this->repository();
        $id = $repo->findOrCreateByMusicBrainzIdOrName(' Artist ', null, '2026-01-01 00:00:00');
        self::assertGreaterThan(0, $id);
        self::assertSame($id, $repo->findOrCreateByMusicBrainzIdOrName('Artist', 'artist-id', '2026-01-02 00:00:00'));
        self::assertSame(
            [['name' => 'Artist', 'musicbrainz_artist_id' => 'artist-id', 'updated_at' => '2026-01-02 00:00:00']],
            $this->rows('SELECT name, musicbrainz_artist_id, updated_at FROM people'),
        );
        self::assertSame($id, $repo->findOrCreateByMusicBrainzIdOrName('Artist', null, '2026-01-03 00:00:00'));
        self::assertSame(
            [['musicbrainz_artist_id' => 'artist-id', 'updated_at' => '2026-01-02 00:00:00']],
            $this->rows('SELECT musicbrainz_artist_id, updated_at FROM people'),
        );
    }

    public function testFailedPlexPhotoUpdateReturnsZeroAndPreservesTheStoredPerson(): void
    {
        $repo = $this->repository();
        $id = $repo->findOrCreatePlexPerson('Actor', 'key', 'old-photo');
        self::assertGreaterThan(0, $id);
        $this->exec("CREATE TRIGGER refuse_photo BEFORE UPDATE ON people
            BEGIN SELECT RAISE(ABORT, 'photo refused'); END");

        self::assertSame(0, $repo->findOrCreatePlexPerson('Actor', 'key', 'new-photo'));
        self::assertSame(
            [['id' => $id, 'mediaserver_person_key' => 'key', 'photo_url' => 'old-photo']],
            $this->rows('SELECT id, mediaserver_person_key, photo_url FROM people'),
        );
    }

    public function testReplacingCreditsRetainsTheSecondBindingAndSkipsInvalidPeople(): void
    {
        $this->seedTrack();
        $repo = $this->repository();
        $first = $repo->findOrCreatePlexPerson('First', null, null);
        $second = $repo->findOrCreatePlexPerson('Second', null, null);
        self::assertSame(2, $repo->replaceTitlePeople(1, [
            ['person_id' => $first, 'role_kind' => 'actor', 'character_name' => 'Hero', 'sort_order' => 0],
            ['person_id' => 0, 'role_kind' => 'actor', 'character_name' => null, 'sort_order' => 1],
            ['person_id' => $second, 'role_kind' => 'director', 'character_name' => null, 'sort_order' => 2],
        ], '2026-01-02 00:00:00')->getValue());
        self::assertSame([
            ['person_id' => $first, 'role_kind' => 'actor', 'character_name' => 'Hero', 'sort_order' => 0],
            ['person_id' => $second, 'role_kind' => 'director', 'character_name' => null, 'sort_order' => 2],
        ], $this->rows('SELECT person_id, role_kind, character_name, sort_order FROM media_title_people ORDER BY sort_order'));
    }

    private function repository(): PeopleRepository
    {
        return new PeopleRepository($this->main, $this->factory, $this->logger);
    }
}
