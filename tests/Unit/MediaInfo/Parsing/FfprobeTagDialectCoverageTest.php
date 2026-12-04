<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Parsing\FfprobeJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 *  A RATCHET for ffprobe's tag dialect. The third one, after
 * {@see MusicTagDialectCoverageTest}'s ID3 and Vorbis.
 *
 * ffprobe emits TXXX descriptions verbatim and space-separated
 * (`"MusicBrainz Album Id"`), where mediainfo emits the underscored ID3 form
 * (`MusicBrainz_Album_Id`) and Vorbis emits the squashed uppercase one
 * (`MUSICBRAINZ_ALBUMID`). {@see MusicTagNormalizer} knows the latter two and neither of
 * them matches ffprobe's, so {@see FfprobeJsonParser} folds spaces and hyphens to
 * underscores on the way in.
 *
 * That fold is one line, and a broken one is invisible: the column simply goes NULL on a
 * fallback row that already looks partial by design. So the spellings below are written
 * the way ffprobe writes them, and fed through the real parser rather than the
 * normalizer. The same discipline the sibling test enforces, for the same reason. The
 * drift guard at the end fails the build when a MusicBrainz column gains a mapping
 * without a case here.
 *
 * Captured 2026-08-14 from `ffprobe -show_format` over
 * `Z:\Music\Northbound\Northbound Now (2007)\02 - Caught.mp3` and
 * `Z:\Music\Lantern Yard\Porch Sessions\01 When I'm Away.mp3`.
 */
final class FfprobeTagDialectCoverageTest extends TestCase
{
    /**
     * ffprobe's observed tag key => the `MediaInfoMusic` property it must reach.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function musicBrainzFieldProvider(): array
    {
        return [
            // logical column                property                      ffprobe spelling
            'track id'         => ['musicbrainz_track_id',         'musicbrainzTrackId',        'MusicBrainz Release Track Id'],
            'release id'       => ['musicbrainz_release_id',       'musicbrainzReleaseId',      'MusicBrainz Album Id'],
            'release group id' => ['musicbrainz_release_group_id', 'musicbrainzReleaseGroupId', 'MusicBrainz Release Group Id'],
            'artist id'        => ['musicbrainz_artist_id',        'musicbrainzArtistId',       'MusicBrainz Artist Id'],
            'album artist id'  => ['musicbrainz_album_artist_id',  'musicbrainzAlbumArtistId',  'MusicBrainz Album Artist Id'],
            'work id'          => ['musicbrainz_work_id',          'musicbrainzWorkId',         'MusicBrainz Work Id'],
            'disc id'          => ['musicbrainz_disc_id',          'musicbrainzDiscId',         'MusicBrainz Disc Id'],
            'original artist id' => ['musicbrainz_original_artist_id', 'musicbrainzOriginalArtistId', 'MusicBrainz Original Artist Id'],
            'original album id'  => ['musicbrainz_original_album_id',  'musicbrainzOriginalAlbumId',  'MusicBrainz Original Album Id'],
            'release status'   => ['release_status',                'releaseStatus',             'MusicBrainz Album Status'],
            'release country'  => ['release_country',               'releaseCountry',            'MusicBrainz Album Release Country'],
        ];
    }

    /**
     *  `musicbrainz_recording_id` is deliberately absent from that list, and its absence
     * is the point rather than an oversight.
     *
     * Picard writes the recording MBID into ID3's UFID frame, not a TXXX frame, and
     * neither ffprobe nor mediainfo surfaces UFID at all. Verified 2026-08-14 against
     * an MP3 built with mutagen carrying `UFID(owner='http://musicbrainz.org')` plus a
     * TXXX control tag: both tools reported the TXXX tag and neither reported the UFID.
     *
     * No spelling added to any dialect table can reach it. Getting it would need a third
     * reader (mutagen/taglib), which is its own piece of work.
     */
    private const string UNREACHABLE_VIA_UFID = 'musicbrainz_recording_id';

    /** @param array<string, mixed> $tags */
    private function parseTags(array $tags): ?MediaInfoMusic
    {
        $parser = new FfprobeJsonParser(
            self::createStub(LoggerInterface::class),
            new LanguageUtils(),
            new MusicTagNormalizer(),
        );

        // The minimum shape ffprobe produces for a tagged audio file. `album` alone makes
        // it music-tagged, so a spelling that resolves to nothing shows up as a null
        // FIELD rather than as a missing row, which would pass a laxer assertion.
        $record = $parser->parse([
            'format' => [
                'filename'    => '/srv/library/media/Music/An Artist/An Album/01 A Track.mp3',
                'format_name' => 'mp3',
                'tags'        => ['album' => 'An Album'] + $tags,
            ],
            'streams' => [['index' => 0, 'codec_type' => 'audio', 'codec_name' => 'mp3']],
        ], 7, 111, 222);

        return $record->music;
    }

    #[DataProvider('musicBrainzFieldProvider')]
    public function testFfprobeSpellingReachesItsColumn(string $column, string $property, string $spelling): void
    {
        $music = $this->parseTags([$spelling => 'the-value']);

        self::assertInstanceOf(MediaInfoMusic::class, $music);
        self::assertSame(
            'the-value',
            $music->{$property},
            sprintf('ffprobe spelling "%s" does not reach %s.', $spelling, $column),
        );
    }

    public function testReleaseTypeResolvesFromFfprobeSpellingAndIsCanonicalized(): void
    {
        $music = $this->parseTags(['MusicBrainz Album Type' => 'ep']);

        self::assertInstanceOf(MediaInfoMusic::class, $music);
        self::assertSame('EP', $music->releaseType);
    }

    public function testRecordingIdIsUnreachableBecauseBothProbersAreBlindToUfid(): void
    {
        // The TXXX spelling still works for taggers that emit one. It is Picard's UFID
        // that is invisible. Both halves asserted so the reason stays legible.
        $viaTxxx = $this->parseTags(['MusicBrainz Track Id' => 'recording-mbid']);
        self::assertSame('recording-mbid', $viaTxxx?->musicbrainzRecordingId);

        $withoutIt = $this->parseTags([]);
        self::assertNull($withoutIt?->musicbrainzRecordingId);
    }

    /**
     * The drift guard: a MusicBrainz column the normalizer knows about but this file does
     * not is a column nothing proves an ffprobe-sourced row can fill.
     */
    public function testEveryMusicBrainzColumnIsCoveredOrExplicitlyUnreachable(): void
    {
        $covered = array_map(static fn(array $row): string => $row[0], self::musicBrainzFieldProvider());
        $covered[] = 'release_type';
        $covered[] = self::UNREACHABLE_VIA_UFID;

        /** @var array<string, list<string>> $table */
        $table = (new ReflectionClass(MusicTagNormalizer::class))->getConstant('SINGLE_FIELDS');
        $declared = array_values(array_filter(
            array_keys($table),
            static fn(string $column): bool => str_starts_with($column, 'musicbrainz_'),
        ));

        self::assertSame(
            [],
            array_values(array_diff($declared, $covered)),
            'A MusicBrainz column exists that no ffprobe spelling is proven to reach. '
            . 'Read the key off `ffprobe -show_format` for a real tagged file — do not copy '
            . 'it from MusicTagNormalizer, or this test proves nothing.',
        );
    }

    /**
     * The other half of the fold: hyphens. `artist-sort` is how ffprobe spells what
     * mediainfo calls `Performer_Sort`, and only the hyphen stands between them.
     */
    public function testHyphenatedSortTagsAreFoldedToo(): void
    {
        $music = $this->parseTags(['artist-sort' => 'Doors Down, 3']);

        self::assertSame('Doors Down, 3', $music?->performerSort);
    }
}
