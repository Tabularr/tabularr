<?php

declare(strict_types=1);

namespace Tests\Integration\Nfo;

use App\Core\Utils\RowCast;
use App\Nfo\Reading\NfoBlock;
use App\Nfo\Reading\NfoParser;
use App\Nfo\Reading\NfoState;
use App\Nfo\Writing\NfoMark;
use App\Nfo\Writing\NfoPlan;
use App\Nfo\Writing\NfoPlanKind;
use App\Nfo\Writing\NfoTarget;
use App\Nfo\Writing\NfoTargets;
use App\Nfo\Writing\NfoVideoRefusal;
use App\Nfo\Writing\NfoWriteOptions;
use App\Nfo\Writing\NfoXml;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FixedInstallationId;
use Tests\Support\NfoWriterDatabaseTest;

/**
 * What an `album.nfo` holds, in which tags, which folders get none, and how the file Tabularr wrote
 * stands in the merge. The album is title 3, with Lidarr as connection 6.
 */
final class NfoAlbumWriterTest extends NfoWriterDatabaseTest
{
    private const string ARTIST = '11111111-1111-4111-8111-111111111111';

    private const string GROUP = '22222222-2222-4222-8222-222222222222';

    private const string RELEASE = '33333333-3333-4333-8333-333333333333';

    protected function setUp(): void
    {
        parent::setUp();
        $this->album();
        $this->exec("UPDATE mediainfo_music_tags SET musicbrainz_release_id = upper(musicbrainz_release_id)");
    }

    public function testAnAlbumsFileHoldsTheMergedValuesInTheTagsKodiAndJellyfinRead(): void
    {
        $this->lidarr();

        $plan = $this->planAlbum();
        self::assertSame(NfoPlanKind::Create, $plan->kind);
        $this->write($plan);

        $bytes = (string) file_get_contents($this->albumFile());
        self::assertTrue(NfoMark::holds($bytes, FixedInstallationId::ID, FixedInstallationId::PLACE));
        foreach ([
            '<title>First Light</title>',
            "<albumArtistCredits>\n    <artist>Lanternfish</artist>\n    <musicBrainzArtistID>" . self::ARTIST . "</musicBrainzArtistID>\n  </albumArtistCredits>",
            '<genre>Ambient</genre>', '<genre>Drone</genre>', '<type>EP</type>', '<review>Recorded at night &amp; at dawn.</review>',
            '<releasedate>2001-02-03</releasedate>', '<year>2001</year>', '<label>Northlight</label>', '<studio>Northlight</studio>',
            '<musicbrainzalbumid>' . self::RELEASE . '</musicbrainzalbumid>', '<musicbrainzreleasegroupid>' . self::GROUP . '</musicbrainzreleasegroupid>',
            '<musicbrainzartistid>' . self::ARTIST . '</musicbrainzartistid>',
        ] as $tag) {
            self::assertStringContainsString($tag, $bytes);
        }
        self::assertStringNotContainsString('<uniqueid', $bytes, 'An album has no ids of the movie sites.');
        self::assertStringNotContainsString('<track', $bytes);
        self::assertStringNotContainsString('<thumb', $bytes);

        // The scan reads back what was written, so the file and the merge say the same.
        $block = $this->block();
        self::assertSame(['First Light', '2001-02-03', 2001, 'Recorded at night & at dawn.', ['Ambient', 'Drone']], [$block->title, $block->releaseDate, $block->year, $block->plot, $block->genres]);
        self::assertSame([['Lanternfish'], ['Northlight'], 'EP', self::ARTIST, self::GROUP, self::RELEASE], [
            $block->music?->artists, $block->music?->labels, $block->music?->albumType, $block->music?->artistId, $block->music?->releaseGroupId, $block->music?->releaseId,
        ]);
        self::assertSame(NfoPlanKind::Same, $this->planAlbum()->kind, 'A second run writes nothing.');
    }

    /** The reader gives several artists no ID, so the file names none. */
    public function testSeveralArtistsHaveNoId(): void
    {
        $this->lidarr(['artist_title' => 'Lanternfish / Kelp']);
        $this->write($this->planAlbum());

        $bytes = (string) file_get_contents($this->albumFile());
        self::assertSame(2, substr_count($bytes, '<albumArtistCredits>'));
        self::assertStringNotContainsString('musicBrainzArtistID', $bytes);
        self::assertStringNotContainsString('musicbrainzartistid', $bytes);
        self::assertSame(['Lanternfish', 'Kelp'], $this->block()->music?->artists);
    }

    /** The tags of an album's first disc name the disc, and the file names the album. */
    public function testATitleFromTheTagsOfADiscIsTheAlbums(): void
    {
        $this->exec("UPDATE media_titles SET title = 'Tides (Disc 1)' WHERE id = 3; UPDATE mediainfo_music_tags SET album = 'Tides (Disc 1)'");
        $this->write($this->planAlbum());
        self::assertSame('Tides', $this->block()->title);

        $this->lidarr(['title' => 'Live at CD 1 Club (Disc 2)']);
        $this->write($this->planAlbum());
        self::assertSame('Live at CD 1 Club (Disc 2)', $this->block()->title, 'A media manager\'s title is written as it is.');
    }

    /** An album with no artist, and none of an ID that is no single ID, gets the rest. */
    public function testAnAlbumWithNoArtistGetsAFileWithoutOne(): void
    {
        $this->exec("UPDATE media_titles SET artist = NULL WHERE id = 3; UPDATE mediainfo_music_tags SET musicbrainz_release_id = 'a / b'");
        $this->lidarr(['artist_title' => null, 'musicbrainz_artist_id' => null, 'musicbrainz_release_group_id' => 'not an id']);
        $this->write($this->planAlbum());

        $bytes = (string) file_get_contents($this->albumFile());
        self::assertStringContainsString('<title>First Light</title>', $bytes);
        self::assertStringNotContainsString('artist', strtolower(str_replace('First Light', '', $bytes)));
        self::assertStringNotContainsString('musicbrainz', $bytes);
    }

    /** @return iterable<string, array{list<array<string, string>>, bool}> */
    public static function folders(): iterable
    {
        yield 'one album' => [[['album' => 'First Light'], ['album' => 'first light']], true];
        yield 'discs of one album' => [[['album' => 'First Light (Disc 1)'], ['album' => 'First Light [CD 2]'], ['album' => 'First Light - Disc 3 of 3']], true];
        yield 'one release group of other names' => [[['album' => 'A', 'musicbrainz_release_group_id' => self::GROUP], ['album' => 'B', 'musicbrainz_release_group_id' => strtoupper(self::GROUP)]], true];
        yield 'tracks without tags' => [[[], []], true];
        yield 'two albums' => [[['album' => 'First Light'], ['album' => 'Second Light']], false];
        yield 'two release groups' => [[['album' => 'A', 'musicbrainz_release_group_id' => self::GROUP], ['album' => 'A', 'musicbrainz_release_group_id' => self::RELEASE]], false];
        yield 'a group and a track of another name' => [[['album' => 'A', 'musicbrainz_release_group_id' => self::GROUP], ['album' => 'B']], false];
    }

    /** @param list<array<string, string>> $tracks */
    #[DataProvider('folders')]
    public function testAFolderOfSeveralAlbumsHasNone(array $tracks, bool $one): void
    {
        $this->exec('DELETE FROM mediainfo_music_tags; DELETE FROM media_files WHERE media_item_id >= 80; DELETE FROM media_items WHERE id >= 80');
        foreach ($tracks as $index => $tags) {
            $this->track($index + 1, $tags);
        }
        $refusal = null;
        $target = self::value($this->targets()->album($this->album, $refusal));

        self::assertSame($one, $target instanceof NfoTarget);
        self::assertSame($one ? NfoVideoRefusal::NotCovered : NfoVideoRefusal::SeveralAlbums, $refusal);
    }

    public function testAFolderThatIsNoAlbumsHasNone(): void
    {
        $refusal = null;
        self::assertNull(self::value($this->targets()->album($this->show, $refusal)));
        self::assertSame(NfoVideoRefusal::NotCovered, $refusal);
        self::assertNull(self::value($this->targets()->album($this->album . '/CD1')), 'A disc folder is no album of its own.');
    }

    public function testAFileSomebodyElseWroteIsLeftAloneOrReplacedIntoTheTrash(): void
    {
        $this->lidarr();
        file_put_contents($this->albumFile(), "<album>\n  <title>Lidarr's</title>\n</album>\n");

        self::assertSame(NfoPlanKind::SomeoneElses, $this->planAlbum()->kind);
        $plan = $this->planAlbum(new NfoWriteOptions(replacesOthers: true));
        self::assertSame(NfoPlanKind::Replace, $plan->kind);
        $trashed = $this->write($plan);

        self::assertStringContainsString("Lidarr's", (string) file_get_contents($trashed));
        self::assertSame('First Light', $this->block()->title);
    }

    /** A server and a desktop on one share: the album file the other wrote is somebody else's, Rewrite Own Files Only included. */
    public function testAnAlbumFileAnotherInstallationWroteIsSomebodyElses(): void
    {
        $this->lidarr();
        $theirs = NfoMark::marked(NfoXml::DECLARATION, "<album>\n  <title>First Light</title>\n</album>\n", FixedInstallationId::OTHER);
        file_put_contents($this->albumFile(), $theirs);

        $plan = $this->planAlbum();
        self::assertSame([NfoPlanKind::SomeoneElses, true], [$plan->kind, $plan->byAnotherInstallation]);
        $own = $this->planAlbum(new NfoWriteOptions(ownOnly: true));
        self::assertSame([NfoPlanKind::NotOwn, true], [$own->kind, $own->byAnotherInstallation]);
        $this->write($plan);
        $this->write($own);
        self::assertSame($theirs, file_get_contents($this->albumFile()));
    }

    public function testALockedFileStays(): void
    {
        $this->lidarr();
        file_put_contents($this->albumFile(), "<album>\n  <title>Mine</title>\n  <lockdata>true</lockdata>\n</album>\n");

        self::assertSame(NfoPlanKind::Locked, $this->planAlbum(new NfoWriteOptions(replacesOthers: true))->kind);
    }

    /** Rule 1 of the loop: the written file comes last, and a value gives way once its source answers without it. */
    public function testTheWrittenFileComesLastAndLeavesWithItsSource(): void
    {
        $this->lidarr();
        $this->merged(3);
        $this->write($this->planAlbum());
        $this->merged(3);
        self::assertSame(['Northlight', 'Recorded at night & at dawn.', 'EP'], $this->details());

        // Lidarr holds a row and gives no label or plot now, so they go. The type is a kept field, which no merge empties.
        $this->exec('UPDATE mediamanager_titles SET studio = NULL, summary_id = NULL, album_type = NULL WHERE media_title_id = 3');
        $this->merged(3);
        self::assertSame([null, null, 'EP'], $this->details());
    }

    public function testWhatComesFromTheFileWhenLidarrHoldsNoRowAnyMore(): void
    {
        $this->lidarr();
        $this->merged(3);
        $this->write($this->planAlbum());
        $this->exec('DELETE FROM mediamanager_titles WHERE media_title_id = 3');

        $this->merged(3);

        self::assertSame(['Northlight', 'Recorded at night & at dawn.', 'EP'], $this->details(), 'Nothing answers, so nothing goes.');
        self::assertSame(['nfo_written', 'nfo_written'], [$this->sourceOf('studio'), $this->sourceOf('summary_id')]);
        $own = self::value($this->merge()->fromOwnFiles(3));
        self::assertContains('review', $own['title']);
        self::assertContains('label', $own['title']);
        self::assertNotContains('plot', $own['title']);
    }

    /** Rule 2: Jellyfin reads an album's file, and Plex and Emby read none, so only Jellyfin's row repeats it. */
    #[DataProvider('servers')]
    public function testOnlyAServerThatReadsAlbumFilesEchoesOne(string $service, int $connection, string $guid, int $echoes): void
    {
        $this->insert('mediaserver_libraries', ['connection_id' => $connection, 'service' => $service, 'remote_library_id' => 'lib', 'last_walked_at' => self::NOW, 'reads_nfo' => 1]);
        $this->insert('mediaserver_titles', ['id' => 9, 'media_title_id' => 3, 'connection_id' => $connection, 'service' => $service, 'remote_library_id' => 'lib', 'remote_id' => 'a', 'guid' => $guid, 'title' => 'Its Album']);
        $this->lidarr();
        $this->merged(3);
        $this->write($this->planAlbum());

        $this->merged(3);

        self::assertSame($echoes, RowCast::int($this->rows('SELECT EXISTS (SELECT 1 FROM mediaserver_title_nfo_echoes e WHERE e.server_row_id = mediaserver_titles.id) AS echoes_nfo FROM mediaserver_titles WHERE id = 9')[0]['echoes_nfo'] ?? null));
    }

    /** @return iterable<string, array{string, int, string, int}> */
    public static function servers(): iterable
    {
        yield 'Jellyfin' => ['jellyfin', 3, '', 1];
        yield 'Emby' => ['emby', 7, '', 0];
        yield 'Plex with a local GUID' => ['plex', 2, 'local://9', 0];
    }

    /** @return array{0: string|null, 1: string|null, 2: string|null} the album's label, plot, and type */
    private function details(): array
    {
        $row = $this->rows('SELECT d.studio, s.value AS plot, d.release_kind FROM media_title_details d LEFT JOIN shared_strings s ON s.id = d.summary_id WHERE d.media_title_id = 3')[0] ?? [];

        return [RowCast::nullableString($row['studio'] ?? null), RowCast::nullableString($row['plot'] ?? null), RowCast::nullableString($row['release_kind'] ?? null)];
    }

    private function sourceOf(string $field): string
    {
        return self::value($this->merge()->explain(3))?->source($field) ?? '';
    }

    /** @param array<string, string|null> $values Lidarr's values that differ from the album's own. */
    private function lidarr(array $values = []): void
    {
        $this->insert('mediamanager_titles', [
            'media_title_id' => 3, 'connection_id' => 6, 'service' => 'lidarr', 'title' => 'First Light', 'year' => 2001, 'release_date' => '2001-02-03T00:00:00Z',
            'genres_json' => '["Ambient","Drone"]', 'studio' => 'Northlight', 'album_type' => 'EP', 'artist_title' => 'Lanternfish',
            'musicbrainz_artist_id' => self::ARTIST, 'musicbrainz_release_group_id' => self::GROUP, 'summary_id' => $this->summary('Recorded at night & at dawn.'),
            ...$values,
        ]);
    }

    private function albumFile(): string
    {
        return NfoTargets::albumFile($this->album);
    }

    private function planAlbum(NfoWriteOptions $options = new NfoWriteOptions()): NfoPlan
    {
        $target = self::value($this->targets()->album($this->album));
        self::assertInstanceOf(NfoTarget::class, $target);

        return self::value($this->writer()->plan($target, $options));
    }

    private function block(): NfoBlock
    {
        $document = NfoParser::parse((string) file_get_contents($this->albumFile()));
        self::assertSame(NfoState::Read, $document->state);

        return $document->blocks[0];
    }
}
