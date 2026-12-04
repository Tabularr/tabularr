<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ExternalTool;
use App\Core\Process\VersionBannerCheck;
use App\Core\Utils\MonotonicClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** VersionBannerCheck runs a real program and reads the banner it prints for its version. */
final class VersionBannerCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{ExternalTool, string}> */
    public static function banners(): iterable
    {
        yield 'ffmpeg' => [ExternalTool::Ffmpeg, 'ffmpeg version 7.1.5-0+deb13u1 Copyright (c) 2000-2025 the FFmpeg developers'];
        yield 'ffprobe' => [ExternalTool::Ffprobe, 'ffprobe version n7.1 Copyright (c) 2007-2024 the FFmpeg developers'];
        yield 'mediainfo' => [ExternalTool::MediaInfo, 'MediaInfo Command line,'];
        yield 'mkvmerge' => [ExternalTool::MkvMerge, "mkvmerge v92.0 ('Everglow') 64-bit"];
        yield 'mkvextract' => [ExternalTool::MkvExtract, "mkvextract v92.0 ('Everglow') 64-bit"];
        yield 'mkvpropedit' => [ExternalTool::MkvPropEdit, "mkvpropedit v92.0 ('Everglow') 64-bit"];
    }

    #[DataProvider('banners')]
    public function testAProgramPrintingTheToolsOwnBannerIsTheTool(ExternalTool $tool, string $banner): void
    {
        $path = $this->program($tool->value, [$banner]);

        self::assertNull((new VersionBannerCheck(new SettableMonotonicClock()))->mismatch($tool, $path));
    }

    public function testAnotherProgramIsNotTheToolAndItsFirstLineIsQuoted(): void
    {
        $path = $this->program('ffmpeg', ['', 'not a media tool', 'second line']);

        self::assertSame(
            'The program at ' . $path . ' is not FFmpeg. Asked for its version with `-version`, it answered "not a media tool".',
            (new VersionBannerCheck(new SettableMonotonicClock()))->mismatch(ExternalTool::Ffmpeg, $path),
        );
    }

    public function testAnotherToolsBannerIsNotTheTool(): void
    {
        $path = $this->program('ffmpeg', ['ffprobe version 7.1.5']);

        self::assertNotNull((new VersionBannerCheck(new SettableMonotonicClock()))->mismatch(ExternalTool::Ffmpeg, $path));
    }

    public function testAProgramPrintingNothingIsNotTheTool(): void
    {
        $path = $this->program('mkvmerge', []);

        self::assertSame(
            'The program at ' . $path . ' is not mkvmerge. Asked for its version with `--version`, it answered with nothing.',
            (new VersionBannerCheck(new SettableMonotonicClock()))->mismatch(ExternalTool::MkvMerge, $path),
        );
    }

    public function testAProgramThatDoesNotAnswerInTimeIsNotTheTool(): void
    {
        $path = $this->program('ffmpeg', ['ffmpeg version 7.1.5'], sleepSeconds: 3);
        $clock = new class implements MonotonicClock {
            private float $now = 0.0;

            public function now(): float
            {
                $reading = $this->now;
                $this->now += VersionBannerCheck::TIMEOUT_SECONDS;

                return $reading;
            }
        };

        self::assertSame(
            'The program at ' . $path . ' did not answer `-version` within 10 seconds, so it is not FFmpeg.',
            (new VersionBannerCheck($clock))->mismatch(ExternalTool::Ffmpeg, $path),
        );
    }

    /**
     * A script standing in for a tool, printing `$lines` after an optional pause.
     *
     * @param list<string> $lines
     */
    private function program(string $name, array $lines, int $sleepSeconds = 0): string
    {
        $directory = $this->createTemporaryDirectory('version-banner');
        $php = '"' . PHP_BINARY . '"';
        if (DIRECTORY_SEPARATOR === '\\') {
            $body = '@echo off' . "\r\n";
            if ($sleepSeconds > 0) {
                $body .= '@' . $php . ' -r "sleep(' . $sleepSeconds . ');"' . "\r\n";
            }
            foreach ($lines as $line) {
                $body .= $line === '' ? "echo.\r\n" : 'echo ' . strtr($line, ['(' => '^(', ')' => '^)']) . "\r\n";
            }
            $path = $directory . '/' . $name . '.cmd';
            file_put_contents($path, $body);

            return $path;
        }

        $body = "#!/bin/sh\n" . ($sleepSeconds > 0 ? 'sleep ' . $sleepSeconds . "\n" : '');
        foreach ($lines as $line) {
            $body .= 'echo ' . escapeshellarg($line) . "\n";
        }
        $path = $directory . '/' . $name;
        file_put_contents($path, $body);
        chmod($path, 0755);

        return $path;
    }
}
