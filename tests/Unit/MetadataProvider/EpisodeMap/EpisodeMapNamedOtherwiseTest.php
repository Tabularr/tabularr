<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeMap\FileNamedOtherwise;
use Tests\Support\EpisodeOrderDatabaseTest;

/**
 * The count an Episode Matching card warns of, the live files of
 * a series named for another episode than the one Sonarr has them under, whose match waits for a
 * person with Sonarr Differs. A file counts once however many providers' matches say so, and a
 * file a person decided, or one whose name agrees with Sonarr's while only Sonarr's date is off,
 * which is sure, is not counted.
 */
final class EpisodeMapNamedOtherwiseTest extends EpisodeOrderDatabaseTest
{
    public function testAFileNamedForAnotherEpisodeThanSonarrsCountsOnceUntilAPersonDecides(): void
    {
        $this->matched(1020, 'themoviedb', 'review', '["Name","Sonarr Differs"]');
        $this->matched(1020, 'thetvdb', 'review', '["Name","Sonarr Differs"]');

        self::assertSame([1 => 1], self::assertSucceeded($this->repository()->namedOtherwise([1])));
    }

    public function testADecidedOrSureFileIsNotCounted(): void
    {
        $this->matched(1020, 'themoviedb', 'person', '["Name","Sonarr Differs"]');
        $this->matched(1020, 'thetvdb', 'sure', '["Name","Date","Sonarr Differs"]');

        self::assertSame([], self::assertSucceeded($this->repository()->namedOtherwise([1])));
    }

    public function testAFileNoLongerOnDiskIsNotCounted(): void
    {
        $this->matched(1020, 'themoviedb', 'review', '["Name","Sonarr Differs"]');
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "'");

        self::assertSame([], self::assertSucceeded($this->repository()->namedOtherwise([1])));
    }

    /**
     * Rename in Sonarr covers a file no person decided, one a person decided holds Sonarr's episode,
     * and one a person decided holds another episode, which carries that episode's name, so the
     * dialog renames it only once Sonarr has it there. A file whose name is Sonarr's, and one a
     * person decided holds no episode, are none of them.
     */
    public function testRenameInSonarrCoversTheFilesNamedOtherwiseWhateverAPersonDecided(): void
    {
        $this->exec("UPDATE media_files SET filename = 'Some Show - S01E02 - Bo Fight.mkv' WHERE id = 102");
        $this->exec("INSERT OR IGNORE INTO connections (id, config_key, name, type) VALUES (3, 'themoviedb-1', 'TMDB', 'themoviedb')");
        $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', 1, 2, 'T2', 'Two', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "'),
                   (1, 3, 'themoviedb', 1, 10, 'T10', 'Bo Fight', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $files = fn(): array => array_map(static fn(FileNamedOtherwise $file): array => [$file->fileId, $file->fileName, $file->chosen], self::assertSucceeded($this->repository()->namedOtherwiseFiles([1]))[1] ?? []);

        $this->matched(1020, 'themoviedb', 'review', '["Name","Sonarr Differs"]');
        self::assertSame([[102, 'Some Show - S01E02 - Bo Fight.mkv', '']], $files(), 'No person decided it.');

        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'person', provider_id = 'T2', provider_ids_json = '[\"T2\"]', proofs_json = NULL");
        self::assertSame([[102, 'Some Show - S01E02 - Bo Fight.mkv', '']], $files(), "A person decided it holds Sonarr's episode.");

        $this->exec("UPDATE metadataprovider_entry_matches SET provider_id = 'T10', provider_ids_json = '[\"T10\"]'");
        self::assertSame([[102, 'Some Show - S01E02 - Bo Fight.mkv', 'Bo Fight']], $files(), 'A person decided it holds the episode its name gives.');

        $this->exec("UPDATE metadataprovider_entry_matches SET provider_id = NULL, provider_ids_json = '[]'");
        self::assertSame([], $files(), 'A person decided it holds no episode.');

        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'review', provider_id = 'T10', provider_ids_json = '[\"T10\"]', proofs_json = '[\"Name\",\"Sonarr Differs\"]'");
        $this->exec("UPDATE media_files SET filename = 'Some Show - S01E02 - Two.mkv' WHERE id = 102");
        self::assertSame([], $files(), "The file's name is Sonarr's.");
    }

    private function matched(int $entryId, string $service, string $state, string $proofs): void
    {
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, proofs_json, joined, created_at, updated_at)
            VALUES ({$entryId}, '{$service}', '{$state}', 'T10', '[\"T10\"]', '{$proofs}', 1, '" . self::NOW . "', '" . self::NOW . "')");
    }

    private function repository(): EpisodeMapRepository
    {
        return new EpisodeMapRepository($this->main, $this->logger, $this->factory);
    }
}
