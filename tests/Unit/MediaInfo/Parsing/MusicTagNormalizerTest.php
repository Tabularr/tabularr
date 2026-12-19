<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Locks the three-dialect fold (docs/METADATA_SOURCES.md "Music tags"): Vorbis UPPERCASE, ID3
 * `MusicBrainz_Album_Id`, and Picard's lowercase down-convert must all normalize
 * to the same logical record, and `MUSICBRAINZ_TRACKID` is the RECORDING id, not the track.
 */
final class MusicTagNormalizerTest extends TestCase
{
    private MusicTagNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new MusicTagNormalizer();
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function dialectProvider(): array
    {
        return [
            'vorbis uppercase' => [[
                'MUSICBRAINZ_ALBUMID' => 'rel-1',
                'MUSICBRAINZ_ARTISTID' => 'art-1',
                'MUSICBRAINZ_ALBUMARTISTID' => 'aart-1',
                'MUSICBRAINZ_RELEASEGROUPID' => 'rg-1',
                'MUSICBRAINZ_RELEASETRACKID' => 'trk-1',
                'MUSICBRAINZ_TRACKID' => 'rec-1',
                'MUSICBRAINZ_WORKID' => 'work-1',
            ]],
            // Every key here is the ID3 spelling, including the recording id. This case
            // used to borrow Vorbis's `MUSICBRAINZ_TRACKID` for that one field, and passed
            // while the real ID3 spelling matched nothing, so the column was empty across a
            // 3,308-track library with the test green. A dialect fixture that mixes dialects
            // proves the fold for whichever spelling it borrowed, not for the dialect it names.
            'id3 titlecase' => [[
                'MusicBrainz_Album_Id' => 'rel-1',
                'MusicBrainz_Artist_Id' => 'art-1',
                'MusicBrainz_Album_Artist_Id' => 'aart-1',
                'MusicBrainz_Release_Group_Id' => 'rg-1',
                'MusicBrainz_Release_Track_Id' => 'trk-1',
                'MusicBrainz_Track_Id' => 'rec-1',
                'MusicBrainz_Work_Id' => 'work-1',
            ]],
            'picard lowercase' => [[
                'musicbrainz_albumid' => 'rel-1',
                'musicbrainz_artistid' => 'art-1',
                'musicbrainz_albumartistid' => 'aart-1',
                'musicbrainz_releasegroupid' => 'rg-1',
                'musicbrainz_releasetrackid' => 'trk-1',
                'musicbrainz_trackid' => 'rec-1',
                'musicbrainz_workid' => 'work-1',
            ]],
        ];
    }

    /**
     * @param array<string, string> $extra
     */
    #[DataProvider('dialectProvider')]
    public function testAllDialectsFoldToTheSameMusicBrainzIds(array $extra): void
    {
        // Album carried at top level so the row registers as music-tagged.
        $music = $this->normalizer->normalize(['Album' => 'The Big Room'], $extra, 42);

        self::assertInstanceOf(MediaInfoMusic::class, $music);
        self::assertSame('rel-1', $music->musicbrainzReleaseId, 'ALBUMID → release id');
        self::assertSame('art-1', $music->musicbrainzArtistId);
        self::assertSame('aart-1', $music->musicbrainzAlbumArtistId);
        self::assertSame('rg-1', $music->musicbrainzReleaseGroupId);
        self::assertSame('trk-1', $music->musicbrainzTrackId, 'RELEASETRACKID → track id');
        self::assertSame('rec-1', $music->musicbrainzRecordingId, 'TRACKID → recording id (Picard)');
        self::assertSame('work-1', $music->musicbrainzWorkId);
        self::assertSame(42, $music->mediaFileId);
    }

    public function testTopLevelAndExtraProducerValuesAreMergedNotShadowed(): void
    {
        $music = $this->normalizer->normalize(
            ['Album' => 'X', 'Producer' => 'EastWest Japan'],
            ['PRODUCER' => 'Jimmy Bralower / Peter Zizzo'],
            1,
        );

        self::assertInstanceOf(MediaInfoMusic::class, $music);
        self::assertSame('EastWest Japan; Jimmy Bralower; Peter Zizzo', $music->producer);
    }

    public function testCombinedTrackPositionSplitsIntoPositionAndTotal(): void
    {
        $music = $this->normalizer->normalize(['Album' => 'X'], ['TRACKNUMBER' => '5/12'], 1);

        self::assertInstanceOf(MediaInfoMusic::class, $music);
        self::assertSame(5, $music->trackPosition);
        self::assertSame(12, $music->trackPositionTotal);
    }

    public function testTopLevelPositionsAndTotals(): void
    {
        $music = $this->normalizer->normalize(
            ['Album' => 'X', 'Track_Position' => '3', 'Track_Position_Total' => '10', 'Part_Position' => '2', 'Part_Position_Total' => '2'],
            [],
            1,
        );

        self::assertInstanceOf(MediaInfoMusic::class, $music);
        self::assertSame(3, $music->trackPosition);
        self::assertSame(10, $music->trackPositionTotal);
        self::assertSame(2, $music->partPosition);
        self::assertSame(2, $music->partPositionTotal);
    }

    public function testCoverYesBecomesOne(): void
    {
        $music = $this->normalizer->normalize(['Album' => 'X', 'Cover' => 'Yes'], [], 1);

        self::assertInstanceOf(MediaInfoMusic::class, $music);
        self::assertSame(1, $music->cover);
    }

    /**
     * 762 1 MUSIC-TAGS-IN-THE-DERIVATION: the row keeps the tags MediaInfo gave that the rules read,
     * from the top level and the extra map, and the rules make the same row of them again, so a later
     * version works a song's values out without a read. A tag the rules do not read is not kept.
     */
    public function testTheRowKeepsTheTagsMediaInfoGaveAndTheRulesMakeTheSameRowOfThem(): void
    {
        $music = $this->normalizer->normalize(['Album' => 'X', 'Track_Position' => '4', 'Encoded_Library' => 'LAME'], ['MUSICBRAINZ_ALBUMID' => 'rel', 'ARTIST' => 'A / B', 'Unrelated' => 'z'], 7);

        self::assertInstanceOf(MediaInfoMusic::class, $music);
        self::assertSame(['album' => ['X'], 'track_position' => ['4'], 'musicbrainz_albumid' => ['rel'], 'artist' => ['A / B']], $music->given);
        self::assertEquals($music, MusicTagNormalizer::fromGiven($music->given, 7));
    }

    public function testNonMusicGeneralTrackWithOnlyTitleYieldsNoRow(): void
    {
        // A movie's General.Title must never spawn a music row.
        self::assertNull($this->normalizer->normalize(['Title' => 'Heat', 'Format' => 'Matroska'], [], 1));
    }

    public function testAlbumArtistAndArtistMapToPerformers(): void
    {
        $music = $this->normalizer->normalize(
            ['Album' => 'X'],
            ['ALBUMARTIST' => 'M2M', 'ARTIST' => 'Marit Larsen'],
            1,
        );

        self::assertInstanceOf(MediaInfoMusic::class, $music);
        self::assertSame('M2M', $music->albumPerformer);
        self::assertSame('Marit Larsen', $music->performer);
    }

    public function testOriginalYearFallsBackToOriginalDateYear(): void
    {
        $music = $this->normalizer->normalize(['Album' => 'X'], ['ORIGINALDATE' => '1997-05-06'], 1);

        self::assertInstanceOf(MediaInfoMusic::class, $music);
        self::assertSame('1997-05-06', $music->originalReleasedDate);
        self::assertSame(1997, $music->originalYear);
    }

    public function testReleaseTypeIsCanonicalizedToLidarrCasing(): void
    {
        // Tag dialects write lowercase and Lidarr writes 'Album' or 'EP'. Both merge into
        // release_kind, so the casing folds or the filter splits one value in two.
        foreach ([['album', 'Album'], ['EP', 'EP'], ['ep', 'EP'], ['Single', 'Single']] as [$raw, $expected]) {
            $music = $this->normalizer->normalize(['Album' => 'X'], ['RELEASETYPE' => $raw], 1);
            self::assertInstanceOf(MediaInfoMusic::class, $music);
            self::assertSame($expected, $music->releaseType, "raw '{$raw}'");
        }
    }

    /**
     * The joined and stray values the reference library held before the vocabulary closed,
     * each of which reached `media_titles` as its own sub-type bucket.
     */
    public function testReleaseTypeKeepsItsPrimaryTypeOrBecomesOther(): void
    {
        foreach ([
            ['album / compilation', 'Album'],
            ['album; live', 'Album'],
            ['single / soundtrack', 'Single'],
            ['Single, Remixes', 'Single'],
            ['ELEAS', 'Other'],
            ['e', 'Other'],
            ['weirdo', 'Other'],
        ] as [$raw, $expected]) {
            $music = $this->normalizer->normalize(['Album' => 'X'], ['RELEASETYPE' => $raw], 1);
            self::assertInstanceOf(MediaInfoMusic::class, $music);
            self::assertSame($expected, $music->releaseType, "raw '{$raw}'");
        }
    }
}
