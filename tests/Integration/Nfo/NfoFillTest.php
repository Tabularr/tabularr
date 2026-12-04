<?php

declare(strict_types=1);

namespace Tests\Integration\Nfo;

use App\Library\Merge\MergeExplanation;
use App\Nfo\Source\NfoOwnRow;
use App\Nfo\Writing\NfoFillRefusal;
use App\Nfo\Writing\NfoPlanKind;
use App\Nfo\Writing\NfoWriteOptions;
use Tests\Support\NfoWriterDatabaseTest;

/**
 * Fill Missing Tags: somebody else's file keeps every byte and gains the tags it lacks, and a tag Tabularr
 * filled counts as a written file's does. See docs/NFO_FILES.md "Fill Missing Tags".
 */
final class NfoFillTest extends NfoWriterDatabaseTest
{
    private const string THEIRS = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\r\n<!-- theirs -->\r\n<tvshow>\r\n  <title>Theirs</title>\r\n  <custom>kept</custom>\r\n</tvshow>\r\nhttps://www.thetvdb.com/?tab=series&id=78874";

    private const string NFO_SHOW = 'tv.plex.agents.nfo.series://show/tvdb_78874';

    private static function fills(): NfoWriteOptions
    {
        return new NfoWriteOptions(fillsOthers: true, expiring: ['themoviedb', 'thetvdb']);
    }

    private function plex(): void
    {
        $this->insert('mediaserver_titles', ['id' => 5, 'media_title_id' => 1, 'connection_id' => 2, 'service' => 'plex', 'remote_library_id' => '1', 'remote_id' => 'p', 'guid' => 'plex://show/1', 'title' => 'Plex Firefly', 'tagline' => 'Out here.', 'studio' => 'FOX']);
    }

    /** @return array{mixed, mixed} */
    private function titleAndTagline(): array
    {
        $row = $this->rows('SELECT mt.title, d.tagline FROM media_titles mt LEFT JOIN media_title_details d ON d.media_title_id = mt.id WHERE mt.id = 1')[0];

        return [$row['title'], $row['tagline']];
    }

    private function explained(): MergeExplanation
    {
        $explained = self::value($this->merge()->explain(1));
        self::assertInstanceOf(MergeExplanation::class, $explained);

        return $explained;
    }

    public function testEveryByteStaysAndTheMissingTagsAreAddedAfterACopyInTheTrash(): void
    {
        $this->plex();
        file_put_contents($this->seriesFile(), self::THEIRS);

        self::assertSame(NfoPlanKind::SomeoneElses, $this->planSeries()->kind, 'Leave Alone stays the default.');
        $plan = $this->planSeries(self::fills());
        self::assertSame(NfoPlanKind::Fill, $plan->kind);
        self::assertSame(['added' => ['tagline', 'studio'], 'changed' => [], 'removed' => [], 'kept' => []], $plan->differences());
        $this->write($plan);

        $added = "  <tagline>Out here.</tagline>\r\n  <studio>FOX</studio>\r\n";
        self::assertSame(self::THEIRS, str_replace($added, '', (string) file_get_contents($this->seriesFile())));
        self::assertSame([self::THEIRS], array_map(file_get_contents(...), glob($this->trash . '/*') ?: []), 'The old file is in the trash byte for byte.');
        $row = $this->rows('SELECT written_hash, filled_json FROM nfo_files')[0];
        self::assertNull($row['written_hash'], 'The file stays somebody else\'s.');
        self::assertSame(['tagline' => 'plex', 'studio' => 'plex'], array_map(static fn(array $r): string => $r['source'], self::titleFills($row['filled_json'])));

        self::assertSame(NfoPlanKind::Full, $this->planSeries(self::fills())->kind, 'A second run adds nothing.');
    }

    /** Plex reads the file back. Its copy of a filled tag gives nothing, and the tag itself counts last. */
    public function testAFilledTagCountsLastAndNeverThroughAServerThatRepeatsIt(): void
    {
        $this->plex();
        file_put_contents($this->seriesFile(), self::THEIRS);
        $this->write($this->planSeries(self::fills()));
        $this->exec("UPDATE mediaserver_titles SET guid = '" . self::NFO_SHOW . "', title = 'Theirs'");
        $this->merged();

        self::assertSame(['Theirs', 'Out here.'], $this->titleAndTagline());
        self::assertSame(['plex', NfoOwnRow::SOURCE], [$this->explained()->source('title'), $this->explained()->source('tagline')], 'Plex\'s title is the file\'s own, and its tagline repeats the filled one.');

        // A source that answers takes its place, in the table and in the file, and the rest of the file stays.
        $this->sonarr();
        $this->exec("UPDATE mediamanager_titles SET studio = 'Universal'");
        $this->merged();
        $plan = $this->planSeries(self::fills());
        self::assertSame(['studio'], $plan->differences()['changed']);
        array_map(unlink(...), glob($this->trash . '/*') ?: []);
        $this->write($plan);
        self::assertStringContainsString("  <studio>Universal</studio>\r\n", (string) file_get_contents($this->seriesFile()));
        self::assertStringContainsString('<custom>kept</custom>', (string) file_get_contents($this->seriesFile()));
        array_map(unlink(...), glob($this->trash . '/*') ?: []);

        // It answers and has none, so the tag goes.
        $this->exec('UPDATE mediamanager_titles SET studio = NULL');
        $plan = $this->planSeries(self::fills());
        self::assertContains('studio', $plan->differences()['removed']);
        $this->write($plan);
        self::assertStringNotContainsString('<studio>', (string) file_get_contents($this->seriesFile()));

        // Jellyfin and Emby keep a value whose tag left the file, so the server's copy gives nothing still.
        $this->exec("UPDATE mediaserver_titles SET studio = 'Universal'");
        $this->merged();
        self::assertNull($this->rows('SELECT studio FROM media_title_details WHERE media_title_id = 1')[0]['studio']);
        self::assertNotContains('studio', $this->planSeries(self::fills())->differences()['added'], 'And no run writes it back.');
    }

    /** With Read NFO Files on, the file's own tags are a source, and a filled one is not. */
    public function testAFilledTagIsNoNfoSource(): void
    {
        $this->readsNfo = true;
        $this->plex();
        file_put_contents($this->seriesFile(), self::THEIRS);
        $this->write($this->planSeries(self::fills()));
        $this->exec('UPDATE nfo_titles SET is_winner = 1');
        $this->exec('DELETE FROM mediaserver_titles');
        $this->merged();

        self::assertSame(['Theirs', 'Out here.'], $this->titleAndTagline());
        self::assertSame(['nfo', NfoOwnRow::SOURCE], [$this->explained()->source('title'), $this->explained()->source('tagline')]);
    }

    public function testAFilledTagSomebodyEditsIsTheirs(): void
    {
        $this->plex();
        file_put_contents($this->seriesFile(), self::THEIRS);
        $this->write($this->planSeries(self::fills()));
        $edited = str_replace('Out here.', 'My line.', (string) file_get_contents($this->seriesFile()));
        file_put_contents($this->seriesFile(), $edited);
        $this->exec("UPDATE mediaserver_titles SET tagline = 'Another Plex line.'");

        $plan = $this->planSeries(self::fills());
        self::assertSame(NfoPlanKind::Full, $plan->kind, 'Their tagline stays, and is not filled again.');
        $this->write($plan);
        self::assertSame($edited, file_get_contents($this->seriesFile()));
        self::assertSame(['studio'], array_keys(self::titleFills($this->rows('SELECT filled_json FROM nfo_files')[0]['filled_json'])));
    }

    public function testAProviderLeftOutTakesItsFilledTagsAlong(): void
    {
        $this->insert('metadataprovider_titles', ['id' => 7, 'media_title_id' => 1, 'connection_id' => 4, 'service' => 'themoviedb', 'provider_id' => '1437', 'match_kind' => 'source_id', 'tagline' => 'TMDB line.']);
        file_put_contents($this->seriesFile(), self::THEIRS);
        $this->write($this->planSeries(self::fills()));
        self::assertStringContainsString('TMDB line.', (string) file_get_contents($this->seriesFile()));

        array_map(unlink(...), glob($this->trash . '/*') ?: []);
        $plan = $this->planSeries(new NfoWriteOptions(without: ['themoviedb'], fillsOthers: true));
        self::assertSame(['tagline'], $plan->differences()['removed']);
        $this->write($plan);
        $file = (string) file_get_contents($this->seriesFile());
        self::assertStringNotContainsString('TMDB line.', $file);
        self::assertSame(self::THEIRS, str_replace("  <year>2002</year>\r\n", '', $file), 'The year of the folder\'s name stays.');
    }

    /** Rewrite Own Files Only keeps the filled tags current, and adds none. */
    public function testRewriteOwnFilesOnlyKeepsFilledTagsCurrent(): void
    {
        $this->plex();
        file_put_contents($this->seriesFile(), self::THEIRS);
        $ownOnly = new NfoWriteOptions(ownOnly: true, expiring: ['themoviedb', 'thetvdb']);
        self::assertSame(NfoPlanKind::NotOwn, $this->planSeries($ownOnly)->kind, 'Nothing of it is Tabularr\'s yet.');

        $this->write($this->planSeries(self::fills()));
        array_map(unlink(...), glob($this->trash . '/*') ?: []);
        $this->exec("UPDATE mediaserver_titles SET studio = 'Universal', original_title = 'Firefly Original'");
        $plan = $this->planSeries($ownOnly);
        self::assertSame(NfoPlanKind::Fill, $plan->kind);
        self::assertSame(['added' => [], 'changed' => ['studio'], 'removed' => [], 'kept' => []], $plan->differences(), 'The original title it lacks waits for a run that fills.');
    }

    /**
     * A file Replace wrote in place of a filled one holds no filled tag. Once somebody edits it, it is theirs
     * whole, and Rewrite Own Files Only leaves it alone.
     */
    public function testAFileWrittenInPlaceOfAFilledOneHoldsNoFilledTag(): void
    {
        $this->plex();
        file_put_contents($this->seriesFile(), self::THEIRS);
        $this->write($this->planSeries(self::fills()));
        $replace = $this->planSeries(new NfoWriteOptions(replacesOthers: true, expiring: ['themoviedb', 'thetvdb']));
        self::assertSame(NfoPlanKind::Replace, $replace->kind);
        array_map(unlink(...), glob($this->trash . '/*') ?: []);
        $this->write($replace);
        self::assertNull($this->rows('SELECT filled_json FROM nfo_files')[0]['filled_json'], 'The tags it filled left with the file.');

        file_put_contents($this->seriesFile(), str_replace('</tvshow>', "  <custom>mine</custom>\n</tvshow>", (string) file_get_contents($this->seriesFile())));
        $this->exec("UPDATE mediaserver_titles SET studio = 'Universal'");
        self::assertSame(NfoPlanKind::NotOwn, $this->planSeries(new NfoWriteOptions(ownOnly: true, expiring: ['themoviedb', 'thetvdb']))->kind);
    }

    public function testAFileThatCannotBeReadWholeOrIsLockedStays(): void
    {
        $this->plex();
        file_put_contents($this->seriesFile(), '<tvshow><title>Theirs</title>');
        $plan = $this->planSeries(self::fills());
        self::assertSame([NfoPlanKind::Unfillable, NfoFillRefusal::NotWhole], [$plan->kind, $plan->refusal]);

        file_put_contents($this->seriesFile(), '<tvshow><title>Theirs</title><lockdata>true</lockdata></tvshow>');
        self::assertSame(NfoPlanKind::Locked, $this->planSeries(self::fills())->kind);
    }

    public function testEachEpisodeOfASharedFileGetsItsOwnTags(): void
    {
        $this->sonarr();
        $theirs = "<episodedetails>\n  <season>1</season>\n  <episode>1</episode>\n</episodedetails>\n";
        file_put_contents($this->episodeFile(), $theirs);

        $plan = $this->planEpisode(1, self::fills());
        self::assertSame(NfoPlanKind::Fill, $plan->kind);
        $this->write($plan);
        $file = (string) file_get_contents($this->episodeFile());
        self::assertStringContainsString("  <title>Serenity</title>\n", $file);
        self::assertStringNotContainsString('uniqueid', $file, 'A fill writes no id.');
        self::assertStringStartsWith("<episodedetails>\n  <season>1</season>\n  <episode>1</episode>\n", $file);
    }

    /**
     * A rename moves a video and its NFO file together, as Rename Files and Sonarr do. The next run finds
     * what it filled by the file's bytes, where no scan read the file at its new name.
     */
    public function testAFilledFileThatMovedWithItsVideoKeepsItsFilledTags(): void
    {
        $this->sonarr();
        file_put_contents($this->episodeFile(), "<episodedetails>\n  <season>1</season>\n  <episode>1</episode>\n</episodedetails>\n");
        $this->write($this->planEpisode(1, self::fills()));
        $before = $this->rows('SELECT filled_json FROM nfo_files')[0]['filled_json'];
        self::assertIsString($before);

        $video = substr($this->episodeFile(), 0, -4) . '.mkv';
        $renamed = $this->show . '/Season 01/Firefly - 1x01.mkv';
        rename($video, $renamed);
        rename($this->episodeFile(), substr($renamed, 0, -4) . '.nfo');
        $this->exec("UPDATE media_files SET file_path = '" . $renamed . "', filename = 'Firefly - 1x01.mkv' WHERE file_path = '" . $video . "'");
        $this->exec("UPDATE nfo_files SET deleted_at = '" . self::NOW . "'");

        $plan = $this->planVideo($renamed, self::fills());
        self::assertSame(NfoPlanKind::Full, $plan->kind);
        $this->write($plan);
        self::assertSame($before, $this->rows('SELECT filled_json FROM nfo_files WHERE deleted_at IS NULL')[0]['filled_json'] ?? null, 'Its filled tags stay Tabularr\'s.');
    }

    /** @return array<string, array{source: string, text: string}> */
    private static function titleFills(mixed $json): array
    {
        $filled = json_decode(is_string($json) ? $json : '', true);
        self::assertIsArray($filled);
        $title = $filled[''] ?? null;
        self::assertIsArray($title);
        $fills = [];
        foreach ($title as $tag => $fill) {
            self::assertIsArray($fill);
            self::assertIsString($fill['source'] ?? null);
            self::assertIsString($fill['text'] ?? null);
            $fills[(string) $tag] = ['source' => $fill['source'], 'text' => $fill['text']];
        }
        return $fills;
    }
}
