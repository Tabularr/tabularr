<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ExternalTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `fromCommand()`. The replacement for the `str_starts_with($command, 'mediainfo')`
 * checks that decided two behaviors inside {@see \App\Core\Process\CommandRunner}.
 *
 * Those checks were correct only while every command began with a bare binary name.
 * The whole point of `tools.*_path` is that it no longer does, so the cases below are
 * the shapes a configured path actually produces: an absolute POSIX path, a Windows
 * path with `.exe`, and. The one a naive `basename()` gets wrong. A quoted path with
 * a space in it, which is what `C:\Program Files\…` gives you.
 */
final class ExternalToolTest extends TestCase
{
    /** @return list<array{string, ExternalTool|null, string}> */
    public static function commands(): array
    {
        return [
            ['mediainfo --Output=JSON /a.mkv', ExternalTool::MediaInfo, 'bare name, as shipped'],
            ['/opt/bin/mediainfo --Output=JSON /a.mkv', ExternalTool::MediaInfo, 'absolute POSIX path'],
            ["'/opt/my tools/mediainfo' --Output=JSON", ExternalTool::MediaInfo, 'POSIX path quoted for a space'],
            ['"C:\\Program Files\\MediaInfo\\mediainfo.exe" --Output=JSON', ExternalTool::MediaInfo, 'Windows path, quoted, .exe'],
            ['C:/tools/ffmpeg.EXE -i in.mkv', ExternalTool::Ffmpeg, 'extension case is not significant'],
            ['mkvmerge -o out.mkv', ExternalTool::MkvMerge, 'bare mkvmerge'],
            ['D:\\bin\\mkvpropedit.exe --add-track-statistics-tags', ExternalTool::MkvPropEdit, 'backslash separators'],
            ['ffprobe', ExternalTool::Ffprobe, 'program with no arguments'],
            ['  ffmpeg -i in.mkv', ExternalTool::Ffmpeg, 'leading whitespace'],
            ['echo hello', null, 'not one of ours'],
            ['', null, 'empty'],
            ['   ', null, 'whitespace only'],
            ['/opt/bin/mediainfotool -x', null, 'a longer name that merely starts the same'],
        ];
    }

    #[DataProvider('commands')]
    public function testIdentifiesTheProgramAcrossEveryShapeAConfiguredPathProduces(
        string        $command,
        ?ExternalTool $expected,
        string        $why,
    ): void {
        self::assertSame($expected, ExternalTool::fromCommand($command), $why);
    }

    /**
     * A wrapper in front of the binary reports the wrapper.
     *
     * This is the honest answer rather than a limitation to work around: `timeout` is
     * what the OS executes, and the mediainfo batch command built for POSIX really is a
     * `timeout`/`sh` invocation. A caller that wants "which tool is in here somewhere"
     * is asking a different, much vaguer question than "what runs".
     */
    public function testReportsTheWrapperWhenOneFrontsTheBinary(): void
    {
        self::assertNull(ExternalTool::fromCommand('timeout 30 mediainfo --Output=JSON /a.mkv'));
    }

    public function testSettingKeyIsTheToolNameWrappedForConfig(): void
    {
        self::assertSame('tools.ffprobe_path', ExternalTool::Ffprobe->settingKey());
        self::assertSame('tools.mkvpropedit_path', ExternalTool::MkvPropEdit->settingKey());
    }

    public function testDownloadPagesPointToTheOwningProjects(): void
    {
        self::assertSame('https://ffmpeg.org/download.html', ExternalTool::Ffprobe->downloadUrl());
        self::assertSame('FFmpeg', ExternalTool::Ffmpeg->downloadProjectLabel());
        self::assertSame('https://mediaarea.net/en/MediaInfo/Download', ExternalTool::MediaInfo->downloadUrl());
        self::assertSame('https://mkvtoolnix.download/downloads.html', ExternalTool::MkvExtract->downloadUrl());
        self::assertSame('MKVToolNix', ExternalTool::MkvPropEdit->downloadProjectLabel());
    }

    /** dovi_tool's name holds an underscore, which a version or an extension after it must not hide. */
    public function testRecognizesDoviToolByItsNameWithItsUnderscore(): void
    {
        self::assertSame(
            [ExternalTool::DoviTool, ExternalTool::DoviTool, ExternalTool::DoviTool, ExternalTool::Ffmpeg],
            [
                ExternalTool::fromProgram('/var/lib/tabularr/tools/dovi_tool/dovi_tool'),
                ExternalTool::fromProgram('C:\\ProgramData\\Tabularr\\tools\\dovi_tool\\dovi_tool.exe'),
                ExternalTool::fromCommand('dovi_tool -m 2 convert --discard'),
                ExternalTool::fromProgram('ffmpeg_7'),
            ],
        );
    }
}
