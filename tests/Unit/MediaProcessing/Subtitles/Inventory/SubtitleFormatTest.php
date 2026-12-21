<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubtitleFormatTest extends TestCase
{
    /** @return iterable<string, array{string|null, string|null, SubtitleFormat}> */
    public static function mediaInfoCases(): iterable
    {
        // The formats the reference library's text tracks hold, by count.
        yield 'matroska srt' => ['UTF-8', 'S_TEXT/UTF8', SubtitleFormat::Srt];
        yield 'ass' => ['ASS', 'S_TEXT/ASS', SubtitleFormat::Ass];
        yield 'pgs' => ['PGS', 'S_HDMV/PGS', SubtitleFormat::Pgs];
        yield 'vobsub' => ['VobSub', 'S_VOBSUB', SubtitleFormat::VobSub];
        yield 'subrip' => ['SubRip', null, SubtitleFormat::Srt];
        yield 'ssa' => ['SSA', null, SubtitleFormat::Ssa];
        yield 'dvb' => ['DVB Subtitle', null, SubtitleFormat::Dvb];
        yield 'mp4 text' => ['Timed Text', 'tx3g', SubtitleFormat::TimedText];
        yield 'webvtt by format' => ['WebVTT', null, SubtitleFormat::WebVtt];
        yield 'webvtt as ffmpeg writes it into a Matroska file' => ['D_WEBVTT/SUBTITLES', 'D_WEBVTT/SUBTITLES', SubtitleFormat::WebVtt];
        yield 'webvtt by codec' => ['S_TEXT/WEBVTT', null, SubtitleFormat::WebVtt];
        yield 'rle bitmap' => ['RLE', null, SubtitleFormat::Bitmap];
        yield 'closed captions' => ['EIA-608', null, SubtitleFormat::Other];
        yield 'nothing stored' => [null, null, SubtitleFormat::Other];
        yield 'codec when the format is unknown' => ['', 'webvtt', SubtitleFormat::WebVtt];
    }

    #[DataProvider('mediaInfoCases')]
    public function testReadsMediaInfoFormats(?string $format, ?string $codec, SubtitleFormat $expected): void
    {
        self::assertSame($expected, SubtitleFormat::fromMediaInfo($format, $codec));
    }

    public function testReadsFileExtensions(): void
    {
        self::assertSame(SubtitleFormat::Srt, SubtitleFormat::fromExtension('.SRT'));
        self::assertSame(SubtitleFormat::WebVtt, SubtitleFormat::fromExtension('vtt'));
        self::assertSame(SubtitleFormat::Pgs, SubtitleFormat::fromExtension('sup'));
        self::assertSame(SubtitleFormat::VobSub, SubtitleFormat::fromExtension('idx'));
        self::assertSame(SubtitleFormat::Other, SubtitleFormat::fromExtension('sub'));
    }

    public function testOnlyPictureFormatsAreImageBased(): void
    {
        $image = array_values(array_filter(SubtitleFormat::cases(), static fn(SubtitleFormat $format): bool => $format->isImageBased()));

        self::assertSame([SubtitleFormat::Pgs, SubtitleFormat::VobSub, SubtitleFormat::Dvb, SubtitleFormat::Bitmap], $image);
    }

    public function testEveryFormatHasALabel(): void
    {
        self::assertSame('SRT', SubtitleFormat::Srt->label());
        self::assertSame('Timed Text', SubtitleFormat::TimedText->label());
        foreach (SubtitleFormat::cases() as $format) {
            self::assertNotSame('', $format->label());
        }
    }

    public function testTheSidecarExtensionsCoverEveryReadableFormat(): void
    {
        foreach (['srt', 'ass', 'ssa', 'vtt', 'sup', 'idx', 'sub'] as $extension) {
            self::assertContains($extension, SubtitleFormat::EXTENSIONS);
        }
    }

    public function testEverySidecarExtensionHasOneFormatName(): void
    {
        self::assertSame(SubtitleFormat::EXTENSIONS, array_keys(SubtitleFormat::EXTENSION_NAMES));
        self::assertSame('SubRip', SubtitleFormat::EXTENSION_NAMES['srt']);
        foreach (SubtitleFormat::EXTENSION_NAMES as $name) {
            self::assertLessThanOrEqual(4, count(explode(' ', $name)), $name . ' is a name of at most four words.');
        }
    }

    public function testResolvesWrittenExtensionsWithCodecPrecedence(): void
    {
        self::assertSame('ass', SubtitleFormat::resolveExtension(' s_text/ssa ', 'SubRip'));
        self::assertSame('textst', SubtitleFormat::resolveExtension('S_HDMV/TEXTST'));
        self::assertSame('usf', SubtitleFormat::resolveExtension('S_TEXT/USF'));
        self::assertSame('', SubtitleFormat::resolveExtension('S_DVBSUB', ' DVB Subtitle '));
        self::assertSame('srt', SubtitleFormat::resolveExtension('', 'DVB Teletext'));
        self::assertSame('', SubtitleFormat::resolveExtension('S_DVBSUB'));
        self::assertSame('', SubtitleFormat::resolveExtension('', 'UTF-8'));
        self::assertSame('', SubtitleFormat::resolveExtension('unknown', null));
    }

    /** DVB subtitles are bitmaps, so no task writes one as a text sidecar. */
    public function testADvbTrackHasNoWrittenExtension(): void
    {
        self::assertSame(SubtitleFormat::Dvb, SubtitleFormat::fromMediaInfo('DVB Subtitle', 'S_DVBSUB'));
        self::assertSame('', SubtitleFormat::resolveExtension('', 'DVB Subtitle'));
        self::assertSame('', SubtitleFormat::Dvb->sidecarExtension());
    }

    public function testTheSidecarExtensionKeepsTrackNormalization(): void
    {
        $extensions = array_map(static fn(SubtitleFormat $format): string => $format->sidecarExtension(), SubtitleFormat::cases());

        self::assertSame(['srt', 'ass', 'ass', 'vtt', 'srt', 'sup', 'idx', '', '', ''], $extensions);
    }

    public function testTextIncludesSsaAndTimedTextButExcludesUnrecognizedFormats(): void
    {
        $text = array_values(array_filter(SubtitleFormat::cases(), static fn(SubtitleFormat $format): bool => $format->isText()));

        self::assertSame([SubtitleFormat::Srt, SubtitleFormat::Ass, SubtitleFormat::Ssa, SubtitleFormat::WebVtt, SubtitleFormat::TimedText], $text);
    }

    /** The cleaner reads and writes an SSA by the ASS rules, so Clean takes it with SRT and ASS. */
    public function testCleaningAcceptsSrtAssAndSsaSidecarsOnly(): void
    {
        $clean = array_values(array_filter(SubtitleFormat::cases(), static fn(SubtitleFormat $format): bool => $format->canClean()));

        self::assertSame([SubtitleFormat::Srt, SubtitleFormat::Ass, SubtitleFormat::Ssa], $clean);
        self::assertSame(['srt', 'ass', 'ssa'], SubtitleFormat::cleanableExtensions());
    }

    /** Convert Subtitle Files writes SRT to ASS, and ASS, SSA, and WebVTT to SRT, as an upload converts SSA. */
    public function testConversionTakesSsaToSrt(): void
    {
        self::assertSame([SubtitleFormat::Srt], SubtitleFormat::Ssa->convertsTo());
        self::assertSame(['ass', 'ssa', 'vtt'], SubtitleFormat::convertsToSrtExtensions());
        self::assertTrue(SubtitleFormat::Ssa->convertsToSrtOnUpload());
    }

    /** SSA is read and written by the ASS rules, because its events and override tags are those of ASS. */
    public function testEachTextFormatIsParsedByItsRule(): void
    {
        self::assertSame('ass', SubtitleFormat::Ssa->parsedAs());
        self::assertSame('ass', SubtitleFormat::Ass->parsedAs());
        self::assertSame('srt', SubtitleFormat::Srt->parsedAs());
        self::assertSame('vtt', SubtitleFormat::WebVtt->parsedAs());
        self::assertSame('', SubtitleFormat::Pgs->parsedAs());
    }

    public function testTrimmingAcceptsSrtAndAssSidecarsOnly(): void
    {
        $trim = array_values(array_filter(SubtitleFormat::cases(), static fn(SubtitleFormat $format): bool => $format->canTrim()));

        self::assertSame([SubtitleFormat::Srt, SubtitleFormat::Ass], $trim);
    }

    public function testFixingAcceptsSrtSidecarsOnly(): void
    {
        $fix = array_values(array_filter(SubtitleFormat::cases(), static fn(SubtitleFormat $format): bool => $format->canFix()));

        self::assertSame([SubtitleFormat::Srt], $fix);
    }

    public function testMp4EmbeddingAcceptsAllFourTextSidecarFormats(): void
    {
        $mp4 = array_values(array_filter(SubtitleFormat::cases(), static fn(SubtitleFormat $format): bool => $format->canEmbedInMp4()));

        self::assertSame([SubtitleFormat::Srt, SubtitleFormat::Ass, SubtitleFormat::Ssa, SubtitleFormat::WebVtt], $mp4);
    }

    public function testTheTextCacheAcceptsThreeWrittenFormats(): void
    {
        $cached = array_values(array_filter(SubtitleFormat::cases(), static fn(SubtitleFormat $format): bool => $format->canCacheText()));

        self::assertSame([SubtitleFormat::Srt, SubtitleFormat::Ass, SubtitleFormat::WebVtt], $cached);
    }

    public function testMatroskaExtractionExcludesTimedText(): void
    {
        $extracted = array_values(array_filter(SubtitleFormat::cases(), static fn(SubtitleFormat $format): bool => $format->canExtract()));

        self::assertSame([SubtitleFormat::Srt, SubtitleFormat::Ass, SubtitleFormat::Ssa, SubtitleFormat::WebVtt, SubtitleFormat::Pgs, SubtitleFormat::VobSub], $extracted);
    }

    public function testAssStylingAnalysisAcceptsTheNormalizedAssFormat(): void
    {
        $analyzed = array_values(array_filter(SubtitleFormat::cases(), static fn(SubtitleFormat $format): bool => $format->canAnalyzeAssStyling()));

        self::assertSame([SubtitleFormat::Ass], $analyzed);
    }

    public function testPreviewMimeTypesKeepSsaUnmapped(): void
    {
        $mimeTypes = array_map(static fn(SubtitleFormat $format): ?string => $format->previewMimeType(), SubtitleFormat::cases());

        self::assertSame(['text/plain; charset=UTF-8', 'text/plain; charset=UTF-8', null, 'text/plain; charset=UTF-8', null, null, null, null, null, null], $mimeTypes);
    }

    public function testCleaningDefaultsKeepTheirExtensionOrder(): void
    {
        self::assertSame(['srt', 'ass', 'ssa'], SubtitleFormat::cleanableExtensions());
    }

    public function testTrimmingDefaultsKeepTheirExtensionOrder(): void
    {
        self::assertSame(['srt', 'ass'], SubtitleFormat::trimmableExtensions());
    }

    public function testFixingDefaultsContainOnlySrt(): void
    {
        self::assertSame(['srt'], SubtitleFormat::fixableExtensions());
    }

    /** The codec ids for an extension are those resolveExtension() names by it, in any case. */
    public function testCodecIdsResolvingToAnExtension(): void
    {
        self::assertSame(
            ['S_TEXT/SSA', 'S_TEXT/ASS', 'S_SSA', 'S_ASS', 'S_TEXT/UTF8', 'S_TEXT/ASCII', 'TX3G', 'TEXT', 'MOV_TEXT'],
            SubtitleFormat::codecIdsResolvingTo(['SRT', ' ass ']),
        );
        self::assertSame(['S_HDMV/PGS'], SubtitleFormat::codecIdsResolvingTo(['sup']));
        self::assertSame(['S_HDMV/TEXTST'], SubtitleFormat::codecIdsResolvingTo(['textst']));
        self::assertSame([], SubtitleFormat::codecIdsResolvingTo(['ssa', 'smi']));
    }

    /** Every codec id one extension lists resolves back to that extension. */
    public function testEveryListedCodecIdResolvesToItsExtension(): void
    {
        foreach (['srt', 'ass', 'vtt', 'sup', 'idx', 'textst', 'ogg', 'usf'] as $extension) {
            $codecIds = SubtitleFormat::codecIdsResolvingTo([$extension]);
            self::assertNotSame([], $codecIds, $extension);
            foreach ($codecIds as $codecId) {
                self::assertSame($extension, SubtitleFormat::resolveExtension($codecId), $codecId);
            }
        }
    }
}
