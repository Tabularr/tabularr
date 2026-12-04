<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ExternalTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExternalToolContractTest extends TestCase
{
    /** @return iterable<string, array{ExternalTool, string, string, bool}> */
    public static function downloadProjects(): iterable
    {
        yield 'ffmpeg' => [ExternalTool::Ffmpeg, 'FFmpeg', 'https://ffmpeg.org/download.html', false];
        yield 'ffprobe' => [ExternalTool::Ffprobe, 'FFmpeg', 'https://ffmpeg.org/download.html', false];
        yield 'mediainfo' => [ExternalTool::MediaInfo, 'MediaInfo', 'https://mediaarea.net/en/MediaInfo/Download', false];
        yield 'mkvmerge' => [ExternalTool::MkvMerge, 'MKVToolNix', 'https://mkvtoolnix.download/downloads.html', true];
        yield 'mkvextract' => [ExternalTool::MkvExtract, 'MKVToolNix', 'https://mkvtoolnix.download/downloads.html', true];
        yield 'mkvpropedit' => [ExternalTool::MkvPropEdit, 'MKVToolNix', 'https://mkvtoolnix.download/downloads.html', true];
    }

    #[DataProvider('downloadProjects')]
    public function testEveryToolNamesItsDownloadProjectAndExitCodeFamily(ExternalTool $tool, string $project, string $url, bool $mkvToolNix): void
    {
        self::assertSame($project, $tool->downloadProjectLabel());
        self::assertSame($url, $tool->downloadUrl());
        self::assertSame($mkvToolNix, $tool->isMkvToolNix());
    }

    public function testCommandRecognitionIgnoresCaseAndUnwrapsAnUnclosedLeadingQuote(): void
    {
        self::assertSame(ExternalTool::MediaInfo, ExternalTool::fromCommand('MEDIAINFO --Version'));
        self::assertSame(ExternalTool::Ffmpeg, ExternalTool::fromCommand("'ffmpeg"));
        self::assertSame(ExternalTool::Ffprobe, ExternalTool::fromCommand('"ffprobe'));
    }
}
