<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Plexmatch;

use App\MediaServer\Plexmatch\PlexmatchNoLine;
use App\MediaServer\Plexmatch\PlexmatchNoLineRepository;
use Tests\Support\PlexmatchDatabaseTest;

/**
 * A run of Write .plexmatch Files that found no line for a series is remembered for each Plex
 * connection that holds the series, until a sync of that connection changes what Plex shows of the
 * series, or the episode a file holds changes, or a later run decides otherwise.
 */
final class PlexmatchNoLineRepositoryTest extends PlexmatchDatabaseTest
{
    private PlexmatchNoLineRepository $noLines;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([101, 102, 201, 202] as $entry) {
            $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_id, volume_number, entry_number, created_at, updated_at) VALUES ({$entry}, 2, 'plex', 'e{$entry}', 1, " . ($entry % 100) . ", '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->noLines = $this->noLines();
    }

    public function testARunWithoutALineIsRememberedForEachPlexConnectionOfTheSeries(): void
    {
        self::assertSame([], $this->current());

        self::assertTrue($this->noLines->remember(1, ['plex-1'], PlexmatchNoLine::TakenShownRight, 'TMDB Aired')->isSuccess());

        self::assertSame([1 => [PlexmatchNoLine::TakenShownRight, 'TMDB Aired']], $this->current());
        self::assertSame([[1, 2]], array_map(static fn(array $row): array => [$row['media_title_id'], $row['connection_id']], $this->rows('SELECT media_title_id, connection_id FROM runtime.mediaserver_plexmatch_no_lines')));
    }

    public function testASyncThatChangesWhatPlexShowsOfTheSeriesClearsIt(): void
    {
        self::assertTrue($this->noLines->remember(1, ['plex-1'], PlexmatchNoLine::TakenShownRight, 'TMDB Aired')->isSuccess());
        $this->exec("UPDATE mediaserver_entries SET shown_episode = 'another' WHERE media_entry_id = 201");

        self::assertSame([], $this->current(), 'Plex now shows a file otherwise, so a run may find a line.');
    }

    public function testASyncThatChangesNothingOfTheSeriesKeepsIt(): void
    {
        self::assertTrue($this->noLines->remember(1, ['plex-1'], PlexmatchNoLine::Taken, 'TMDB Aired')->isSuccess());
        $this->exec("UPDATE mediaserver_entries SET updated_at = '2026-12-11 18:00:00'");
        $this->exec("UPDATE mediaserver_titles SET updated_at = '2026-12-11 18:00:00'");

        self::assertSame([1 => [PlexmatchNoLine::Taken, 'TMDB Aired']], $this->current());
    }

    public function testAnEpisodeAPersonGivesAFileClearsIt(): void
    {
        self::assertTrue($this->noLines->remember(1, ['plex-1'], PlexmatchNoLine::Unsure, 'TMDB Aired')->isSuccess());
        $this->exec("UPDATE metadataprovider_entry_matches SET state = 'person', provider_id = '44', provider_ids_json = '[\"44\"]' WHERE media_entry_id = 201");

        self::assertSame([], $this->current(), 'The run plans from the episodes the files hold, so a new answer may give a line.');
    }

    public function testALaterRunThatDecidesOtherwiseForgetsIt(): void
    {
        self::assertTrue($this->noLines->remember(1, ['plex-1'], PlexmatchNoLine::Taken, 'TMDB Aired')->isSuccess());

        self::assertTrue($this->noLines->forget(1)->isSuccess());

        self::assertSame([], $this->current());
    }

    /** @return array<int, array{PlexmatchNoLine, string}> */
    private function current(): array
    {
        $read = $this->noLines->current([1]);
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return array_map(static fn(array $found): array => [$found['cause'], $found['order']], $read->getValue());
    }
}
