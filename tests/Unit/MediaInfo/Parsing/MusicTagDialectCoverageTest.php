<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 *  A RATCHET over {@see MusicTagNormalizer}'s spelling table, driven by the tag names the
 * real MediaInfo CLI emits rather than by the ones the table already lists.
 *
 * {@see MusicTagNormalizerTest} folds three dialects onto one record and was green for months
 * while four MusicBrainz columns were structurally unreachable. Its ID3 fixture happened to
 * spell the recording id the Vorbis way. A test written from the same table it guards cannot
 * catch that; the input has to come from outside.
 *
 * The pairs below were captured on 2026-08-12 from `mediainfo --Output=JSON` (v23.11) over
 * fixtures written by ffmpeg, ID3v2.3 TXXX frames and Vorbis comments, then lowercased the
 * way {@see MusicTagNormalizer} indexes them. The last case fails the build when a
 * MusicBrainz column is added to the normalizer without a dialect pair here.
 */
final class MusicTagDialectCoverageTest extends TestCase
{
    /**
     * mediainfo's observed key per dialect => the `MediaInfoMusic` property it must reach.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function musicBrainzFieldProvider(): array
    {
        return [
            // logical column                 property                       ID3 spelling                         Vorbis spelling
            'recording id'       => ['musicbrainz_recording_id',       'musicbrainzRecordingId',      'MusicBrainz_Track_Id',              'MUSICBRAINZ_TRACKID'],
            'track id'           => ['musicbrainz_track_id',           'musicbrainzTrackId',          'MusicBrainz_Release_Track_Id',      'MUSICBRAINZ_RELEASETRACKID'],
            'release id'         => ['musicbrainz_release_id',         'musicbrainzReleaseId',        'MusicBrainz_Album_Id',              'MUSICBRAINZ_ALBUMID'],
            'release group id'   => ['musicbrainz_release_group_id',   'musicbrainzReleaseGroupId',   'MusicBrainz_Release_Group_Id',      'MUSICBRAINZ_RELEASEGROUPID'],
            'artist id'          => ['musicbrainz_artist_id',          'musicbrainzArtistId',         'MusicBrainz_Artist_Id',             'MUSICBRAINZ_ARTISTID'],
            'album artist id'    => ['musicbrainz_album_artist_id',    'musicbrainzAlbumArtistId',    'MusicBrainz_Album_Artist_Id',       'MUSICBRAINZ_ALBUMARTISTID'],
            'work id'            => ['musicbrainz_work_id',            'musicbrainzWorkId',           'MusicBrainz_Work_Id',               'MUSICBRAINZ_WORKID'],
            'disc id'            => ['musicbrainz_disc_id',            'musicbrainzDiscId',           'MusicBrainz_Disc_Id',               'MUSICBRAINZ_DISCID'],
            'original artist id' => ['musicbrainz_original_artist_id', 'musicbrainzOriginalArtistId', 'MusicBrainz_Original_Artist_Id',    'MUSICBRAINZ_ORIGINALARTISTID'],
            'original album id'  => ['musicbrainz_original_album_id',  'musicbrainzOriginalAlbumId',  'MusicBrainz_Original_Album_Id',     'MUSICBRAINZ_ORIGINALALBUMID'],
            'release status'     => ['release_status',                 'releaseStatus',               'MusicBrainz_Album_Status',          'MUSICBRAINZ_ALBUMSTATUS'],
            'release country'    => ['release_country',                'releaseCountry',              'MusicBrainz_Album_Release_Country', 'MUSICBRAINZ_ALBUMRELEASECOUNTRY'],
        ];
    }

    /**
     * Both spellings must reach the same property. A file carries one dialect or the other, so
     * each is fed on its own. A combined fixture would let either spelling satisfy the
     * assertion, which is precisely the hole this test exists to close.
     */
    #[DataProvider('musicBrainzFieldProvider')]
    public function testBothDialectSpellingsReachTheSameField(string $column, string $property, string $id3, string $vorbis): void
    {
        foreach (['ID3' => $id3, 'Vorbis' => $vorbis] as $dialect => $spelling) {
            // `Album` alone makes the file music-tagged, so a spelling that resolves to
            // nothing shows up as a null field rather than as a null row.
            $music = (new MusicTagNormalizer())->normalize(['Album' => 'An Album'], [$spelling => 'the-value'], 7);

            self::assertInstanceOf(MediaInfoMusic::class, $music);
            self::assertSame(
                'the-value',
                $music->{$property},
                sprintf('%s spelling "%s" does not reach %s.', $dialect, $spelling, $column),
            );
        }
    }

    /**
     * Release TYPE is canonicalized on the way in (`ep` => `EP`), so it cannot ride the shared
     * assertion above, but its two spellings drift exactly like the others.
     */
    public function testReleaseTypeResolvesFromBothDialectsAndIsCanonicalized(): void
    {
        foreach (['MusicBrainz_Album_Type', 'MUSICBRAINZ_ALBUMTYPE'] as $spelling) {
            $music = (new MusicTagNormalizer())->normalize(['Album' => 'An Album'], [$spelling => 'ep'], 7);

            self::assertInstanceOf(MediaInfoMusic::class, $music);
            self::assertSame('EP', $music->releaseType, $spelling);
        }
    }

    /**
     * The drift guard: a MusicBrainz column the normalizer knows about but this file does not
     * is a column nothing proves is reachable in both dialects.
     *
     * Read through reflection rather than a public accessor. The table is production's
     * private business, and widening its API just to be inspected would be the tail wagging
     * the dog.
     */
    public function testEveryMusicBrainzColumnTheNormalizerKnowsIsCoveredHere(): void
    {
        $covered = array_map(static fn(array $row): string => $row[0], self::musicBrainzFieldProvider());
        $covered[] = 'release_type';

        /** @var array<string, list<string>> $table */
        $table = (new ReflectionClass(MusicTagNormalizer::class))->getConstant('SINGLE_FIELDS');
        $declared = array_values(array_filter(
            array_keys($table),
            static fn(string $column): bool => str_starts_with($column, 'musicbrainz_'),
        ));

        self::assertSame(
            [],
            array_values(array_diff($declared, $covered)),
            'A MusicBrainz column was added to MusicTagNormalizer without a dialect pair here. '
            . 'Read the two spellings off `mediainfo --Output=JSON` for a real tagged file — '
            . 'do not copy them from the normalizer, or this test proves nothing.',
        );
    }
}
