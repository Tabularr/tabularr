<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeMap\FileNamedOtherwise;
use Tests\Support\EpisodeOrderDatabaseTest;

/**
 * The files an Episode Matching card warns of and Rename in Sonarr covers: the live files Sonarr
 * manages whose file name gives another episode title than Sonarr's title of the episode Sonarr
 * has the file on, by {@see \App\MetadataProvider\EpisodeMap\EpisodeTitleAgreement}. They are read
 * from the names alone, whatever the file's matches say, because Sonarr's placement is the check
 * and a name that disagrees with it is out of date.
 */
final class EpisodeMapNamedOtherwiseTest extends EpisodeOrderDatabaseTest
{
    /**
     * Found on 2026-12-12: a file whose title differs from Sonarr's counted only while one of its
     * matches waited for a person with Sonarr Differs, so a file with a sure match, a person's
     * answer, or no match at all was never offered Rename in Sonarr.
     */
    public function testAFileSonarrManagesCountsWhenItsTitleDiffersWhateverItsMatchesSay(): void
    {
        $this->named(102, 'Some Show - S01E02 - Bo Fight.mkv');

        self::assertSame([102], $this->files(), 'No match of the file was made yet.');
        foreach (['sure' => '["Name","Date"]', 'review' => '["Name","Sonarr Differs"]', 'person' => '[]'] as $state => $proofs) {
            $this->exec('DELETE FROM metadataprovider_entry_matches');
            $this->matched(1020, $state, $proofs);
            self::assertSame([102], $this->files(), 'The match is ' . $state . '.');
        }
        $this->exec("UPDATE metadataprovider_entry_matches SET provider_id = NULL, provider_ids_json = '[]'");
        self::assertSame([102], $this->files(), 'A person said the file holds no episode.');
        self::assertSame([['Some Show - S01E02 - Bo Fight.mkv', '/tv/Some Show/Some Show - S01E02 - Bo Fight.mkv']], array_map(
            static fn(FileNamedOtherwise $file): array => [$file->fileName, $file->path],
            self::assertSucceeded($this->repository()->namedOtherwiseFiles([1]))[1] ?? [],
        ));
    }

    /**
     * Letter case, punctuation, and spacing do not count, and neither does a title cut short, but
     * a word does. A placeholder title of Sonarr's, such as "Episode 2" or "TBA", counts nothing,
     * because Rename in Sonarr would write it over the file's real title (owner, 2026-12-12, "Skip
     * placeholders"), but a placeholder title of the file's counts against Sonarr's real one.
     */
    public function testOnlyTheWordsOfTheTitlesCount(): void
    {
        foreach ([
            'Some Show - S01E02 - TWO!.mkv'                => [],
            'Some Show - S01E02 - T.W.O.mkv'               => [],
            'Some Show - S01E02 - Tw....mkv'               => [],
            'Some Show - S01E02 - Tw.mkv'                  => [],
            'Some Show - S01E02.mkv'                       => [],
            'Some Show - S01E02 - Two Too.mkv'             => [102],
            'Some Show - S01E02 - [Bluray-1080p] - Bo.mkv' => [102],
            // Sonarr names the files of a daily series by their air dates.
            'Some Show (2020) - 2020-12-04 - [Bluray-1080p] - Two -GROUP.mkv'    => [],
            'Some Show (2020) - 2020-12-04 - [Bluray-1080p] - Bo Too -GROUP.mkv' => [102],
            'Some.Show.2020.12.04.1080p.WEB.h264-GROUP.mkv'                      => [],
        ] as $name => $expected) {
            $this->named(102, $name);
            self::assertSame($expected, $this->files(), $name);
        }
        $this->named(102, 'Some Show - S01E02 - TBA.mkv');
        self::assertSame([102], $this->files(), "The file's placeholder title disagrees with Sonarr's real one.");
        $this->named(102, 'Some Show - S01E02 - Two.mkv');
        foreach (['Episode 2', 'TBA', 'S01E02'] as $placeholder) {
            $this->exec("UPDATE mediamanager_entries SET title = '" . $placeholder . "' WHERE media_entry_id = 1020");
            self::assertSame([], $this->files(), "Sonarr's placeholder title " . $placeholder . ' counts nothing.');
        }
        $this->exec("UPDATE mediamanager_entries SET title = '' WHERE media_entry_id = 1020");
        self::assertSame([], $this->files(), 'Sonarr gives the episode no title to compare with.');
    }

    /**
     * A file whose name numbers another episode than the one Sonarr has it on, as a release's own name
     * where Sonarr imported the file onto another episode with Rename Episodes off, is named for another
     * episode whatever its title says, so the card offers Rename in Sonarr for it (567 1, lab guest 1243).
     */
    public function testAFileSonarrHasOnAnotherEpisodeThanItsNameNumbersCounts(): void
    {
        // Each Sonarr row keeps Sonarr's season and episode numbers, as the sync writes them.
        $this->exec('UPDATE mediamanager_entries SET volume_number = (SELECT mv.number FROM media_entries me JOIN media_volumes mv ON mv.id = me.media_volume_id WHERE me.id = mediamanager_entries.media_entry_id),
                                                    entry_number = (SELECT me.number FROM media_entries me WHERE me.id = mediamanager_entries.media_entry_id)');
        $this->named(102, 'Some Show - S01E02 - Two.mkv');
        $this->exec("UPDATE mediamanager_files SET remote_file_id = '5102' WHERE media_file_id = 102");
        self::assertSame([], $this->files(), 'The title agrees, and no Sonarr row names the record yet.');

        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 5102 WHERE media_entry_id = 2010');
        self::assertSame([102], $this->files(), 'Sonarr has the file on another episode than its name numbers.');

        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 5102 WHERE media_entry_id = 1020');
        self::assertSame([], $this->files(), 'A file Sonarr has on the episode its name numbers too, as a file of two episodes, is named rightly.');

        // Rename in Sonarr gives the file the name of Sonarr's episode, and the scan keeps its media item on the
        // episode of its old name, so the numbers in the new name are what agree with Sonarr (lab guest 1243).
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = NULL WHERE media_entry_id = 1020');
        $numbers = $this->main->getDb()->querySingle('SELECT mv.number || \'x\' || me.number FROM media_entries me JOIN media_volumes mv ON mv.id = me.media_volume_id WHERE me.id = 2010');
        [$season, $episode] = array_map(intval(...), explode('x', \App\Core\Utils\RowCast::string($numbers)));
        $title = \App\Core\Utils\RowCast::string($this->main->getDb()->querySingle('SELECT title FROM mediamanager_entries WHERE media_entry_id = 2010'));
        $this->named(102, sprintf('Some Show - S%02dE%02d - %s.mkv', $season, $episode, $title));
        self::assertSame([], $this->files(), 'The name now numbers and titles the episode Sonarr has the file on.');
    }

    /**
     * A name that numbers one episode Sonarr has the file on and one it does not is out of date too, as
     * S01E01E02 of a file Sonarr has on S01E02 and S02E01, while a name that numbers only the first of
     * the file's episodes, as S01E02-03 does, says nothing wrong.
     */
    public function testANameThatNumbersAnEpisodeSonarrDoesNotHaveTheFileOnCounts(): void
    {
        $this->named(102, 'Some Show - S01E01E02.mkv');
        $this->exec("UPDATE mediamanager_files SET remote_file_id = '5102' WHERE media_file_id = 102");
        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 5102 WHERE media_entry_id IN (1020, 2010)');
        self::assertSame([102], $this->files());

        $this->named(102, 'Some Show - S01E02.mkv');
        self::assertSame([], $this->files());
    }

    /** A file Sonarr does not manage keeps its own name as its evidence, and a file no longer on disk is none. */
    public function testAFileSonarrDoesNotManageOrThatIsGoneIsNotCounted(): void
    {
        $this->named(102, 'Some Show - S01E02 - Bo Fight.mkv');
        $this->exec('DELETE FROM mediamanager_files');
        self::assertSame([], $this->files(), 'Sonarr has the episode, but not this file.');

        $this->named(102, 'Some Show - S01E02 - Bo Fight.mkv');
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "'");
        self::assertSame([], $this->files(), 'The file is gone.');
    }

    /** A file of two episodes is compared with Sonarr's titles of both, joined as Sonarr joins them. */
    public function testAFileOfTwoEpisodesIsComparedWithBothOfSonarrsTitles(): void
    {
        foreach ([3010 => 'Gold', 3011 => 'Silver'] as $entryId => $title) {
            $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, remote_id, title, created_at, updated_at) VALUES ({$entryId}, 2, 'sonarr', '{$entryId}', '{$title}', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->named(301, 'Some Show - S03E01-E02 - Gold + Silver.mkv');
        self::assertSame([], $this->files());
        $this->named(301, 'Some Show - S03E01-E02 - Silver + Gold.mkv');
        self::assertSame([301], $this->files());
    }

    /**
     * Reorder Files lists every video file of a series Sonarr manages, also a part 2 Sonarr never
     * imported, which it marks as one Sonarr does not list, on the episode Tabularr has it on, and
     * leaves a subtitle out.
     */
    public function testThePlacementListsAVideoSonarrDoesNotManageAndNoSidecar(): void
    {
        $this->named(102, 'Some Show - S01E02 - Two - part1.mkv');
        // The stored columns alone, because a generated one takes no value.
        $columns = implode(', ', array_map(\App\Core\Utils\Cast::toString(...), array_column($this->rows("SELECT name FROM pragma_table_xinfo('media_files') WHERE hidden = 0"), 'name')));
        foreach ([103 => ['Some Show - S01E02 - Two - part2.mkv', 'mkv'], 104 => ['Some Show - S01E02 - Two - part1.en.srt', 'srt']] as $id => [$name, $extension]) {
            $this->exec("CREATE TEMP TABLE copied AS SELECT {$columns} FROM media_files WHERE id = 102");
            $this->exec("UPDATE copied SET id = {$id}, filename = '{$name}', file_path = '/tv/Some Show/{$name}', file_extension = '{$extension}'");
            $this->exec("INSERT INTO media_files ({$columns}) SELECT {$columns} FROM copied");
            $this->exec('DROP TABLE copied');
        }

        $files = self::assertSucceeded($this->repository()->sonarrPlacement(1))['files'];
        $byId = array_column($files, null, 'fileId');

        self::assertArrayNotHasKey(104, $byId, 'a subtitle is no file to reorder');
        self::assertSame([true, false], [$byId[102]['listed'] ?? null, $byId[103]['listed'] ?? null]);
        self::assertSame($byId[102]['episodeIds'] ?? null, $byId[103]['episodeIds'] ?? null, 'part 2 is on the episode Tabularr has it on');
    }

    /**
     * Reorder Files starts each file on the episode Sonarr has it on, which Sonarr's own row names, also
     * where Sonarr kept a file name that numbers another episode, as it does after a reorder while its
     * Rename Episodes is unchecked.
     */
    public function testReorderFilesStartsAFileOnTheEpisodeWhoseSonarrRowNamesItsRecord(): void
    {
        $this->named(102, 'Some Show - S01E02.mkv');
        $this->exec("UPDATE mediamanager_files SET remote_file_id = '5102' WHERE media_file_id = 102");
        self::assertSame([102], array_column(self::assertSucceeded($this->repository()->sonarrPlacement(1))['files'], 'episodeIds', 'fileId')[102] ?? null, 'No Sonarr row names the record yet.');

        $this->exec('UPDATE mediamanager_entries SET remote_file_id = 5102 WHERE media_entry_id IN (2010, 2020)');
        self::assertSame([201, 202], array_column(self::assertSucceeded($this->repository()->sonarrPlacement(1))['files'], 'episodeIds', 'fileId')[102] ?? null);
    }

    /** Names the file as given and has Sonarr manage it, as a sync from Sonarr records it. */
    private function named(int $fileId, string $name): void
    {
        $this->exec("UPDATE media_files SET filename = '{$name}', file_path = '/tv/Some Show/{$name}' WHERE id = {$fileId}");
        $this->exec("INSERT OR IGNORE INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$fileId}, 2, 'sonarr', 'f{$fileId}', '" . self::NOW . "', '" . self::NOW . "')");
    }

    /** @return list<int> The files of the series the card counts. */
    private function files(): array
    {
        return array_map(static fn(FileNamedOtherwise $file): int => $file->fileId, self::assertSucceeded($this->repository()->namedOtherwiseFiles([1]))[1] ?? []);
    }

    private function matched(int $entryId, string $state, string $proofs): void
    {
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, proofs_json, joined, created_at, updated_at)
            VALUES ({$entryId}, 'themoviedb', '{$state}', 'T10', '[\"T10\"]', '{$proofs}', 1, '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function repository(): EpisodeMapRepository
    {
        return new EpisodeMapRepository($this->main, $this->logger, $this->factory);
    }
}
