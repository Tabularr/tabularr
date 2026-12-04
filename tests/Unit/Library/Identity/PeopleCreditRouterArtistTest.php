<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Library\Identity\PeopleCreditRouter;
use App\Library\Identity\PeopleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;

/** Checks album artist pairing and the identities of track performers. */
final class PeopleCreditRouterArtistTest extends LibraryMutationDatabaseTest
{
    #[DataProvider('matchingArtists')]
    public function testAlbumAndEntryArtistsUsePairedAlbumIds(string $names, string $ids): void
    {
        $this->seedTrack();
        $this->exec("INSERT INTO people (name, musicbrainz_artist_id, created_at, updated_at)
            VALUES ('Alice', 'other-alice', '2026-01-01 00:00:00', '2026-01-01 00:00:00'),
                   ('Bob', 'other-bob', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->seedArtists($names, $ids, 'bob (guitar);ALICE;Guest');

        self::assertSame(1, self::assertSucceeded($this->router()->routeForFiles([1])));
        self::assertSame([
            ['name' => 'Alice', 'musicbrainz_artist_id' => 'alice-id'],
            ['name' => 'Bob', 'musicbrainz_artist_id' => 'bob-id'],
        ], $this->rows('SELECT p.name, p.musicbrainz_artist_id FROM media_title_people c
            JOIN people p ON p.id = c.person_id ORDER BY p.name'));
        self::assertSame([
            ['name' => 'Bob', 'musicbrainz_artist_id' => 'bob-id', 'credit_detail' => 'guitar', 'sort_order' => 0],
            ['name' => 'Alice', 'musicbrainz_artist_id' => 'alice-id', 'credit_detail' => null, 'sort_order' => 1],
            ['name' => 'Guest', 'musicbrainz_artist_id' => null, 'credit_detail' => null, 'sort_order' => 2],
        ], $this->rows('SELECT p.name, p.musicbrainz_artist_id, c.credit_detail, c.sort_order FROM media_entry_people c
            JOIN people p ON p.id = c.person_id ORDER BY c.sort_order'));
    }

    /** @return array<string, array{string, string}> */
    public static function matchingArtists(): array
    {
        return [
            'semicolon' => ['Alice;Bob', ' alice-id ; bob-id '],
            'spaced slash' => ['Alice / Bob', ' alice-id / bob-id '],
            'different separators' => ['Alice (vocals);Bob', 'alice-id / bob-id'],
        ];
    }

    #[DataProvider('mismatchedIds')]
    public function testMismatchedCountsLeaveEveryArtistWithoutAnId(?string $ids): void
    {
        $this->seedTrack();
        $this->seedArtists('Alice / Bob', $ids, 'Bob;Alice');

        self::assertSame(1, self::assertSucceeded($this->router()->routeForFiles([1])));
        self::assertSame([
            ['name' => 'Alice', 'musicbrainz_artist_id' => null],
            ['name' => 'Bob', 'musicbrainz_artist_id' => null],
        ], $this->rows('SELECT name, musicbrainz_artist_id FROM people ORDER BY name'));
        self::assertCount(2, $this->rows('SELECT * FROM media_title_people'));
        self::assertCount(2, $this->rows('SELECT * FROM media_entry_people'));
    }

    /** @return array<string, array{string|null}> */
    public static function mismatchedIds(): array
    {
        return [
            'one id' => ['alice-id'],
            'extra id' => ['alice-id;bob-id;guest-id'],
            'absent id' => [null],
            'blank id' => ['   '],
        ];
    }

    public function testFeaturedPerformerDoesNotReceiveTheAlbumArtistId(): void
    {
        $this->seedTrack();
        $this->seedArtists('Alice', 'album-alice-id', 'Alice / Guest');

        self::assertSame(1, self::assertSucceeded($this->router()->routeForFiles([1])));
        self::assertSame([
            ['name' => 'Alice', 'musicbrainz_artist_id' => 'album-alice-id'],
            ['name' => 'Guest', 'musicbrainz_artist_id' => null],
        ], $this->rows('SELECT p.name, p.musicbrainz_artist_id FROM media_entry_people c
            JOIN people p ON p.id = c.person_id ORDER BY c.sort_order'));
    }

    /** Seeds distinct track ids so album credits cannot take the track artist identity. */
    private function seedArtists(string $names, ?string $ids, string $performers): void
    {
        $statement = $this->db->prepare('INSERT INTO mediainfo_music_tags
            (media_file_id, album_performer, musicbrainz_album_artist_id, musicbrainz_artist_id,
             performer, created_at, updated_at)
            VALUES (1, :names, :ids, :track_ids, :performers, :now, :now)');
        self::assertNotFalse($statement);
        $statement->bindValue(':names', $names, SQLITE3_TEXT);
        $statement->bindValue(':ids', $ids, $ids === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $statement->bindValue(':track_ids', 'track-alice-id / track-guest-id', SQLITE3_TEXT);
        $statement->bindValue(':performers', $performers, SQLITE3_TEXT);
        $statement->bindValue(':now', '2026-01-01 00:00:00', SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $result->finalize();
        $statement->close();
    }

    private function router(): PeopleCreditRouter
    {
        return new PeopleCreditRouter(
            $this->main,
            $this->factory,
            $this->transaction,
            new PeopleRepository($this->main, $this->factory, $this->logger),
            $this->logger,
        );
    }
}
