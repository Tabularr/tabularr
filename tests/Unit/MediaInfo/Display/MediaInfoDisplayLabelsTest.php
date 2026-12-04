<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Display;

use App\MediaInfo\Display\MediaInfoDisplayLabels;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Locks the friendly-label map and the two properties everything else depends on:
 * an unrecognized value passes through UNCHANGED (so an incomplete map degrades to raw
 * mediainfo text, never to a wrong name), and {@see MediaInfoDisplayLabels::reverse()}
 * always round-trips back to the label it was asked about (so a filter or a stats link
 * written against a display name finds every raw value shown under it).
 *
 * The pass-through cases below are real values from the production library that must NOT
 * be renamed. The project rejects cosmetic renames of names that are already correct.
 */
final class MediaInfoDisplayLabelsTest extends TestCase
{
    public function testMatroskaSrtSubtitlesAreLabeledSrtRatherThanTheirEncoding(): void
    {
        self::assertSame('SRT', MediaInfoDisplayLabels::label('text', 'UTF-8'));
    }

    public function testExternalSubripCollapsesOntoTheSameSrtLabel(): void
    {
        self::assertSame('SRT', MediaInfoDisplayLabels::label('text', 'SubRip'));
    }

    public function testLeakedCodecIdsAreLabeledWithTheirFormatName(): void
    {
        self::assertSame('WebVTT', MediaInfoDisplayLabels::label('text', 'S_TEXT/WEBVTT'));
        self::assertSame('MJPEG', MediaInfoDisplayLabels::label('video', 'V_MJPEG'));
        self::assertSame('QuickTime', MediaInfoDisplayLabels::label('video', 'V_QUICKTIME'));
    }

    public function testSpecNamesAreLabeledWithTheirCommonName(): void
    {
        self::assertSame('TrueHD', MediaInfoDisplayLabels::label('audio', 'MLP FBA'));
        self::assertSame('DTS Express', MediaInfoDisplayLabels::label('audio', 'DTS LBR'));
    }

    public function testMpegAudioResolvesTheLayerFromTheFormatProfile(): void
    {
        self::assertSame('MP3', MediaInfoDisplayLabels::label('audio', 'MPEG Audio', 'Layer 3'));
        self::assertSame('MP2', MediaInfoDisplayLabels::label('audio', 'MPEG Audio', 'Layer 2'));
        self::assertSame('MP1', MediaInfoDisplayLabels::label('audio', 'MPEG Audio', 'Layer 1'));
    }

    /**
     * Guessing a layer would be a lie; two production rows really do carry a NULL profile.
     */
    public function testMpegAudioWithoutAUsableProfileKeepsTheRawFormat(): void
    {
        self::assertSame('MPEG Audio', MediaInfoDisplayLabels::label('audio', 'MPEG Audio'));
        self::assertSame('MPEG Audio', MediaInfoDisplayLabels::label('audio', 'MPEG Audio', null));
        self::assertSame('MPEG Audio', MediaInfoDisplayLabels::label('audio', 'MPEG Audio', ''));
        self::assertSame('MPEG Audio', MediaInfoDisplayLabels::label('audio', 'MPEG Audio', 'Layer 9'));
    }

    public function testFormatProfileIsMatchedAfterTrimming(): void
    {
        self::assertSame('MP3', MediaInfoDisplayLabels::label('audio', 'MPEG Audio', ' Layer 3 '));
    }

    /**
     * A profile on a format with no layer rule must never leak into the result.
     */
    public function testFormatProfileIsIgnoredForFormatsWithoutALayerRule(): void
    {
        self::assertSame('AAC', MediaInfoDisplayLabels::label('audio', 'AAC', 'LC'));
        self::assertSame('HEVC', MediaInfoDisplayLabels::label('video', 'HEVC', 'Main 10'));
    }

    /**
     * @return list<array{string, string}>
     */
    public static function untranslatedFormatProvider(): array
    {
        return [
            // Already-correct names that are deliberately not renamed.
            ['audio', 'AAC'], ['audio', 'Opus'], ['audio', 'FLAC'], ['audio', 'E-AC-3'],
            ['audio', 'AC-3'], ['audio', 'DTS'], ['audio', 'Vorbis'], ['audio', 'ALAC'],
            ['audio', 'PCM'], ['audio', 'WMA'], ['audio', 'WavPack'], ["audio", "Monkey's Audio"],
            ['video', 'HEVC'], ['video', 'AVC'], ['video', 'AV1'], ['video', 'VP9'],
            ['video', 'VC-1'], ['video', 'PNG'], ['video', 'MPEG Video'],
            ['text', 'ASS'], ['text', 'SSA'], ['text', 'PGS'], ['text', 'VobSub'],
            ['text', 'DVB Subtitle'], ['text', 'Timed Text'], ['text', 'EIA-608'], ['text', 'RLE'],
            // Never-before-seen values from some other user's library.
            ['audio', 'Some Future Codec'], ['video', 'Zzz'], ['text', 'Whatever'],
        ];
    }

    #[DataProvider('untranslatedFormatProvider')]
    public function testUnmappedFormatsPassThroughUnchanged(string $kind, string $format): void
    {
        self::assertSame($format, MediaInfoDisplayLabels::label($kind, $format));
    }

    public function testContainerFormatsAreNeverTranslated(): void
    {
        // `general` has no table at all. Matroska/MPEG-4/Wave stay as mediainfo reports them.
        self::assertSame('Matroska', MediaInfoDisplayLabels::label('general', 'Matroska'));
        self::assertSame('MPEG-4', MediaInfoDisplayLabels::label('general', 'MPEG-4'));
        self::assertSame('UTF-8', MediaInfoDisplayLabels::label('general', 'UTF-8'));
    }

    public function testNullAndEmptyFormatsAreLeftAlone(): void
    {
        self::assertNull(MediaInfoDisplayLabels::label('text', null));
        self::assertSame('', MediaInfoDisplayLabels::label('text', ''));
    }

    public function testReverseFindsEveryRawFormatBehindADisplayLabel(): void
    {
        $reverse = MediaInfoDisplayLabels::reverse('text', 'SRT');

        self::assertEqualsCanonicalizing(['SRT', 'UTF-8', 'SubRip'], $reverse['formats']);
        self::assertSame([], $reverse['profiled']);
    }

    /**
     * MP3 must not sweep in the MP2/MP1 tracks that share the format "MPEG Audio", so the
     * layer rule reverses into a format+profile pair, not a bare format match.
     */
    public function testReverseOfALayerLabelCarriesTheProfilePair(): void
    {
        $reverse = MediaInfoDisplayLabels::reverse('audio', 'MP3');

        self::assertSame(['MP3'], $reverse['formats']);
        self::assertSame([['format' => 'MPEG Audio', 'profile' => 'Layer 3']], $reverse['profiled']);
    }

    public function testReverseOfAnUnmappedValueIsJustItself(): void
    {
        $reverse = MediaInfoDisplayLabels::reverse('audio', 'AAC');

        self::assertSame(['AAC'], $reverse['formats']);
        self::assertSame([], $reverse['profiled']);
    }

    /**
     * Asking about a raw value must not drag in its siblings: filtering the literal
     * mediainfo value "UTF-8" stays exact, even though it displays as SRT.
     */
    public function testReverseOfARawValueDoesNotExpandToItsLabelSiblings(): void
    {
        $reverse = MediaInfoDisplayLabels::reverse('text', 'UTF-8');

        self::assertSame(['UTF-8'], $reverse['formats']);
    }

    /**
     * The property the filter layer relies on: everything reverse() hands back really does
     * display as the label it was asked about.
     */
    public function testReverseRoundTripsThroughLabelForEveryEntry(): void
    {
        foreach (MediaInfoDisplayLabels::entries() as $entry) {
            $reverse = MediaInfoDisplayLabels::reverse($entry['kind'], $entry['to']);

            foreach ($reverse['formats'] as $rawFormat) {
                if ($rawFormat === $entry['to']) {
                    continue;   // the label itself is always included, and may not be a stored value
                }
                self::assertSame(
                    $entry['to'],
                    MediaInfoDisplayLabels::label($entry['kind'], $rawFormat),
                    sprintf('%s/%s should display as %s', $entry['kind'], $rawFormat, $entry['to']),
                );
            }

            foreach ($reverse['profiled'] as $pair) {
                self::assertSame(
                    $entry['to'],
                    MediaInfoDisplayLabels::label($entry['kind'], $pair['format'], $pair['profile']),
                    sprintf('%s/%s (%s) should display as %s', $entry['kind'], $pair['format'], $pair['profile'], $entry['to']),
                );
            }
        }
    }

    /**
     * The settings disclosure renders from entries() alone, so it must cover BOTH tables.
     * A conditional rule that never reached the reference list would be an undocumented
     * translation.
     */
    public function testEntriesCoverStaticAndConditionalRulesAlike(): void
    {
        $entries = MediaInfoDisplayLabels::entries();
        $pairs = array_map(static fn(array $e): string => $e['kind'] . '|' . $e['from'] . '|' . $e['to'], $entries);

        self::assertContains('text|UTF-8|SRT', $pairs);
        self::assertContains('text|SubRip|SRT', $pairs);
        self::assertContains('text|S_TEXT/WEBVTT|WebVTT', $pairs);
        self::assertContains('video|V_MJPEG|MJPEG', $pairs);
        self::assertContains('video|V_QUICKTIME|QuickTime', $pairs);
        self::assertContains('audio|MLP FBA|TrueHD', $pairs);
        self::assertContains('audio|DTS LBR|DTS Express', $pairs);
        self::assertContains('audio|MPEG Audio (Layer 3)|MP3', $pairs);
        self::assertContains('audio|MPEG Audio (Layer 2)|MP2', $pairs);
        self::assertContains('audio|MPEG Audio (Layer 1)|MP1', $pairs);
        self::assertCount(10, $entries);
    }

    public function testEntriesOnlyNameStreamKindsThatHaveATable(): void
    {
        foreach (MediaInfoDisplayLabels::entries() as $entry) {
            self::assertContains($entry['kind'], MediaInfoDisplayLabels::KINDS);
        }
    }

    public function testOnlyTheFormatColumnIsTranslatable(): void
    {
        self::assertTrue(MediaInfoDisplayLabels::translates('audio', 'format'));
        self::assertTrue(MediaInfoDisplayLabels::translates('text', 'format'));
        self::assertTrue(MediaInfoDisplayLabels::translates('video', 'format'));
        // Commercial name is a separate, already-friendly fact; codec_id is raw provenance.
        self::assertFalse(MediaInfoDisplayLabels::translates('audio', 'format_commercial_if_any'));
        self::assertFalse(MediaInfoDisplayLabels::translates('audio', 'codec_id'));
        self::assertFalse(MediaInfoDisplayLabels::translates('general', 'format'));
    }
}
