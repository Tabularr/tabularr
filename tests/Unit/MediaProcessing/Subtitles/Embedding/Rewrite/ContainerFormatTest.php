<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Embedding\Rewrite;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContainerFormatTest extends TestCase
{
    /** @return iterable<string, array{string, ?ContainerFormat}> */
    public static function extensions(): iterable
    {
        yield 'matroska' => ['mkv', ContainerFormat::Matroska];
        yield 'matroska upper case' => ['MKV', ContainerFormat::Matroska];
        yield 'mp4' => ['mp4', ContainerFormat::Mp4];
        yield 'm4v' => ['m4v', ContainerFormat::Mp4];
        yield 'mov' => ['mov', ContainerFormat::Mp4];
        yield 'avi is refused' => ['avi', null];
        yield 'transport stream is refused' => ['ts', null];
        yield 'webm is refused' => ['webm', null];
    }

    #[DataProvider('extensions')]
    public function testTheExtensionDecidesTheFormat(string $extension, ?ContainerFormat $expected): void
    {
        $this->assertSame($expected, ContainerFormat::fromExtension($extension));
    }

    /** The list a video task defaults to is exactly the extensions the rewrite accepts. */
    public function testEveryListedExtensionIsAContainerTheRewriteWrites(): void
    {
        foreach (ContainerFormat::EXTENSIONS as $extension) {
            $this->assertNotNull(ContainerFormat::fromExtension($extension), $extension);
        }
        $this->assertSame(['mkv', 'mp4', 'm4v', 'mov'], ContainerFormat::EXTENSIONS);
    }

    public function testTheMuxerFollowsTheExtension(): void
    {
        $this->assertNull(ContainerFormat::Matroska->ffmpegMuxer('mkv'));
        $this->assertSame('mp4', ContainerFormat::Mp4->ffmpegMuxer('m4v'));
        $this->assertSame('mp4', ContainerFormat::Mp4->ffmpegMuxer('MP4'));
        $this->assertSame('mov', ContainerFormat::Mp4->ffmpegMuxer('mov'));
    }
}
