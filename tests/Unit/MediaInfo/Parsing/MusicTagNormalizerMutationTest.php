<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Parsing\MultiValueSplitter;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use App\MediaInfo\Parsing\ReleaseKindVocabulary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Verifies independent music signals and tag precedence. */
final class MusicTagNormalizerMutationTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function isolatedSignals(): iterable
    {
        yield 'album artist' => ['ALBUMARTIST', 'albumPerformer'];
        yield 'artist' => ['ARTIST', 'performer'];
        yield 'ISRC' => ['ISRC', 'isrc'];
        yield 'work' => ['WORK', 'work'];
        yield 'barcode' => ['BARCODE', 'barcode'];
        yield 'catalog number' => ['CATALOGNUMBER', 'catalogNumber'];
        yield 'artist ID' => ['MUSICBRAINZ_ARTISTID', 'musicbrainzArtistId'];
        yield 'release ID' => ['MUSICBRAINZ_ALBUMID', 'musicbrainzReleaseId'];
        yield 'recording ID' => ['MUSICBRAINZ_TRACKID', 'musicbrainzRecordingId'];
        yield 'track ID' => ['MUSICBRAINZ_RELEASETRACKID', 'musicbrainzTrackId'];
        yield 'release group ID' => ['MUSICBRAINZ_RELEASEGROUPID', 'musicbrainzReleaseGroupId'];
    }

    #[DataProvider('isolatedSignals')]
    public function testEachSignalCreatesAMusicRow(string $tag, string $property): void
    {
        $music = (new MusicTagNormalizer())->normalize([], [$tag => 'value'], 17);
        self::assertInstanceOf(MediaInfoMusic::class, $music);
        self::assertSame('value', $music->$property);
        self::assertSame(17, $music->mediaFileId);
    }

    public function testInvalidKeysAndStructuredValuesDoNotHideLaterTags(): void
    {
        $normalize = new \ReflectionMethod(MusicTagNormalizer::class, 'normalize');
        $music = $normalize->invoke(
            new MusicTagNormalizer(),
            [0 => 'numeric', '' => 'empty', 'extra' => ['Album' => 'wrong'], 'Album' => '  Album  '],
            ['Artist' => ' A / B ', 'ARTIST' => 'A / B', 'Original_Year' => '1982', 'OriginalDate' => '2000-01-01'],
            17,
        );
        self::assertInstanceOf(MediaInfoMusic::class, $music);
        self::assertSame(['Album', 'A / B', 1982], [$music->album, $music->performer, $music->originalYear]);
    }

    public function testDedicatedTotalsOverrideTheJoinedPositions(): void
    {
        $music = (new MusicTagNormalizer())->normalize([], [
            'TRACKNUMBER' => ' 3/12 ', 'TOTALTRACKS' => '14', 'DISCNUMBER' => '2/4', 'TOTALDISCS' => '5',
        ], 17);
        self::assertInstanceOf(MediaInfoMusic::class, $music);
        self::assertSame([3, 14, 2, 5], [
            $music->trackPosition, $music->trackPositionTotal, $music->partPosition, $music->partPositionTotal,
        ]);
    }

    public function testNegativeCoverAndEmptyCreditsKeepTheirMeaning(): void
    {
        $music = (new MusicTagNormalizer())->normalize(['Album' => 'A', 'Cover' => 'No'], [], 17);
        self::assertInstanceOf(MediaInfoMusic::class, $music);
        self::assertSame(0, $music->cover);
        self::assertSame([
            ['name' => 'Name', 'credit_detail' => 'guitar'],
            ['name' => 'Other', 'credit_detail' => null],
            ['name' => '(guitar)', 'credit_detail' => null],
            ['name' => 'Suffix (guitar) tail', 'credit_detail' => null],
        ], MultiValueSplitter::splitWithCredits(' Name ( guitar ); Other ( ); (guitar); Suffix (guitar) tail '));
        self::assertSame([], MultiValueSplitter::split(' ; ; '));
        self::assertSame('Album', ReleaseKindVocabulary::canonical(' unknown, ALBUM '));
        self::assertSame('Other', ReleaseKindVocabulary::canonical(' OTHER '));
    }
}
