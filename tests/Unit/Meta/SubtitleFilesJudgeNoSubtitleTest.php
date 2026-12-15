<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Guard: a subtitle file beside a video never judges another subtitle of the video.
 *
 * Nobody knows whether another subtitle file is any good, so a subtitle is compared only with a
 * text track inside its video. The comparison reads the video's tracks from the database and never
 * lists its folder, the only subtitle file it opens is the one it is asked about, and the code that
 * lines two subtitles up is called from nowhere else but where one subtitle is compared with itself.
 */
final class SubtitleFilesJudgeNoSubtitleTest extends TestCase
{
    private const string SERVICE = 'src/MediaProcessing/Subtitles/Facts/SubtitleComparisonService.php';

    /** Each file that may line two subtitles up, with the reason. */
    private const array LINES_UP_SUBTITLES = [
        self::SERVICE => 'It compares a subtitle with a SubtitleReferenceTrack, which no subtitle file can be.',
        'src/MediaProcessing/Subtitles/Downloads/SubtitleManagerRequestRunner.php' => 'It compares one subtitle before and after Bazarr synced it, to say what moved.',
    ];

    public function testOnlyTheKnownPlacesLineTwoSubtitlesUp(): void
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            if (str_ends_with($path, '.php') && str_contains((string) file_get_contents($path), 'SubtitleTimingComparison::compare(')) {
                $found[] = substr($path, strlen(str_replace('\\', '/', $root)) + 1);
            }
        }
        sort($found);
        $known = array_keys(self::LINES_UP_SUBTITLES);
        sort($known);

        self::assertSame($known, $found, 'Another place lines two subtitles up. A subtitle file beside the video may never judge another subtitle.');
    }

    public function testTheComparisonNeverLearnsOfAnotherSubtitleFile(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::SERVICE);

        self::assertStringContainsString('inventory->tracksOf(', $source);
        self::assertDoesNotMatchRegularExpression('/inventory->(?!tracksOf\()|\b(?:glob|scandir|opendir|readdir)\(|DirectoryIterator|->isExternal\(/', $source, 'The comparison may read only the tracks inside the video.');
        self::assertSame(1, preg_match_all('/cueLoader->/', $source), 'The comparison opens one subtitle file: the one it is asked about.');
        self::assertStringContainsString('cueLoader->fromPath((string) $request->filePath)', $source);
    }
}
