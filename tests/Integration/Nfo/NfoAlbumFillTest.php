<?php

declare(strict_types=1);

namespace Tests\Integration\Nfo;

use App\Core\Utils\RowCast;
use App\Nfo\Source\NfoOwnRow;
use App\Nfo\Writing\NfoPlan;
use App\Nfo\Writing\NfoPlanKind;
use App\Nfo\Writing\NfoTarget;
use App\Nfo\Writing\NfoTargets;
use App\Nfo\Writing\NfoWriteOptions;
use Tests\Support\NfoWriterDatabaseTest;

/**
 * Fill Missing Tags on an album's file of somebody else's: the file keeps every byte and gains the tags it
 * lacks, and a filled tag counts as one of a movie's does. Jellyfin reads the file, so its album row repeats
 * a filled tag, and Emby reads none, so its row still counts. The album is title 3, with Lidarr as
 * connection 6. See docs/NFO_FILES.md "Fill Missing Tags".
 */
final class NfoAlbumFillTest extends NfoWriterDatabaseTest
{
    private const string THEIRS = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\r\n<!-- theirs -->\r\n<album>\r\n  <title>First Light</title>\r\n  <custom>kept</custom>\r\n</album>\r\n";

    private const string ARTIST = '11111111-1111-4111-8111-111111111111';

    private const string GROUP = '22222222-2222-4222-8222-222222222222';

    protected function setUp(): void
    {
        parent::setUp();
        $this->album();
    }

    private static function fills(): NfoWriteOptions
    {
        return new NfoWriteOptions(fillsOthers: true);
    }

    public function testEveryByteStaysAndTheMissingTagsAreAddedWithNoIdOrArtist(): void
    {
        $this->lidarr();
        $this->merged(3);
        file_put_contents($this->albumFile(), self::THEIRS);

        $plan = $this->planAlbum(self::fills());
        self::assertSame(NfoPlanKind::Fill, $plan->kind);
        self::assertSame(['genre', 'type', 'review', 'releasedate', 'year', 'label', 'studio'], $plan->differences()['added']);
        $this->write($plan);

        $bytes = (string) file_get_contents($this->albumFile());
        $added = "  <genre>Ambient</genre>\r\n  <genre>Drone</genre>\r\n  <type>EP</type>\r\n  <review>Recorded at night &amp; at dawn.</review>\r\n"
            . "  <releasedate>2001-02-03</releasedate>\r\n  <year>2001</year>\r\n  <label>Northlight</label>\r\n  <studio>Northlight</studio>\r\n";
        self::assertSame(self::THEIRS, str_replace($added, '', $bytes));
        foreach (['albumArtistCredits', 'musicbrainz', self::ARTIST, self::GROUP] as $kept) {
            self::assertStringNotContainsString($kept, $bytes, 'A fill writes no ID and no artist.');
        }
        $row = $this->rows('SELECT written_hash, filled_json FROM nfo_files')[0];
        self::assertNull($row['written_hash'], 'The file stays somebody else\'s.');
        self::assertSame(['genre', 'type', 'review', 'releasedate', 'year', 'label', 'studio'], array_keys(self::titleFills($row['filled_json'])));

        self::assertSame(NfoPlanKind::Full, $this->planAlbum(self::fills())->kind, 'A second run adds nothing.');
    }

    /** `label` and `studio` hold one value, and so do `review` and `plot`, so a file with one of a pair gets neither. */
    public function testATagOfAPairTheFileHoldsKeepsTheOtherOut(): void
    {
        $this->lidarr();
        $this->merged(3);
        file_put_contents($this->albumFile(), "<album>\n  <title>First Light</title>\n  <label>Their Label</label>\n  <plot>Their words.</plot>\n</album>\n");

        $added = $this->planAlbum(self::fills())->differences()['added'];

        self::assertSame(['genre', 'type', 'releasedate', 'year'], $added);
    }

    /**
     * Jellyfin reads the file back. Its copy of a filled tag gives nothing, so the tag leaves with its source and
     * stays out. Emby reads no album's file, so its own value still counts.
     */
    public function testAFilledTagCountsLastAndNeverThroughJellyfin(): void
    {
        $this->server('jellyfin', 3, 9);
        $this->lidarr();
        $this->merged(3);
        file_put_contents($this->albumFile(), self::THEIRS);
        $this->write($this->planAlbum(self::fills()));
        $this->exec("UPDATE mediaserver_titles SET studio = 'Northlight' WHERE id = 9");
        $this->merged(3);
        self::assertSame('Northlight', $this->studio());

        // Lidarr answers and holds no label, so the filled tags go from the table and from the file.
        $this->exec('UPDATE mediamanager_titles SET studio = NULL WHERE media_title_id = 3');
        $this->merged(3);
        self::assertNull($this->studio(), 'Jellyfin\'s copy of the filled label gives nothing.');
        $plan = $this->planAlbum(self::fills());
        self::assertSame(['label', 'studio'], array_values(array_intersect(['label', 'studio'], $plan->differences()['removed'])));
        array_map(unlink(...), glob($this->trash . '/*') ?: []);
        $this->write($plan);
        self::assertStringNotContainsString('Northlight', (string) file_get_contents($this->albumFile()));

        // Jellyfin keeps a value whose tag left the file, so its copy gives nothing still, and no run writes it back.
        $this->merged(3);
        self::assertNull($this->studio());
        self::assertSame([], array_intersect(['label', 'studio'], $this->planAlbum(self::fills())->differences()['added']));

        // Emby reads no album's file, so the value on its row is Emby's own.
        $this->server('emby', 7, 10);
        $this->exec("UPDATE mediaserver_titles SET studio = 'Emby Records' WHERE id = 10");
        $this->merged(3);
        self::assertSame('Emby Records', $this->studio());
    }

    /** With Read NFO Files on, the file's own tags are a source, and a filled one comes last. */
    public function testAFilledTagIsNoNfoSource(): void
    {
        $this->readsNfo = true;
        $this->lidarr();
        $this->merged(3);
        file_put_contents($this->albumFile(), self::THEIRS);
        $this->write($this->planAlbum(self::fills()));
        $this->exec('UPDATE nfo_titles SET is_winner = 1');
        $this->exec('DELETE FROM mediamanager_titles');
        $this->merged(3);

        $explained = self::value($this->merge()->explain(3));
        self::assertSame(['nfo', NfoOwnRow::SOURCE], [$explained?->source('title'), $explained?->source('studio')]);
        self::assertSame('Northlight', $this->studio());
    }

    private function server(string $service, int $connection, int $id): void
    {
        $this->insert('mediaserver_libraries', ['connection_id' => $connection, 'service' => $service, 'remote_library_id' => 'lib', 'last_walked_at' => self::NOW, 'reads_nfo' => 1]);
        $this->insert('mediaserver_titles', ['id' => $id, 'media_title_id' => 3, 'connection_id' => $connection, 'service' => $service, 'remote_library_id' => 'lib', 'remote_id' => 'a' . $id, 'guid' => '', 'title' => 'First Light']);
    }

    private function studio(): ?string
    {
        return RowCast::nullableString($this->rows('SELECT studio FROM media_title_details WHERE media_title_id = 3')[0]['studio'] ?? null);
    }

    private function lidarr(): void
    {
        $this->insert('mediamanager_titles', [
            'media_title_id' => 3, 'connection_id' => 6, 'service' => 'lidarr', 'title' => 'First Light', 'year' => 2001, 'release_date' => '2001-02-03T00:00:00Z',
            'genres_json' => '["Ambient","Drone"]', 'studio' => 'Northlight', 'album_type' => 'EP', 'artist_title' => 'Lanternfish',
            'musicbrainz_artist_id' => self::ARTIST, 'musicbrainz_release_group_id' => self::GROUP, 'summary_id' => $this->summary('Recorded at night & at dawn.'),
        ]);
    }

    private function albumFile(): string
    {
        return NfoTargets::albumFile($this->album);
    }

    private function planAlbum(NfoWriteOptions $options): NfoPlan
    {
        $target = self::value($this->targets()->album($this->album));
        self::assertInstanceOf(NfoTarget::class, $target);

        return self::value($this->writer()->plan($target, $options));
    }

    /** @return array<string, array<string, mixed>> each filled tag of the title's block */
    private static function titleFills(mixed $json): array
    {
        $filled = json_decode(is_string($json) ? $json : '', true);
        self::assertIsArray($filled);
        $title = $filled[''] ?? null;
        self::assertIsArray($title);
        /** @var array<string, array<string, mixed>> $title */
        return $title;
    }
}
