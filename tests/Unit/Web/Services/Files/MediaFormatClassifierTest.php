<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Files;

use App\Web\Services\Files\MediaFormatClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaFormatClassifierTest extends TestCase
{
    private MediaFormatClassifier $classifier;

    protected function setUp(): void
    {
        $this->classifier = new MediaFormatClassifier();
    }

    // The contract, pinned independently of the constants.
    //
    // The `foreach (SELF::CONSTANT as ...)` tests below walk the very list they are
    // meant to police, so they can only ever prove that matching works for whatever
    // happens to be declared. Delete an entry and they still pass, with one less
    // iteration. These two data providers spell the required formats out as literals
    // so a removal fails the build, which is the regression that actually happens.

    /** @return iterable<string, array{string}> */
    public static function requiredTextSubtitleFormats(): iterable
    {
        yield 'SubRip' => ['SRT'];
        yield 'Advanced SubStation' => ['ASS'];
        yield 'SubStation Alpha' => ['SSA'];
        yield 'WebVTT' => ['WebVTT'];
        yield 'VTT' => ['VTT'];
        yield 'SubRip long name' => ['SubRip'];
        yield 'UTF-8 (mediainfo name for plain text)' => ['UTF-8'];
        // MP4 timed-text subtitles. These reach the player as any of three spellings
        // depending on whether mediainfo or ffprobe produced the string.
        yield 'MP4 timed text' => ['Timed Text'];
        yield 'MP4 tx3g atom' => ['tx3g'];
        yield 'ffmpeg mov_text' => ['mov_text'];
    }

    #[DataProvider('requiredTextSubtitleFormats')]
    public function testRequiredTextSubtitleFormatsAreRecognized(string $format): void
    {
        self::assertTrue(
            $this->classifier->isTextSubtitleFormat($format),
            "'$format' must stay extractable to VTT; dropping it makes those subtitles "
            . 'silently unsupported in the browser player.',
        );
    }

    /** @return iterable<string, array{string}> */
    public static function requiredCompatibleAudioCodecs(): iterable
    {
        yield 'AAC' => ['AAC'];
        yield 'MP3' => ['MP3'];
        yield 'MPEG Audio' => ['MPEG Audio'];
        yield 'Opus' => ['Opus'];
        yield 'Vorbis' => ['Vorbis'];
        yield 'FLAC' => ['FLAC'];
        yield 'PCM' => ['PCM'];
    }

    #[DataProvider('requiredCompatibleAudioCodecs')]
    public function testRequiredAudioCodecsStayDirectlyPlayable(string $codec): void
    {
        self::assertFalse(
            $this->classifier->isIncompatibleAudioFormat($codec),
            "'$codec' must stay browser-playable; dropping it forces needless transcoding.",
        );
    }

    // Audio format classification

    public function testAllowedAudioCodecsAreNotIncompatible(): void
    {
        foreach (MediaFormatClassifier::ALLOWED_AUDIO_CODECS as $codec) {
            self::assertFalse(
                $this->classifier->isIncompatibleAudioFormat($codec),
                "Expected '$codec' to be compatible.",
            );
        }
    }

    public function testSubstringMatchInAudioFormatReturnsCompatible(): void
    {
        // "AAC" appears inside "AAC LC"
        self::assertFalse($this->classifier->isIncompatibleAudioFormat('AAC LC'));
        // "MPEG Audio" appears inside "MPEG Audio Layer 3"
        self::assertFalse($this->classifier->isIncompatibleAudioFormat('MPEG Audio Layer 3'));
    }

    public function testUnknownAudioFormatsAreIncompatible(): void
    {
        self::assertTrue($this->classifier->isIncompatibleAudioFormat('DTS-HD Master Audio'));
        self::assertTrue($this->classifier->isIncompatibleAudioFormat('TrueHD'));
        self::assertTrue($this->classifier->isIncompatibleAudioFormat('AC-3'));
        self::assertTrue($this->classifier->isIncompatibleAudioFormat('Unknown Codec'));
    }

    public function testEmptyAudioFormatIsIncompatible(): void
    {
        self::assertTrue($this->classifier->isIncompatibleAudioFormat(''));
    }

    public function testCaseInsensitiveAudioFormatMatching(): void
    {
        self::assertFalse($this->classifier->isIncompatibleAudioFormat('aac'));
        self::assertFalse($this->classifier->isIncompatibleAudioFormat('mp3'));
        self::assertFalse($this->classifier->isIncompatibleAudioFormat('opus'));
    }

    // Subtitle format classification

    public function testTextSubtitleFormatsAreTextBased(): void
    {
        foreach (MediaFormatClassifier::TEXT_SUBTITLE_FORMATS as $format) {
            self::assertTrue(
                $this->classifier->isTextSubtitleFormat($format),
                "Expected '$format' to be text-based.",
            );
        }
    }

    public function testSubstringMatchInSubtitleFormatReturnsTextBased(): void
    {
        // "SRT" appears inside "SubRip/SRT"
        self::assertTrue($this->classifier->isTextSubtitleFormat('SubRip/SRT'));
        // "ASS" appears inside "Advanced SubStation Alpha"
        self::assertTrue($this->classifier->isTextSubtitleFormat('Advanced SubStation Alpha'));
    }

    public function testBitmapSubtitleFormatsAreNotTextBased(): void
    {
        self::assertFalse($this->classifier->isTextSubtitleFormat('PGS'));
        self::assertFalse($this->classifier->isTextSubtitleFormat('VobSub'));
        self::assertFalse($this->classifier->isTextSubtitleFormat('DVD_SUBTITLE'));
        self::assertFalse($this->classifier->isTextSubtitleFormat('HDMV PGS'));
    }

    public function testEmptySubtitleFormatIsNotTextBased(): void
    {
        self::assertFalse($this->classifier->isTextSubtitleFormat(''));
    }

    public function testCaseInsensitiveSubtitleFormatMatching(): void
    {
        self::assertTrue($this->classifier->isTextSubtitleFormat('srt'));
        self::assertTrue($this->classifier->isTextSubtitleFormat('ass'));
        self::assertTrue($this->classifier->isTextSubtitleFormat('webvtt'));
    }

    // browserVideoMimeType()

    /**
     * The probe type the client puts to MediaSource.isTypeSupported().
     *
     * Bit depth is the part worth pinning: HEVC Main and Main 10 are separate profiles
     * with separate hardware support, and asking about the wrong one is what would make
     * a 10-bit library report "playable" on a machine that cannot play a frame of it.
     */
    public function testHevcIsProbedAtTheProfileItsBitDepthImplies(): void
    {
        self::assertSame(
            'video/mp4; codecs="hvc1.2.4.L120.B0"',
            $this->classifier->browserVideoMimeType('HEVC', 'Main 10', 10),
        );
        self::assertSame(
            'video/mp4; codecs="hvc1.1.6.L93.B0"',
            $this->classifier->browserVideoMimeType('HEVC', 'Main', 8),
        );
    }

    /** A profile saying "Main 10" is believed even when no bit depth was recorded. */
    public function testTheProfileAloneCanEstablishTenBit(): void
    {
        self::assertSame(
            'video/mp4; codecs="hvc1.2.4.L120.B0"',
            $this->classifier->browserVideoMimeType('HEVC', 'Main 10', null),
        );
    }

    /** A bit depth with no profile can also establish ten bit. */
    public function testTheBitDepthAloneCanEstablishTenBit(): void
    {
        self::assertSame(
            'video/mp4; codecs="hvc1.2.4.L120.B0"',
            $this->classifier->browserVideoMimeType('HEVC', null, 10),
        );
    }

    /** The spellings mediainfo actually emits for the same codec. */
    public function testCodecNameSpellingsAreAllRecognized(): void
    {
        foreach (['HEVC', 'hevc', 'H.265', 'H265'] as $spelling) {
            self::assertStringContainsString('hvc1', (string) $this->classifier->browserVideoMimeType($spelling, null, 8), $spelling);
        }
        foreach (['AVC', 'avc', 'H.264', 'H264'] as $spelling) {
            self::assertStringContainsString('avc1', (string) $this->classifier->browserVideoMimeType($spelling, null, 8), $spelling);
        }
    }

    public function testTheOtherModernCodecsGetTheirOwnTypes(): void
    {
        self::assertStringContainsString('av01', (string) $this->classifier->browserVideoMimeType('AV1', null, 8));
        self::assertStringContainsString('vp09', (string) $this->classifier->browserVideoMimeType('VP9', null, 8));
        self::assertSame('video/webm; codecs="vp8"', $this->classifier->browserVideoMimeType('VP8', null, 8));
    }

    /**
     * Null is no opinion, not unplayable.
     *
     * The client reads a null as assume it plays and change nothing, so a codec only
     * belongs here when guessing would be worse than the status quo: a format string
     * nothing can identify, or a raw container codec ID that leaked through in place of
     * one. `V_QUICKTIME` is the real example. 9 files in the reference library carry it,
     * and what is actually inside them is anyone's guess.
     */
    public function testAnUnidentifiableCodecYieldsNoOpinion(): void
    {
        self::assertNull($this->classifier->browserVideoMimeType(null));
        self::assertNull($this->classifier->browserVideoMimeType(''));
        self::assertNull($this->classifier->browserVideoMimeType('   '));
        self::assertNull($this->classifier->browserVideoMimeType('V_QUICKTIME'));
    }

    /**
     * A codec that is known and known to be undecodable must be named, not nulled.
     *
     * No browser implements MPEG-4 Visual, MPEG-1/2 video or VC-1 in Media Source
     * Extensions. Returning null for them means no opinion, which the client reads as
     * assume it plays, so the file is stream-copied and dies with `Shaka Error 4032`
     * on a file that has a working fallback. Naming them earns a truthful no from the
     * probe and the H.264 re-encode that follows it. Being wrong this way costs one
     * encode of a file that would have played. Being wrong the other way costs the
     * file entirely.
     */
    public function testACodecNoBrowserCanDecodeIsNamedSoTheProbeCanRefuseIt(): void
    {
        // Real format strings from the reference library: 4 files "MPEG Video", 1 "VC-1".
        self::assertSame('video/mp4; codecs="mp4v.61"', $this->classifier->browserVideoMimeType('MPEG Video'));
        self::assertSame('video/mp4; codecs="vc-1"', $this->classifier->browserVideoMimeType('VC-1'));
        self::assertSame('video/mp4; codecs="mp4v.20.9"', $this->classifier->browserVideoMimeType('MPEG-4 Visual'));

        // The DivX/Xvid era spells itself several ways.
        foreach (['XviD', 'DivX', 'mpeg-4 visual'] as $spelling) {
            self::assertSame(
                'video/mp4; codecs="mp4v.20.9"',
                $this->classifier->browserVideoMimeType($spelling),
                $spelling,
            );
        }
    }

    /**
     * Theora is named so the player offers the H.264 conversion. Chrome and Edge 157 played
     * an Ogg Theora clip's sound over a black picture, Firefox 160 refused it, and HLS cannot
     * carry Theora, so no opinion left it black in all three.
     */
    public function testTheoraIsNamedSoThePlayerConvertsIt(): void
    {
        self::assertSame('video/ogg; codecs="theora"', $this->classifier->browserVideoMimeType('Theora'));
    }

    /**
     * "MPEG-4 Visual" contains "MPEG", and a plainer MPEG check placed first would claim
     * it, handing a DivX file the MPEG-2 object type. Both are refused by every
     * browser, so nothing visibly breaks. It would simply be wrong, and would stay
     * wrong. The order is the only thing keeping them apart, so it is pinned here.
     */
    public function testMpeg4VisualIsNotSwallowedByTheMpegVideoCheck(): void
    {
        self::assertSame('video/mp4; codecs="mp4v.20.9"', $this->classifier->browserVideoMimeType('MPEG-4 Visual'));
        self::assertNotSame(
            $this->classifier->browserVideoMimeType('MPEG Video'),
            $this->classifier->browserVideoMimeType('MPEG-4 Visual'),
        );
    }

    /**
     * H.264 is "MPEG-4 Part 10" in some vocabularies and must not land in the Part 2
     * bucket. Mistaking the codec every browser decodes for the one none of them do
     * would put a needless live encode on the majority of a library.
     */
    public function testAvcIsNeverMistakenForMpeg4Visual(): void
    {
        foreach (['AVC', 'H.264', 'MPEG-4 AVC'] as $spelling) {
            self::assertStringContainsString(
                'avc1',
                (string) $this->classifier->browserVideoMimeType($spelling, null, 8),
                $spelling,
            );
        }
    }
}
