<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Web\Repositories\AlbumArtistTextRepository;
use App\Web\Repositories\AlbumArtistTexts;
use App\Web\Repositories\ArtistText;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\LibraryMutationDatabaseTest;

/** Whose NFO file an album's panel shows, and when it shows none. */
final class AlbumArtistTextRepositoryTest extends LibraryMutationDatabaseTest
{
    private const string BAND_ID = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO media_titles (id, title_path, title, artist, kind, created_at, updated_at) VALUES (1, '/music/Band/One', 'One', 'Band', 'album', 'n', 'n')");
    }

    public function testTheAlbumsArtistIsShownWithWhatTheFileSays(): void
    {
        $this->artist(1, 'Band', "born_on = NULL, formed_on = '1998-04-05 00:00:00', disbanded_on = '2010', genres_json = '[\"Ambient\"]', styles_json = '[\"ambient\",\"Drone\"]'", 'Two lines.' . "\n" . 'The second.');
        $this->credit(1);

        $texts = $this->texts();
        self::assertEquals(new ArtistText('Band', "Two lines.\nThe second.", ['Ambient', 'Drone'], '', '1998-04-05', '', '2010'), $texts->artist);
        self::assertSame([[], false], [$texts->others, $texts->several]);
    }

    /** A performer of a track is no artist of the album, and neither is one the title does not name. */
    public function testATracksPerformerIsNotTheAlbums(): void
    {
        $this->artist(1, 'Guest', biography: 'A guest.');
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, 'n', 'n')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, 1, 'n', 'n')");
        $this->exec("INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, created_at, updated_at) VALUES (1, 1, 'performer', 'n', 'n')");
        self::assertSame([], $this->texts()->all());

        $this->credit(1);
        self::assertNull($this->texts()->artist, 'The title names Band.');
        self::assertSame(['Guest'], array_column($this->texts()->others, 'name'));
    }

    public function testTheFirstOfSeveralArtistsWithAFileIsShownAndTheOthersAfter(): void
    {
        $this->exec("UPDATE media_titles SET artist = 'One / Two / Three'");
        $this->person(1, 'One');
        $this->artist(2, 'Three', biography: 'Third.');
        $this->artist(3, 'Two', biography: 'Second.');
        $this->artist(4, 'Four', biography: 'Credited, and not named.');
        foreach ([1, 2, 3, 4] as $person) {
            $this->credit($person);
        }

        $texts = $this->texts();
        self::assertSame('Two', $texts->artist?->name, 'The order is the title\'s.');
        self::assertSame(['Three', 'Four'], array_column($texts->others, 'name'));
        self::assertTrue($texts->several);
    }

    public function testANameThatHoldsTheSeparatorIsOneName(): void
    {
        $this->exec("UPDATE media_titles SET artist = 'Love // Hate'");
        $this->artist(1, 'LOVE // HATE', biography: 'One band.');
        $this->credit(1);

        self::assertSame('LOVE // HATE', $this->texts()->artist?->name);
    }

    /** Lidarr may spell the artist otherwise than the tags do. */
    public function testACreditedArtistWithTheAlbumsIdIsTheOneItNames(): void
    {
        $this->exec("UPDATE media_titles SET artist = 'The Band', musicbrainz_artist_id = '" . strtoupper(self::BAND_ID) . "'");
        $this->artist(1, 'Band', biography: 'A band.', artistId: self::BAND_ID);
        self::assertNull($this->texts()->artist, 'An id alone credits nobody, because it may be a track\'s artist\'s.');

        $this->credit(1);
        self::assertSame('Band', $this->texts()->artist?->name);
    }

    public function testAnAlbumNoTagCreditsHasTheOneArtistOfItsName(): void
    {
        $this->artist(1, 'BAND', biography: 'A band.');
        self::assertSame('BAND', $this->texts()->artist?->name);

        $this->artist(2, 'band', biography: 'Another.');
        self::assertSame([], $this->texts()->all());
    }

    public function testAnAlbumWithNoArtistOfItsOwnShowsItsTags(): void
    {
        $this->exec('UPDATE media_titles SET artist = NULL');
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'media', 'n', 'n')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (1, 1, '/music/Band/One/1.flac', '1.flac', 'flac', 1, 1, 'n')");
        $this->exec("INSERT INTO mediainfo_music_tags (media_file_id, album_performer, created_at, updated_at) VALUES (1, 'Band', 'n', 'n')");
        $this->artist(1, 'Band', biography: 'A band.');
        $this->credit(1);

        self::assertSame('Band', $this->texts()->artist?->name);
    }

    public function testVariousArtistsIsNobody(): void
    {
        $this->exec("UPDATE media_titles SET artist = 'VARIOUS Artists'");
        $this->artist(1, 'Various artists', biography: 'Many.');
        $this->credit(1);
        self::assertSame([], $this->texts()->all());

        $this->exec("UPDATE media_titles SET artist = 'Verschiedene Interpreten'");
        $this->exec("UPDATE people SET name = 'Verschiedene Interpreten', musicbrainz_artist_id = '89ad4ac3-39f7-470e-963a-56509c546377'");
        self::assertSame([], $this->texts()->all());
    }

    public function testAFileThatGivesANameAloneShowsNothing(): void
    {
        $this->artist(1, 'Band');
        $this->credit(1);
        self::assertSame([], $this->texts()->all());

        $this->exec("UPDATE nfo_people SET styles_json = '[\"Drone\"]'");
        self::assertSame(['Drone'], $this->texts()->artist?->genres);
    }

    /** A person is born, not formed, and the rest follows the file. */
    public function testTheDatesAreTheFiles(): void
    {
        $dates = static fn(string $born, string $formed, string $died, string $disbanded): array => new ArtistText('A', '', [], $born, $formed, $died, $disbanded)->dates();

        self::assertSame(['Formed 1998', 'Disbanded 2010'], $dates('', '1998', '', '2010'));
        self::assertSame(['Born 1946-09-05 in Stone Town', 'Died 1991'], $dates('1946-09-05 in Stone Town', '1970', '1991', ''));
        self::assertSame(['Died 1991'], $dates('', '1970', '1991', ''));
        self::assertSame(['Disbanded 2010'], $dates('', '', '', '2010'));
        self::assertSame([], $dates('', '', '', ''));
    }

    public function testItGoesWithTheFileTheJoinAndTheReading(): void
    {
        $this->artist(1, 'Band', biography: 'A band.');
        $this->credit(1);
        self::assertNotNull($this->texts()->artist);
        self::assertNull($this->texts(reads: false)->artist, 'Reading turned off.');
        self::assertNull($this->texts(path: '/elsewhere')->artist, 'Reading turned off for its folder.');

        $this->exec('UPDATE nfo_people SET is_winner = 0');
        self::assertNull($this->texts()->artist, 'Another file speaks.');
        $this->exec("UPDATE nfo_people SET is_winner = 0, person_id = NULL, join_kind = 'several'");
        self::assertNull($this->texts()->artist, 'It joins nobody.');
        $this->exec("UPDATE nfo_people SET is_winner = 1, person_id = 1, join_kind = 'name'");
        $this->exec("UPDATE nfo_files SET deleted_at = 'n'");
        self::assertNull($this->texts()->artist, 'The file is gone.');
    }

    public function testATitleThatIsNoAlbumHasNone(): void
    {
        $this->artist(1, 'Band', biography: 'A band.');
        $this->credit(1);
        $this->exec("UPDATE media_titles SET kind = 'movie'");

        self::assertSame([], $this->texts()->all());
        self::assertSame([], $this->texts(99)->all());
    }

    private function person(int $id, string $name, ?string $artistId = null): void
    {
        $this->exec("INSERT INTO people (id, name, musicbrainz_artist_id, created_at, updated_at) VALUES ({$id}, '{$name}', " . ($artistId === null ? 'NULL' : "'{$artistId}'") . ", 'n', 'n')");
    }

    private function artist(int $id, string $name, string $set = '', string $biography = '', ?string $artistId = null): void
    {
        $this->person($id, $name, $artistId);
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, file_size, file_mtime, state_kind, read_owed, created_at, updated_at) VALUES ({$id}, '/music/{$id}/artist.nfo', 'artist', 1, 1, 'read', 0, 'n', 'n')");
        if ($biography !== '') {
            $this->exec("INSERT INTO shared_strings (id, kind, hash, value) VALUES ({$id}, 1, x'0{$id}', '{$biography}')");
        }
        $this->exec("INSERT INTO nfo_people (nfo_file_id, person_id, name, join_kind, is_winner, summary_id, created_at, updated_at) VALUES ({$id}, {$id}, '{$name}', 'name', 1, " . ($biography === '' ? 'NULL' : $id) . ", 'n', 'n')");
        if ($set !== '') {
            $this->exec("UPDATE nfo_people SET {$set} WHERE nfo_file_id = {$id}");
        }
    }

    private function credit(int $person): void
    {
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at) VALUES (1, {$person}, 'performer', 'n', 'n')");
    }

    private function texts(int $titleId = 1, bool $reads = true, string $path = '/music'): AlbumArtistTexts
    {
        $libraries = FixedLibraryRegistry::of([new Library('lib', 'Lib', '', [new LibraryPath($path, 'music', 2, null, false, readNfo: $reads)])]);

        return self::assertSucceeded(new AlbumArtistTextRepository($this->main, $libraries, $this->logger, $this->factory)->ofTitle($titleId));
    }
}
