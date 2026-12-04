<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MusicTagIdentityRefiner;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;

/** Pins tag enrichment, inline scope, and rollback against in-memory storage. */
final class MusicTagIdentityRefinerMutationTest extends LibraryMutationDatabaseTest
{
    #[DataProvider('discsAndDurations')]
    public function testEnrichmentRetainsEveryMusicBrainzFieldAndUsesTheTagDisc(?int $disc, float $duration, ?float $expectedDuration): void
    {
        $this->seedTrack();
        $discSql = $disc === null ? 'NULL' : (string) $disc;
        $this->exec("INSERT INTO mediainfo_music_tags
            (media_file_id, part_position, track_position, track_title, disc_subtitle,
             musicbrainz_recording_id, musicbrainz_track_id, musicbrainz_work_id, created_at, updated_at)
            VALUES (1, {$discSql}, 2, 'Tag title', 'Tag disc', 'recording', 'track', 'work', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, duration, created_at, updated_at)
            VALUES (1, 1, 1, {$duration}, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");

        self::assertSame(1, self::assertSucceeded($this->refiner()->refineFiles([1])));
        self::assertSame([
            ['number' => 2, 'name' => 'Tag title', 'duration' => $expectedDuration,
                'musicbrainz_recording_id' => 'recording', 'musicbrainz_track_id' => 'track', 'musicbrainz_work_id' => 'work'],
        ], $this->rows('SELECT me.number, me.name, me.duration, me.musicbrainz_recording_id,
            me.musicbrainz_track_id, me.musicbrainz_work_id FROM media_entries me
            JOIN media_entry_items mei ON mei.media_entry_id = me.id WHERE mei.media_item_id = 1'));
        self::assertSame([['number' => $disc ?? 1, 'name' => 'Tag disc']], $this->rows('SELECT mv.number, mv.name FROM media_volumes mv
            JOIN media_entries me ON me.media_volume_id = mv.id JOIN media_entry_items mei ON mei.media_entry_id = me.id
            WHERE mei.media_item_id = 1'));
    }

    /** @return iterable<string, array{?int, float, ?float}> */
    public static function discsAndDurations(): iterable
    {
        yield 'default disc' => [null, 12.5, 12.5];
        yield 'explicit disc' => [2, 12.5, 12.5];
        yield 'zero duration' => [1, 0.0, null];
        yield 'negative duration' => [1, -1.0, null];
    }

    public function testInlineScopeAndTitleLookupRetainEveryRequestedAlbum(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->seedTrack($id);
            $this->exec("INSERT INTO mediainfo_music_tags (media_file_id, track_position, track_title, created_at, updated_at)
                VALUES ({$id}, 1, 'Track {$id}', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        }
        $refiner = $this->refiner();
        self::assertSame([1, 3], $refiner->titleIdsForFiles([1, 3]));
        self::assertSame(2, self::assertSucceeded($refiner->refineFiles([1, 3])));
        self::assertSame([['id' => 2, 'name' => null]], $this->rows('SELECT id, name FROM media_entries WHERE id = 2'));
    }

    public function testVolumeNameFailureRollsBackEntryEnrichmentAndLinks(): void
    {
        $this->seedTrack();
        $this->exec("INSERT INTO mediainfo_music_tags (media_file_id, part_position, track_position, track_title, disc_subtitle, created_at, updated_at)
            VALUES (1, 1, 2, 'New track', 'New disc', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("CREATE TRIGGER refuse_name BEFORE UPDATE ON media_volumes
            BEGIN SELECT RAISE(ABORT, 'name refused'); END");

        self::assertSame(0, self::assertSucceeded($this->refiner()->refineFiles([1])));
        self::assertSame([['id' => 1, 'number' => 1, 'name' => null]], $this->rows('SELECT id, number, name FROM media_entries'));
        self::assertSame([['media_entry_id' => 1, 'position' => 1]], $this->rows('SELECT media_entry_id, position FROM media_entry_items'));
    }

    private function refiner(): MusicTagIdentityRefiner
    {
        return new MusicTagIdentityRefiner(
            $this->main,
            $this->factory,
            new MediaIdentityRepository($this->main, $this->logger, $this->factory),
            $this->transaction,
            $this->logger,
        );
    }
}
