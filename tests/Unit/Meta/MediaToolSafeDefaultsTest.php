<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * No code names an FFmpeg option that lets a media file reach another file or a URL.
 *
 * FFmpeg and ffprobe open a library file with their own defaults, which refuse a playlist,
 * concat list or reference movie that points outside it, and read it only as one of the formats
 * `ToolInputFormats` lists. Those defaults keep a crafted file inside its library, so the app
 * never passes an option that loosens them. MediaInfo has no such option and follows what a
 * file names, which `MediaFileReferences` handles.
 * See docs/SECURITY.md "Known residual gaps".
 */
final class MediaToolSafeDefaultsTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** The options that widen what a demuxer may open, as a string literal names them. */
    private const string LOOSENING_OPTION = '/[\'"]-?(?:safe|protocol_whitelist|protocol_blacklist|allowed_extensions'
        . '|allowed_segment_extensions|extension_picky|enable_drefs|use_absolute_path)[\'"]/';

    /** `src/` and `bin/` hold about 3,000 PHP files, so a shorter list means the scan is not reading them. */
    private const int FILE_FLOOR = 1000;

    public function testNoSourceNamesAnOptionThatLoosensTheToolsDefaults(): void
    {
        $files = 0;
        $offenders = [];
        foreach (['src', 'bin'] as $folder) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::REPO_ROOT . '/' . $folder));
            foreach ($iterator as $file) {
                if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $files++;
                $contents = (string) file_get_contents($file->getPathname());
                if (preg_match(self::LOOSENING_OPTION, $contents, $match) === 1) {
                    $offenders[] = $folder . '/' . $iterator->getSubPathname() . ': ' . $match[0];
                }
            }
        }

        self::assertGreaterThan(self::FILE_FLOOR, $files, 'The scan read only ' . $files . ' files.');
        self::assertSame(
            [],
            $offenders,
            "These files name an option that lets a media file reach outside its library. Keep\n"
            . "FFmpeg's defaults, which refuse a playlist or list that points at another file.\n  "
            . implode("\n  ", $offenders),
        );
    }

    /** @return iterable<string, array{string, bool}> */
    public static function literals(): iterable
    {
        yield 'the concat safety switch' => ["['-f', 'concat', '-safe', '0']", true];
        yield 'a protocol list' => ["'-protocol_whitelist', 'file,http'", true];
        yield 'an HLS extension list' => ['"-allowed_extensions", "ALL"', true];
        yield 'the word safe in prose' => ["'a safe default'", false];
        yield 'an ordinary option' => ["['-map', '0:v']", false];
    }

    #[DataProvider('literals')]
    public function testThePatternFindsTheOptionsAndNothingElse(string $literal, bool $expected): void
    {
        self::assertSame($expected, preg_match(self::LOOSENING_OPTION, $literal) === 1, $literal);
    }
}
