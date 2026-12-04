<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Metadata;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackFactory;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;

/**
 * SubtitleTrackProvider turns an mkvmerge JSON track list into a typed
 * SubtitleTrackCollection: it keeps only subtitle tracks, maps their properties
 * onto SubtitleTrack objects (including codec-id. File extension), and filters
 * the collection by an attribute map. Real SubtitleTrackFactory and
 * TaskRunFileFactory are used (both are dependency-free), so the property mapping
 * exercised is the production path; only Config and the logger are stubbed.
 */
final class SubtitleTrackProviderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SubtitleTrackProvider $provider;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('subtitle-tracks');

        /** @var LoggerInterface&MockObject $logger */
        $logger = self::createStub(LoggerInterface::class);

        $this->provider = new SubtitleTrackProvider(
            TempPathProviderFactory::under($this->tempDir, '77'),
            new SubtitleTrackFactory(),
            new TaskRunFileFactory(),
            new LanguageMatcher(new LanguageUtils()),
        );
    }

    // getTrackCollection: keep subtitles, drop everything else

    public function testGetTrackCollectionKeepsOnlySubtitleTracks(): void
    {
        $data = ['tracks' => [
            $this->trackData('subtitles', 0, ['language' => 'eng', 'codec_id' => 'S_TEXT/UTF8']),
            $this->trackData('audio', 1, ['language' => 'eng']),
            $this->trackData('subtitles', 2, ['language' => 'spa', 'codec_id' => 'S_TEXT/ASS']),
            $this->trackData('video', 3, []),
        ]];

        $result = $this->provider->getTrackCollection('/movies/Film.mkv', $data);

        $this->assertTrue($result->isSuccess());
        /** @var SubtitleTrackCollection $collection */
        $collection = $result->getValue();
        $this->assertCount(2, $collection);

        $tracks = $collection->toArray();
        $this->assertSame(0, $tracks[0]->getId());
        $this->assertSame('eng', $tracks[0]->getLanguage());
        // Codec id is mapped to the sidecar extension.
        $this->assertSame('srt', $tracks[0]->getExtension());
        $this->assertSame('spa', $tracks[1]->getLanguage());
        $this->assertSame('ass', $tracks[1]->getExtension());
    }

    // getTrackCollection: missing tracks key is a parsing failure

    public function testGetTrackCollectionFailsWhenTracksKeyAbsent(): void
    {
        $result = $this->provider->getTrackCollection('/movies/Film.mkv', []); // @phpstan-ignore argument.type

        $this->assertTrue($result->isFailure());
        $this->assertSame('mkvmerge listed no tracks: its output has no track list.', $result->getMessage());
    }

    // getTrackCollection applies filters inline

    public function testGetTrackCollectionAppliesFilters(): void
    {
        $data = ['tracks' => [
            $this->trackData('subtitles', 0, ['language' => 'eng', 'codec_id' => 'S_TEXT/UTF8']),
            $this->trackData('subtitles', 1, ['language' => 'spa', 'codec_id' => 'S_TEXT/UTF8']),
        ]];

        $result = $this->provider->getTrackCollection('/movies/Film.mkv', $data, ['language' => ['eng']]);

        $this->assertTrue($result->isSuccess());
        /** @var SubtitleTrackCollection $collection */
        $collection = $result->getValue();
        $this->assertCount(1, $collection);
        $this->assertSame('eng', $collection->toArray()[0]->getLanguage());
    }

    // filterTracks: null filter is a pass-through

    public function testFilterTracksReturnsAllWhenFilterNull(): void
    {
        $collection = new SubtitleTrackCollection([
            $this->track('eng'),
            $this->track('spa'),
        ]);

        $this->assertCount(2, $this->provider->filterTracks($collection, null));
    }

    // filterTracks: matches a scalar attribute

    public function testFilterTracksMatchesByLanguage(): void
    {
        $collection = new SubtitleTrackCollection([
            $this->track('eng'),
            $this->track('spa'),
            $this->track('eng'),
        ]);

        $filtered = $this->provider->filterTracks($collection, ['language' => ['eng']]);

        $this->assertCount(2, $filtered);
        foreach ($filtered as $track) {
            $this->assertSame('eng', $track->getLanguage());
        }
    }

    // filterTracks: an unsupported filter key excludes everything

    public function testFilterTracksExcludesAllForUnsupportedKey(): void
    {
        $collection = new SubtitleTrackCollection([$this->track('eng')]);

        $filtered = $this->provider->filterTracks($collection, ['not_a_real_key' => ['x']]);

        $this->assertCount(0, $filtered);
    }

    // hasTracks reflects the filtered result

    public function testHasTracks(): void
    {
        $collection = new SubtitleTrackCollection([$this->track('eng'), $this->track('spa')]);

        $this->assertTrue($this->provider->hasTracks($collection, ['language' => ['eng']]));
        $this->assertFalse($this->provider->hasTracks($collection, ['language' => ['fre']]));
        $this->assertFalse($this->provider->hasTracks(new SubtitleTrackCollection()));
    }

    // The property map, whole

    /**
     * Every property this class reads off mkvmerge's JSON, on one track.
     *
     * Each `set*()` call is a `MethodCallRemoval` mutant, and a freshly built
     * `SubtitleTrack` already answers `false`/`''` to most of them. So a track whose
     * values all DIFFER from the model's own defaults is what makes the assertions about
     * the mapping rather than about the constructor.
     */
    public function testEveryPropertyIsMappedOntoTheTrack(): void
    {
        $data = ['tracks' => [$this->trackData('subtitles', 4, [
            'encoding'               => 'UTF-8',
            'codec_id'               => 'S_TEXT/ASS',
            'default_track'          => true,
            'enabled_track'          => false,
            'flag_commentary'        => true,
            'flag_hearing_impaired'  => true,
            'flag_original'          => true,
            'flag_text_descriptions' => true,
            'flag_visual_impaired'   => true,
            'forced_track'           => true,
            'language'               => 'jpn',
            'track_name'             => 'Signs',
            'tag_bps'                => '1234',
            'tag_duration'           => '00:24:11',
            'tag_number_of_bytes'    => '5678',
            'tag_number_of_frames'   => '910',
            'text_subtitles'         => true,
            'uid'                    => '99887766',
        ])]];

        $result = $this->provider->getTrackCollection('/movies/Film.mkv', $data);
        $this->assertTrue($result->isSuccess());
        $track = $result->getValue()->toArray()[0];

        $this->assertSame(4, $track->getId());
        $this->assertSame(4, $track->getStreamOrder(), 'mkvmerge numbers every track as MediaInfo numbers StreamOrder');
        $this->assertSame('UTF-8', $track->getEncoding());
        $this->assertSame('S_TEXT/ASS', $track->getCodecId());
        $this->assertTrue($track->isDefault());
        $this->assertFalse($track->isEnabled());
        $this->assertTrue($track->isCommentary());
        $this->assertTrue($track->isHearingImpaired());
        $this->assertTrue($track->isOriginal());
        $this->assertTrue($track->hasTextDescriptions());
        $this->assertTrue($track->isVisualImpaired());
        $this->assertTrue($track->isForced());
        $this->assertSame('jpn', $track->getLanguage());
        $this->assertSame('Signs', $track->getTitle());
        $this->assertSame('1234', $track->getBps());
        $this->assertSame('00:24:11', $track->getDuration());
        $this->assertSame('5678', $track->getNumberOfBytes());
        $this->assertSame('910', $track->getNumberOfFrames());
        $this->assertTrue($track->isTextSubtitles());
        $this->assertSame('99887766', $track->getUid());
        $this->assertSame('ass', $track->getExtension());
    }

    /**
     * The default for every property mkvmerge omits. `enabled_track` is the one that
     * defaults ON and the three `tag_*` counters default to `-1` rather than empty,
     * because the comments beside them say those numbers are not reliable and a caller
     * has to be able to tell "absent" from "zero".
     */
    public function testTheDefaultsForAnMkvMergeTrackThatReportsNothing(): void
    {
        $data = ['tracks' => [$this->trackData('subtitles', 2, [])]];

        $result = $this->provider->getTrackCollection('/movies/Film.mkv', $data);
        $this->assertTrue($result->isSuccess());
        $track = $result->getValue()->toArray()[0];

        $this->assertSame('', $track->getEncoding());
        $this->assertSame('', $track->getCodecId());
        $this->assertFalse($track->isDefault());
        $this->assertTrue($track->isEnabled());
        $this->assertFalse($track->isCommentary());
        $this->assertFalse($track->isHearingImpaired());
        $this->assertFalse($track->isOriginal());
        $this->assertFalse($track->hasTextDescriptions());
        $this->assertFalse($track->isVisualImpaired());
        $this->assertFalse($track->isForced());
        $this->assertSame('', $track->getLanguage());
        $this->assertSame('', $track->getTitle());
        $this->assertSame('-1', $track->getBps());
        $this->assertSame('', $track->getDuration());
        $this->assertSame('-1', $track->getNumberOfBytes());
        $this->assertSame('-1', $track->getNumberOfFrames());
        $this->assertFalse($track->isTextSubtitles());
        $this->assertSame('', $track->getUid());
        $this->assertSame('', $track->getExtension());
    }

    /**
     * The extraction target path, whole: temp dir, `/.`, the video's stem, `_track<id>`,
     * `_[<language>]`, and the codec's extension. It is the file the extractor writes and
     * the workflow reads back, and nothing asserted it. So every `Concat` mutant that
     * shuffled or dropped one of its six fragments escaped.
     */
    public function testTheExtractionPathIsBuiltFromTheStemTheIdAndTheLanguage(): void
    {
        $data = ['tracks' => [
            $this->trackData('subtitles', 3, ['language' => 'eng', 'codec_id' => 'S_TEXT/UTF8']),
        ]];

        $result = $this->provider->getTrackCollection('/movies/Some Film (2019).mkv', $data);
        $this->assertTrue($result->isSuccess());

        $this->assertSame(
            $this->tempDir . '/scratch-77/.Some Film (2019)_track3_[eng].srt',
            $result->getValue()->toArray()[0]->getSubtitleFile()->getRealPath(),
        );
    }

    /** Two processes working on two videos of one name write two files. */
    public function testTwoProcessesNeverShareAnExtractionPath(): void
    {
        $data = ['tracks' => [$this->trackData('subtitles', 3, ['language' => 'eng', 'codec_id' => 'S_TEXT/UTF8'])]];
        $paths = [];
        foreach (['77' => '/a/Film.mkv', '78' => '/b/Film.mkv'] as $token => $video) {
            $provider = new SubtitleTrackProvider(TempPathProviderFactory::under($this->tempDir, (string) $token), new SubtitleTrackFactory(), new TaskRunFileFactory(), new LanguageMatcher(new LanguageUtils()));
            $tracks = $provider->getTrackCollection($video, $data)->getValue();
            $paths[] = $tracks->toArray()[0]->getSubtitleFile()->getRealPath();
        }

        $this->assertSame([$this->tempDir . '/scratch-77/.Film_track3_[eng].srt', $this->tempDir . '/scratch-78/.Film_track3_[eng].srt'], $paths);
        $this->assertDirectoryExists($this->tempDir . '/scratch-78');
    }

    /**
     * The codec-id table, entry by entry. `ArrayItemRemoval` takes one row out at a time.
     *
     * @param non-empty-string $codecId
     */
    #[DataProvider('codecIdProvider')]
    public function testEveryCodecIdMapsToItsExtension(string $codecId, string $expected): void
    {
        $data = ['tracks' => [$this->trackData('subtitles', 0, ['codec_id' => $codecId])]];

        $result = $this->provider->getTrackCollection('/movies/Film.mkv', $data);
        $this->assertTrue($result->isSuccess());

        $this->assertSame($expected, $result->getValue()->toArray()[0]->getExtension());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function codecIdProvider(): array
    {
        return [
            'S_HDMV/PGS'         => ['S_HDMV/PGS', 'sup'],
            'S_HDMV/TEXTST'      => ['S_HDMV/TEXTST', 'textst'],
            'S_KATE'             => ['S_KATE', 'ogg'],
            'S_TEXT/SSA'         => ['S_TEXT/SSA', 'ass'],
            'S_TEXT/ASS'         => ['S_TEXT/ASS', 'ass'],
            'S_SSA'              => ['S_SSA', 'ass'],
            'S_ASS'              => ['S_ASS', 'ass'],
            'S_TEXT/UTF8'        => ['S_TEXT/UTF8', 'srt'],
            'S_TEXT/ASCII'       => ['S_TEXT/ASCII', 'srt'],
            'S_VOBSUB'           => ['S_VOBSUB', 'idx'],
            'S_TEXT/USF'         => ['S_TEXT/USF', 'usf'],
            'S_TEXT/WEBVTT'      => ['S_TEXT/WEBVTT', 'vtt'],
            'D_WEBVTT/SUBTITLES' => ['D_WEBVTT/SUBTITLES', 'vtt'],
            'S_WEBVTT'           => ['S_WEBVTT', 'vtt'],
            'V_WEBVTT'           => ['V_WEBVTT', 'vtt'],
            'unknown'            => ['S_SOMETHING_ELSE', ''],
        ];
    }

    // filterTracks: the getter map

    /**
     * Every supported filter key resolves to a getter that answers. A key removed from the
     * map is not a lenient filter, it excludes every track, so each row is asserted from
     * both sides: the value that matches, and one that does not.
     *
     * @param non-empty-string $key
     */
    #[DataProvider('filterKeyProvider')]
    public function testEveryFilterKeySelectsOnItsOwnField(string $key, string|int|bool $matching, string|int|bool $other): void
    {
        $data = ['tracks' => [$this->trackData('subtitles', 4, [
            'encoding'              => 'UTF-8',
            'codec_id'              => 'S_TEXT/ASS',
            'default_track'         => true,
            'enabled_track'         => true,
            'flag_commentary'       => true,
            'flag_hearing_impaired' => true,
            'flag_original'         => true,
            'flag_text_descriptions' => true,
            'flag_visual_impaired'  => true,
            'forced_track'          => true,
            'language'              => 'jpn',
            'track_name'            => 'Signs',
            'tag_bps'               => '1234',
            'tag_duration'          => '00:24:11',
            'tag_number_of_bytes'   => '5678',
            'tag_number_of_frames'  => '910',
            'text_subtitles'        => true,
            'uid'                   => '99887766',
        ])]];

        $result = $this->provider->getTrackCollection('/movies/Film.mkv', $data);
        $this->assertTrue($result->isSuccess());
        $collection = $result->getValue();

        // The comparison is strict against whatever the getter returns, so these values
        // are ints and bools as often as strings.
        $match = [$key => [$matching]];
        $miss = [$key => [$other]];

        $this->assertCount(1, $this->provider->filterTracks($collection, $match), $key . ' should match');
        $this->assertCount(0, $this->provider->filterTracks($collection, $miss), $key . ' should not match');
    }

    /** @return array<string, array{0: string, 1: string|int|bool, 2: string|int|bool}> */
    public static function filterKeyProvider(): array
    {
        return [
            'id'                => ['id', 4, 5],
            'encoding'          => ['encoding', 'UTF-8', 'CP1252'],
            'codec_id'          => ['codec_id', 'S_TEXT/ASS', 'S_TEXT/UTF8'],
            'default'           => ['default', true, false],
            'enabled'           => ['enabled', true, false],
            'commentary'        => ['commentary', true, false],
            'hearing_impaired'  => ['hearing_impaired', true, false],
            'original'          => ['original', true, false],
            'text_descriptions' => ['text_descriptions', true, false],
            'visual_impaired'   => ['visual_impaired', true, false],
            'force'             => ['force', true, false],
            'language'          => ['language', 'jpn', 'eng'],
            'title'             => ['title', 'Signs', 'Dialogue'],
            'bps'               => ['bps', '1234', '4321'],
            'duration'          => ['duration', '00:24:11', '00:00:01'],
            'number_of_bytes'   => ['number_of_bytes', '5678', '8765'],
            'number_of_frames'  => ['number_of_frames', '910', '19'],
            'text_subtitles'    => ['text_subtitles', true, false],
            'uid'               => ['uid', '99887766', '11223344'],
            'ext'               => ['ext', 'ass', 'srt'],
        ];
    }

    /**
     * Two filters are ANDed: a track has to satisfy both, and the loop that walks them does
     * not stop at the first.
     */
    public function testFiltersAreCombinedWithAnd(): void
    {
        $data = ['tracks' => [
            $this->trackData('subtitles', 0, ['language' => 'eng', 'codec_id' => 'S_TEXT/UTF8']),
            $this->trackData('subtitles', 1, ['language' => 'eng', 'codec_id' => 'S_TEXT/ASS']),
            $this->trackData('subtitles', 2, ['language' => 'jpn', 'codec_id' => 'S_TEXT/ASS']),
        ]];

        $result = $this->provider->getTrackCollection('/movies/Film.mkv', $data);
        $this->assertTrue($result->isSuccess());
        $collection = $result->getValue();

        $both = $this->provider->filterTracks($collection, ['language' => ['eng'], 'ext' => ['ass']]);

        $this->assertCount(1, $both);
        $this->assertSame(1, $both->toArray()[0]->getId());
    }

    /** A scalar filter value compares directly; a list is an "any of". */
    public function testAScalarFilterValueIsComparedDirectly(): void
    {
        $data = ['tracks' => [
            $this->trackData('subtitles', 0, ['language' => 'eng', 'codec_id' => 'S_TEXT/UTF8']),
            $this->trackData('subtitles', 1, ['language' => 'jpn', 'codec_id' => 'S_TEXT/UTF8']),
        ]];

        $result = $this->provider->getTrackCollection('/movies/Film.mkv', $data);
        $this->assertTrue($result->isSuccess());
        $collection = $result->getValue();

        // A scalar rather than a list: the comparison branch that is not in_array().
        $this->assertCount(1, $this->provider->filterTracks($collection, ['language' => 'jpn']));
        $this->assertCount(2, $this->provider->filterTracks($collection, ['language' => ['eng', 'jpn']]));
    }

    /**
     * A language list matches by language, and against the IETF tag when mkvmerge reports
     * one. `en` keeps an `eng` track, and `en-US` keeps only the track whose IETF tag says
     * so, although both carry the legacy code `eng`.
     */
    public function testALanguageListMatchesTheIetfTagByLanguage(): void
    {
        $data = ['tracks' => [
            $this->trackData('subtitles', 0, ['language' => 'eng', 'language_ietf' => 'en-US', 'codec_id' => 'S_TEXT/UTF8']),
            $this->trackData('subtitles', 1, ['language' => 'eng', 'language_ietf' => 'en-GB', 'codec_id' => 'S_TEXT/UTF8']),
            $this->trackData('subtitles', 2, ['language' => 'jpn', 'codec_id' => 'S_TEXT/UTF8']),
        ]];
        $result = $this->provider->getTrackCollection('/movies/Film.mkv', $data);
        $this->assertTrue($result->isSuccess());
        $collection = $result->getValue();

        $this->assertSame('en-US', $collection->toArray()[0]->getLanguageTag());
        $this->assertStringEndsWith('/.Film_track0_[en-US].srt', $collection->toArray()[0]->getSubtitleFile()->getRealPath());
        $this->assertSame('jpn', $collection->toArray()[2]->getLanguageTag());
        $ids = static fn(SubtitleTrackCollection $tracks): array => array_map(static fn(SubtitleTrack $t): int => $t->getId(), $tracks->toArray());
        $this->assertSame([0, 1], $ids($this->provider->filterTracks($collection, ['language' => ['en']])));
        $this->assertSame([0], $ids($this->provider->filterTracks($collection, ['language' => ['en-US']])));
        $this->assertSame([2], $ids($this->provider->filterTracks($collection, ['language' => ['ja']])));
    }

    // Helpers

    /**
     * @param array<string, string|int|bool> $properties
     * @return array{type: string, id: int, properties: array<string, string|int|bool>}
     */
    private function trackData(string $type, int $id, array $properties): array
    {
        return ['type' => $type, 'id' => $id, 'properties' => $properties];
    }

    private function track(string $language): SubtitleTrack
    {
        $track = new SubtitleTrack();
        $track->setLanguage($language);
        return $track;
    }
}
