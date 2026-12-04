<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Library\Extensions\ExtensionGroupDefaults;
use App\Web\Http\MimeTypes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MimeTypesTest extends TestCase
{
    //  Image formats

    public function testForExtensionJpgReturnsImageJpeg(): void
    {
        self::assertSame('image/jpeg', MimeTypes::forExtension('jpg'));
        self::assertSame('image/jpeg', MimeTypes::forExtension('jpeg'));
    }

    public function testForExtensionPngReturnsImagePng(): void
    {
        self::assertSame('image/png', MimeTypes::forExtension('png'));
    }

    public function testForExtensionWebpReturnsImageWebp(): void
    {
        self::assertSame('image/webp', MimeTypes::forExtension('webp'));
    }

    public function testForExtensionGifReturnsImageGif(): void
    {
        self::assertSame('image/gif', MimeTypes::forExtension('gif'));
    }

    public function testForExtensionBmpReturnsImageBmp(): void
    {
        self::assertSame('image/bmp', MimeTypes::forExtension('bmp'));
    }

    public function testForExtensionTiffReturnsImageTiff(): void
    {
        self::assertSame('image/tiff', MimeTypes::forExtension('tiff'));
        self::assertSame('image/tiff', MimeTypes::forExtension('tif'));
    }

    //  Video formats

    public function testForExtensionMp4ReturnsVideoMp4(): void
    {
        self::assertSame('video/mp4', MimeTypes::forExtension('mp4'));
        self::assertSame('video/mp4', MimeTypes::forExtension('m4v'));
    }

    public function testForExtensionMkvReturnsVideoMatroska(): void
    {
        self::assertSame('video/x-matroska', MimeTypes::forExtension('mkv'));
    }

    public function testForExtensionWebmReturnsVideoWebm(): void
    {
        self::assertSame('video/webm', MimeTypes::forExtension('webm'));
    }

    public function testForExtensionAviReturnsVideoAvi(): void
    {
        self::assertSame('video/x-msvideo', MimeTypes::forExtension('avi'));
    }

    public function testForExtensionMovReturnsVideoQuicktime(): void
    {
        self::assertSame('video/quicktime', MimeTypes::forExtension('mov'));
    }

    /**
     * Every extension in the built-in video group names a video type. The player asks the
     * browser about this type before it plays the raw file, and every browser refuses
     * application/octet-stream, so an F4V would take an HLS remux it does not need.
     */
    public function testEveryBuiltInVideoExtensionNamesAVideoType(): void
    {
        foreach (ExtensionGroupDefaults::BUILT_IN_GROUPS['video'] as $extension) {
            $type = MimeTypes::forExtension($extension);
            self::assertTrue(str_starts_with($type, 'video/') || $type === 'application/vnd.rn-realmedia', $extension . ' answers ' . $type);
        }
        self::assertSame(['video/3gpp', 'video/mp4', 'video/ogg', 'video/mp2t'], [
            MimeTypes::forExtension('3gp'), MimeTypes::forExtension('f4v'), MimeTypes::forExtension('ogv'), MimeTypes::forExtension('m2ts'),
        ]);
    }

    /**
     * An `.mp2` is MPEG-1 Audio Layer II far more often than an MPEG-2 video, so it is served
     * as MPEG audio, as the audio group files it, and names no container to the player.
     */
    public function testAnMp2IsMpegAudio(): void
    {
        self::assertSame(['audio/mpeg', 'video/mpeg'], [MimeTypes::forExtension('mp2'), MimeTypes::forExtension('m2v')]);
        self::assertContains('mp2', ExtensionGroupDefaults::BUILT_IN_GROUPS['audio']);
        self::assertNotContains('mp2', ExtensionGroupDefaults::BUILT_IN_GROUPS['video']);
    }

    //  Text formats

    public function testForExtensionTextFormatsReturnUtf8TextPlain(): void
    {
        self::assertSame('text/plain; charset=UTF-8', MimeTypes::forExtension('srt'));
        self::assertSame('text/plain; charset=UTF-8', MimeTypes::forExtension('ass'));
        self::assertSame('text/plain; charset=UTF-8', MimeTypes::forExtension('vtt'));
        self::assertSame('text/plain; charset=UTF-8', MimeTypes::forExtension('nfo'));
        self::assertSame('text/plain; charset=UTF-8', MimeTypes::forExtension('txt'));
        self::assertSame('text/plain; charset=UTF-8', MimeTypes::forExtension('log'));
    }

    public function testForExtensionJsonReturnsApplicationJson(): void
    {
        self::assertSame('application/json; charset=UTF-8', MimeTypes::forExtension('json'));
    }

    public function testForExtensionXmlReturnsTextXml(): void
    {
        self::assertSame('text/xml; charset=UTF-8', MimeTypes::forExtension('xml'));
    }

    //  Audio formats

    /**
     * Every audio arm, one case each.
     *
     * The image, video and text blocks above were asserted and the entire audio block
     * was not. Eighteen arms that could each be changed or deleted with this file
     * still green. Audio preview streaming is exactly what they serve, and a wrong
     * type there is a player that silently refuses to play.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function audioExtensionProvider(): iterable
    {
        yield 'mp3'    => ['mp3', 'audio/mpeg'];
        yield 'flac'   => ['flac', 'audio/flac'];
        yield 'aac'    => ['aac', 'audio/aac'];
        yield 'ogg'    => ['ogg', 'audio/ogg'];
        yield 'oga'    => ['oga', 'audio/ogg'];
        yield 'opus'   => ['opus', 'audio/opus'];
        yield 'wav'    => ['wav', 'audio/wav'];
        yield 'aiff'   => ['aiff', 'audio/x-aiff'];
        yield 'aif'    => ['aif', 'audio/x-aiff'];
        yield 'm4a'    => ['m4a', 'audio/mp4'];
        yield 'alac'   => ['alac', 'audio/mp4'];
        yield 'wma'    => ['wma', 'audio/x-ms-wma'];
        yield 'mka'    => ['mka', 'audio/x-matroska'];
        yield 'ra'     => ['ra', 'audio/x-pn-realaudio'];
        yield 'dts'    => ['dts', 'audio/vnd.dts'];
        yield 'ac3'    => ['ac3', 'audio/ac3'];
        yield 'eac3'   => ['eac3', 'audio/eac3'];
        yield 'truehd' => ['truehd', 'audio/truehd'];
    }

    #[DataProvider('audioExtensionProvider')]
    public function testAudioExtensions(string $ext, string $expected): void
    {
        self::assertSame($expected, MimeTypes::forExtension($ext));
    }

    /** `mka` is Matroska audio, not the `mkv` video type. The two must not collapse. */
    public function testMatroskaAudioAndVideoAreDistinct(): void
    {
        self::assertNotSame(MimeTypes::forExtension('mkv'), MimeTypes::forExtension('mka'));
    }

    //  Unknown formats

    public function testForExtensionUnknownReturnsOctetStream(): void
    {
        self::assertSame('application/octet-stream', MimeTypes::forExtension('exe'));
        self::assertSame('application/octet-stream', MimeTypes::forExtension('bin'));
        self::assertSame('application/octet-stream', MimeTypes::forExtension(''));
        self::assertSame('application/octet-stream', MimeTypes::forExtension('somethingrandom'));
    }
}
