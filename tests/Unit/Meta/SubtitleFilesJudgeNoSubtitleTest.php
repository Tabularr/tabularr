<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use FilesystemIterator;
use PhpToken;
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
 * The lines of two subtitles are counted nowhere else either.
 */
final class SubtitleFilesJudgeNoSubtitleTest extends TestCase
{
    private const string SERVICE = 'src/MediaProcessing/Subtitles/Facts/SubtitleComparisonService.php';

    /** Each file that may line two subtitles up, with the reason. */
    private const array LINES_UP_SUBTITLES = [
        self::SERVICE => 'It compares a subtitle with a SubtitleReferenceTrack, which no subtitle file can be.',
        'src/MediaProcessing/Subtitles/Downloads/SubtitleManagerRequestRunner.php' => 'It compares one subtitle before and after Bazarr synced it, to say what moved.',
    ];

    /** Each file that may count a subtitle's lines beside those of another, with the reason. */
    private const array COUNTS_LINES = [
        self::SERVICE => 'It counts the lines of a SubtitleReferenceTrack, which no subtitle file can be.',
        'src/MediaProcessing/Subtitles/Facts/SubtitleComparisonRepository.php' => 'It reads back the counts the service kept.',
    ];

    public function testOnlyTheKnownPlacesLineTwoSubtitlesUp(): void
    {
        self::assertSame(self::sorted(array_keys(self::LINES_UP_SUBTITLES)), self::filesThatName('/\bSubtitleTimingComparison\s*(?:::\s*compare\b|as\b)/'), 'Another place lines two subtitles up. A subtitle file beside the video may never judge another subtitle.');
    }

    public function testOnlyTheKnownPlacesCountTheLinesOfTwoSubtitles(): void
    {
        self::assertSame(self::sorted(array_keys(self::COUNTS_LINES)), self::filesThatName('/\bnew\s+SubtitleLineCounts\b|\bSubtitleLineCounts\s+as\b/'), 'Another place counts the lines of two subtitles. A subtitle file beside the video may never judge another subtitle.');
    }

    /**
     * The files of the app whose code, without its comments, matches the pattern.
     *
     * @return list<string>
     */
    private static function filesThatName(string $pattern): array
    {
        $root = str_replace('\\', '/', dirname(__DIR__, 3));
        $found = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            $source = (string) file_get_contents($path);
            if (preg_match($pattern, $source) !== 1) {
                continue;
            }
            $code = implode('', array_map(static fn(PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $token->text, PhpToken::tokenize($source)));
            if (preg_match($pattern, $code) === 1) {
                $found[] = substr($path, strlen($root) + 1);
            }
        }

        return self::sorted($found);
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private static function sorted(array $paths): array
    {
        sort($paths);

        return $paths;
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
