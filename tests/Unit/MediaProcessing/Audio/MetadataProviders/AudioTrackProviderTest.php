<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Audio\MetadataProviders;

use App\Core\Logging\LoggerInterface;
use App\MediaProcessing\Audio\Factories\AudioTrackFactory;
use App\MediaProcessing\Audio\MetadataProviders\AudioTrackProvider;
use App\MediaProcessing\Audio\Models\AudioFile;
use App\MediaProcessing\Audio\Models\AudioTrack;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;

/**
 * AudioTrackProvider turns mkvmerge JSON track metadata into AudioTrack models: it skips
 * non-audio streams, maps each field (preferring language_ietf, converting the ns delay to
 * seconds), rejects codecs with no known encoder, and applies the optional filter set.
 */
final class AudioTrackProviderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private AudioTrackProvider $provider;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('audio-tracks');
        /** @var AudioTrackFactory&MockObject $trackFactory */
        $trackFactory = self::createStub(AudioTrackFactory::class);
        // A fresh model per call. Reusing one instance would let tracks clobber each other.
        $trackFactory->method('create')->willReturnCallback(fn(): AudioTrack => new AudioTrack());

        /** @var TaskRunFileFactory&MockObject $taskRunFileFactory */
        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createAudioFile')->willReturnCallback(
            fn(): AudioFile => self::createStub(AudioFile::class),
        );

        $this->provider = new AudioTrackProvider(
            TempPathProviderFactory::under($this->tempDir, '77'),
            self::createStub(LoggerInterface::class),
            $trackFactory,
            $taskRunFileFactory,
        );
    }

    // getTracks: guard + skipping

    public function testReturnsFailureWhenTracksKeyMissing(): void
    {
        /** @var array<string, mixed> $data */
        $data = ['not_tracks' => []];
        $result = $this->provider->getTracks('/media/movie.mkv', $data); // @phpstan-ignore argument.type

        $this->assertTrue($result->isFailure());
    }

    public function testSkipsNonAudioTracks(): void
    {
        $data = ['tracks' => [
            $this->track(id: 0, type: 'video', codec: 'AVC'),
            $this->track(id: 1, type: 'audio', codec: 'AAC'),
            $this->track(id: 2, type: 'subtitles', codec: 'SubRip/SRT'),
        ]];

        $result = $this->provider->getTracks('/media/movie.mkv', $data);

        $this->assertTrue($result->isSuccess());
        /** @var AudioTrack[] $tracks */
        $tracks = $result->getValue();
        $this->assertCount(1, $tracks);
        $this->assertSame(1, $tracks[0]->getId());
    }

    // getTracks: field mapping

    public function testMapsMkvMergeFieldsOntoAudioTrack(): void
    {
        $data = ['tracks' => [
            $this->track(id: 3, type: 'audio', codec: 'AAC', properties: [
                'tag_bps'           => '256000',
                'audio_channels'    => '6',
                'language_ietf'     => 'en',
                'language'          => 'eng',
                'track_name'        => 'Commentary',
                'default_track'     => true,
                'forced_track'      => false,
                'minimum_timestamp' => 2_000_000_000, // 2s in ns
            ]),
        ]];

        /** @var AudioTrack[] $tracks */
        $tracks = $this->provider->getTracks('/media/movie.mkv', $data)->getValue();
        $t = $tracks[0];

        $this->assertSame(3, $t->getId());
        $this->assertSame('AAC', $t->getCodec());
        $this->assertSame('256000', $t->getBitrate());
        $this->assertSame('6', $t->getChannels());
        $this->assertSame('en', $t->getLanguage());       // language_ietf preferred
        $this->assertSame('Commentary', $t->getTitle());
        $this->assertTrue($t->isDefault());
        $this->assertFalse($t->isForced());
        $this->assertSame(2.0, $t->getDelay());           // ns. Seconds
        $this->assertSame('aac', $t->getExtension());
        $this->assertSame('aac', $t->getEncoder());
    }

    public function testTheRoleFlagsAreCarriedSoTheEmbedCanWriteThemBack(): void
    {
        $data = ['tracks' => [
            $this->track(id: 2, type: 'audio', codec: 'AC-3', properties: [
                'enabled_track'          => false,
                'flag_commentary'        => true,
                'flag_hearing_impaired'  => true,
                'flag_visual_impaired'   => true,
                'flag_text_descriptions' => true,
                'flag_original'          => true,
            ]),
        ]];

        /** @var AudioTrack[] $tracks */
        $tracks = $this->provider->getTracks('/media/movie.mkv', $data)->getValue();
        $t = $tracks[0];

        $this->assertSame(
            [false, true, true, true, true, true],
            [$t->isEnabled(), $t->isCommentary(), $t->isHearingImpaired(), $t->isVisualImpaired(), $t->hasTextDescriptions(), $t->isOriginal()],
        );
    }

    public function testFallsBackToPlainLanguageWhenIetfAbsent(): void
    {
        $data = ['tracks' => [
            $this->track(id: 0, type: 'audio', codec: 'AAC', properties: ['language' => 'fre']),
        ]];

        /** @var AudioTrack[] $tracks */
        $tracks = $this->provider->getTracks('/media/movie.mkv', $data)->getValue();

        $this->assertSame('fre', $tracks[0]->getLanguage());
    }

    // getTracks: encoder gate

    public function testACodecWithNoKnownEncoderIsReadWithAnEmptyEncoder(): void
    {
        // Only a delayed track is encoded again, so a file whose undelayed track has a
        // codec the map does not know is still read. The task refuses a delayed one.
        $data = ['tracks' => [
            $this->track(id: 0, type: 'audio', codec: 'A_QUICKTIME'),
        ]];

        $result = $this->provider->getTracks('/media/movie.mkv', $data);

        $this->assertTrue($result->isSuccess());
        /** @var AudioTrack[] $tracks */
        $tracks = $result->getValue();
        $this->assertSame('', $tracks[0]->getEncoder());
    }

    // filterTracks

    public function testDelayFilterKeepsOnlyPositiveDelayTracks(): void
    {
        $data = ['tracks' => [
            $this->track(id: 0, type: 'audio', codec: 'AAC', properties: ['minimum_timestamp' => 0]),
            $this->track(id: 1, type: 'audio', codec: 'AAC', properties: ['minimum_timestamp' => 5_000_000_000]),
        ]];

        /** @var AudioTrack[] $tracks */
        $tracks = array_values($this->provider->getTracks('/media/movie.mkv', $data, ['delay' => true])->getValue());

        $this->assertCount(1, $tracks);
        $this->assertSame(1, $tracks[0]->getId());
    }

    public function testScalarFilterMatchesExactField(): void
    {
        $data = ['tracks' => [
            $this->track(id: 0, type: 'audio', codec: 'AAC'),
            $this->track(id: 1, type: 'audio', codec: 'AC-3'),
        ]];

        /** @var AudioTrack[] $tracks */
        $tracks = array_values($this->provider->getTracks('/media/movie.mkv', $data, ['codec' => 'AAC'])->getValue());

        $this->assertCount(1, $tracks);
        $this->assertSame('AAC', $tracks[0]->getCodec());
    }

    public function testArrayFilterMatchesAnyListedValue(): void
    {
        $data = ['tracks' => [
            $this->track(id: 0, type: 'audio', codec: 'AAC', properties: ['audio_channels' => '2']),
            $this->track(id: 1, type: 'audio', codec: 'AAC', properties: ['audio_channels' => '6']),
        ]];

        /** @var AudioTrack[] $tracks */
        $tracks = array_values($this->provider->getTracks('/media/movie.mkv', $data, ['channels' => ['6', '8']])->getValue());

        $this->assertCount(1, $tracks);
        $this->assertSame('6', $tracks[0]->getChannels());
    }

    public function testUnknownFilterKeyExcludesEveryTrack(): void
    {
        $data = ['tracks' => [
            $this->track(id: 0, type: 'audio', codec: 'AAC'),
        ]];

        $tracks = $this->provider->getTracks('/media/movie.mkv', $data, ['nonexistent' => 'x'])->getValue();

        $this->assertCount(0, $tracks);
    }

    // Codec maps (pure, via reflection)

    public function testGetCodecExtensionMapsKnownCodecsCaseInsensitively(): void
    {
        $this->assertSame('aac', $this->callPrivate('getCodecExtension', 'AAC'));
        $this->assertSame('eac3', $this->callPrivate('getCodecExtension', 'E-AC-3'));
        $this->assertSame('dts', $this->callPrivate('getCodecExtension', 'DTS-HD MASTER AUDIO'));
        $this->assertSame('aac', $this->callPrivate('getCodecExtension', 'aac')); // lowercased input
    }

    public function testGetCodecExtensionDefaultsToMkaForUnknownCodec(): void
    {
        $this->assertSame('mka', $this->callPrivate('getCodecExtension', 'A_QUICKTIME'));
    }

    public function testGetEncoderMapsKnownCodecsAndNullsUnknown(): void
    {
        $this->assertSame('libmp3lame', $this->callPrivate('getEncoder', 'MP3'));
        $this->assertSame('libopus', $this->callPrivate('getEncoder', 'OPUS'));
        $this->assertSame('dca', $this->callPrivate('getEncoder', 'DTS'));
        $this->assertNull($this->callPrivate('getEncoder', 'A_QUICKTIME'));
    }

    // The track id, and the path derived from it

    // The -1 sentinel and the generated audio path were both
    // ungraded. The sentinel decided nothing any test looked at, and the path was
    // asserted nowhere at all.

    public function testATrackWithNoIdIsRejectedRatherThanTreatedAsTrackZero(): void
    {
        $data = ['tracks' => [['type' => 'audio', 'codec' => 'AAC', 'properties' => []]]];

        // -1 is the sentinel, and it must stay BELOW zero: a missing id read as track 0
        // extracts the first audio stream and calls it whichever track this was.
        $result = $this->provider->getTracks('/media/movie.mkv', $data); // @phpstan-ignore argument.type

        $this->assertTrue($result->isFailure());
    }

    public function testANegativeTrackIdIsRejectedToo(): void
    {
        $data = ['tracks' => [$this->track(id: -3, type: 'audio', codec: 'AAC')]];

        $this->assertTrue($this->provider->getTracks('/media/movie.mkv', $data)->isFailure());
    }

    public function testTrackZeroIsAValidIdAndIsAccepted(): void
    {
        $data = ['tracks' => [$this->track(id: 0, type: 'audio', codec: 'AAC')]];

        $this->assertTrue($this->provider->getTracks('/media/movie.mkv', $data)->isSuccess());
    }

    public function testAnUnparseableTrackIdIsRejectedRatherThanFallingBackToZero(): void
    {
        // Cast::toInt's own fallback must be below zero for the same reason the `??`
        // default is: a junk id read as 0 addresses the first audio stream.
        $data = ['tracks' => [['type' => 'audio', 'id' => 'not a number', 'codec' => 'AAC', 'properties' => []]]];

        $this->assertTrue($this->provider->getTracks('/media/movie.mkv', $data)->isFailure()); // @phpstan-ignore argument.type
    }

    // The remaining field mappings

    public function testTheDefaultsForEveryAbsentPropertyAreTheSafeOnes(): void
    {
        // A track that reports nothing at all: the flags must read false, the delay
        // exactly zero (a non-zero default would send every such track through the
        // pad-with-silence pass), and the codec id a placeholder rather than null.
        $data = ['tracks' => [$this->track(id: 0, type: 'audio', codec: 'AAC')]];

        /** @var AudioTrack[] $tracks */
        $tracks = $this->provider->getTracks('/media/movie.mkv', $data)->getValue();
        $t = $tracks[0];

        $this->assertFalse($t->isDefault());
        $this->assertFalse($t->isForced());
        $this->assertTrue($t->isEnabled());
        $this->assertFalse($t->isCommentary());
        $this->assertFalse($t->isHearingImpaired());
        $this->assertFalse($t->isVisualImpaired());
        $this->assertFalse($t->hasTextDescriptions());
        $this->assertNull($t->isOriginal());
        $this->assertSame(0.0, $t->getDelay());
        $this->assertSame('', $t->getBitrate());
        $this->assertSame('', $t->getChannels());
        $this->assertSame('', $t->getLanguage());
        $this->assertSame('', $t->getTitle());
    }

    public function testTheCodecIdIsCarriedThroughAndFallsBackToUnknown(): void
    {
        $withId = ['tracks' => [$this->track(id: 0, type: 'audio', codec: 'AAC')]];
        /** @var AudioTrack[] $tracks */
        $tracks = $this->provider->getTracks('/media/movie.mkv', $withId)->getValue();
        $this->assertSame('CODEC_ID', $tracks[0]->getCodecId());

        $withoutId = ['tracks' => [['type' => 'audio', 'id' => 0, 'codec' => 'AAC', 'properties' => []]]];
        /** @var AudioTrack[] $tracks */
        $tracks = $this->provider->getTracks('/media/movie.mkv', $withoutId)->getValue();
        $this->assertSame('Unknown', $tracks[0]->getCodecId());
    }

    public function testTheDelayIsNanosecondsDividedByExactlyOneBillion(): void
    {
        $data = ['tracks' => [
            $this->track(id: 0, type: 'audio', codec: 'AAC', properties: ['minimum_timestamp' => 1_500_000_000]),
        ]];

        /** @var AudioTrack[] $tracks */
        $tracks = $this->provider->getTracks('/media/movie.mkv', $data)->getValue();

        // ffmpeg is asked for exactly this many seconds of silence; a divisor off by
        // one shifts every padded track.
        $this->assertSame(1.5, $tracks[0]->getDelay());
    }

    public function testTheTrackIsGivenItsAudioFileNotLeftWithout(): void
    {
        $data = ['tracks' => [$this->track(id: 0, type: 'audio', codec: 'AAC')]];

        /** @var AudioTrack[] $tracks */
        $tracks = $this->provider->getTracks('/media/movie.mkv', $data)->getValue();

        // Every later step, extract, pad, embed, addresses the track through this.
        $this->assertNotNull($tracks[0]->getAudioFile());
    }

    public function testTheExtractedFilePathCarriesTheSourceNameTheTrackIdAndTheLanguage(): void
    {
        $captured = null;
        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createAudioFile')->willReturnCallback(
            function (string $path) use (&$captured): AudioFile {
                $captured = $path;
                return self::createStub(AudioFile::class);
            },
        );
        $this->rebuildWith($taskRunFileFactory);

        $data = ['tracks' => [
            $this->track(id: 2, type: 'audio', codec: 'AAC', properties: ['language_ietf' => 'en-US']),
        ]];
        $this->assertTrue($this->provider->getTracks('/media/Shows/Some Show - S01E01.mkv', $data)->isSuccess());

        // Every part of this name is load-bearing: the source name pairs the extract
        // with its video, the id says which stream it came from, and the language is
        // what the embed step reads back. It is also hidden (leading dot) and lands in
        // the temp dir, so a crashed run leaves nothing visible in the library.
        $this->assertSame($this->tempDir . '/scratch-77/.Some Show - S01E01_audio_track2_[en-US].aac', $captured);
    }

    public function testATrackWithNoLanguageIsNamedUndRatherThanLeavingABlankBracket(): void
    {
        $captured = null;
        $taskRunFileFactory = self::createStub(TaskRunFileFactory::class);
        $taskRunFileFactory->method('createAudioFile')->willReturnCallback(
            function (string $path) use (&$captured): AudioFile {
                $captured = $path;
                return self::createStub(AudioFile::class);
            },
        );
        $this->rebuildWith($taskRunFileFactory);

        $data = ['tracks' => [$this->track(id: 0, type: 'audio', codec: 'FLAC')]];
        $this->assertTrue($this->provider->getTracks('/media/movie.mkv', $data)->isSuccess());

        $this->assertSame($this->tempDir . '/scratch-77/.movie_audio_track0_[und].flac', $captured);
    }

    public function testTheEncoderLookupIsCaseInsensitive(): void
    {
        // mkvmerge reports codec names in whatever case the muxer wrote them.
        $this->assertSame('truehd', $this->callPrivate('getEncoder', 'trueHD'));
        $this->assertSame('eac3', $this->callPrivate('getEncoder', 'e-ac-3'));
    }

    // filterTracks

    public function testNoFilterAtAllKeepsEveryTrack(): void
    {
        // null is "no filtering", which is not the same as an empty filter set and not
        // the same as a filter nothing matches.
        $data = ['tracks' => [
            $this->track(id: 0, type: 'audio', codec: 'AAC'),
            $this->track(id: 1, type: 'audio', codec: 'FLAC'),
        ]];

        $this->assertCount(2, $this->provider->getTracks('/media/movie.mkv', $data, null)->getValue());
    }

    public function testAnEmptyFilterSetAlsoKeepsEveryTrack(): void
    {
        $data = ['tracks' => [
            $this->track(id: 0, type: 'audio', codec: 'AAC'),
            $this->track(id: 1, type: 'audio', codec: 'FLAC'),
        ]];

        $this->assertCount(2, $this->provider->getTracks('/media/movie.mkv', $data, [])->getValue());
    }

    public function testEveryFilterableFieldHasItsOwnGetter(): void
    {
        // Each entry of the key-to-getter map is a filter a caller can actually use; one
        // missing entry silently excludes every track instead of filtering on it.
        $data = ['tracks' => [
            $this->track(id: 3, type: 'audio', codec: 'FLAC', properties: [
                'language'      => 'fre',
                'track_name'    => 'Commentary',
                'audio_channels' => '2',
                'tag_bps'       => '96000',
                'default_track' => true,
                'forced_track'  => true,
            ]),
        ]];

        foreach ([
            'id'        => 3,
            'codec'     => 'FLAC',
            'bitrate'   => '96000',
            'channels'  => '2',
            'language'  => 'fre',
            'title'     => 'Commentary',
            'default'   => true,
            'force'     => true,
            'extension' => 'flac',
            'encoder'   => 'flac',
        ] as $key => $value) {
            $kept = $this->provider->getTracks('/media/movie.mkv', $data, [$key => $value])->getValue();
            $this->assertCount(1, $kept, 'filtering on ' . $key . ' dropped the matching track');
        }
    }

    public function testTheDelayFilterIsAGreaterThanZeroTestNotAnEqualityTest(): void
    {
        // `['delay' => true]` cannot mean "delay equals true"; it is the one filter key
        // whose value is a predicate rather than a value to match.
        $data = ['tracks' => [
            $this->track(id: 0, type: 'audio', codec: 'AAC', properties: ['minimum_timestamp' => 0]),
            $this->track(id: 1, type: 'audio', codec: 'AAC', properties: ['minimum_timestamp' => 500_000_000]),
        ]];

        $kept = $this->provider->getTracks('/media/movie.mkv', $data, ['delay' => true])->getValue();

        $this->assertCount(1, $kept);
        $this->assertSame(1, array_values($kept)[0]->getId());
    }

    public function testADelayFilterWithAValueOtherThanTrueIsAnEqualityTest(): void
    {
        // Only `['delay' => true]` is the predicate. `['delay' => 2.0]` means "the
        // track whose delay is exactly 2 seconds", and collapsing the two would make
        // every non-true delay filter select every delayed track.
        $data = ['tracks' => [
            $this->track(id: 0, type: 'audio', codec: 'AAC', properties: ['minimum_timestamp' => 2_000_000_000]),
            $this->track(id: 1, type: 'audio', codec: 'AAC', properties: ['minimum_timestamp' => 5_000_000_000]),
        ]];

        $kept = $this->provider->getTracks('/media/movie.mkv', $data, ['delay' => 2.0])->getValue();

        $this->assertCount(1, $kept);
        $this->assertSame(0, array_values($kept)[0]->getId());
    }

    public function testTwoFiltersMustBothMatch(): void
    {
        $data = ['tracks' => [
            $this->track(id: 0, type: 'audio', codec: 'AAC', properties: ['language' => 'eng']),
            $this->track(id: 1, type: 'audio', codec: 'FLAC', properties: ['language' => 'eng']),
        ]];

        $kept = $this->provider->getTracks('/media/movie.mkv', $data, ['language' => 'eng', 'codec' => 'FLAC'])->getValue();

        $this->assertCount(1, $kept);
        $this->assertSame(1, array_values($kept)[0]->getId());
    }

    // Helpers

    private function rebuildWith(TaskRunFileFactory $taskRunFileFactory): void
    {
        /** @var AudioTrackFactory&MockObject $trackFactory */
        $trackFactory = self::createStub(AudioTrackFactory::class);
        $trackFactory->method('create')->willReturnCallback(fn(): AudioTrack => new AudioTrack());

        $this->provider = new AudioTrackProvider(
            TempPathProviderFactory::under($this->tempDir, '77'),
            self::createStub(LoggerInterface::class),
            $trackFactory,
            $taskRunFileFactory,
        );
    }

    private function callPrivate(string $method, string $arg): mixed
    {
        $ref = new \ReflectionMethod(AudioTrackProvider::class, $method);
        return $ref->invoke($this->provider, $arg);
    }

    /**
     * @param array<string, string|int|bool> $properties
     * @return array{type: string, id: int, codec: string, codec_id: string, properties: array<string, string|int|bool>}
     */
    private function track(int $id, string $type, string $codec, array $properties = []): array
    {
        return [
            'type'       => $type,
            'id'         => $id,
            'codec'      => $codec,
            'codec_id'   => 'CODEC_ID',
            'properties' => $properties,
        ];
    }
}
