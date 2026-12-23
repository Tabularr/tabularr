<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing;

use PHPUnit\Framework\TestCase;

/**
 * Every PHP file call a processing task makes takes its path through
 * `WindowsLongPath::forPhp()`, so a task reaches a share path past MAX_PATH.
 *
 * PHP opens no spelling of a long `//server/share` path but `//./UNC/server/share`, and a
 * call given the stored spelling there answers "missing" rather than failing. The exceptions
 * are paths under the data root, which is never a share, each named with its reason.
 */
final class MediaFileCallsReachLongSharePathsTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** Each scanned tree, with the floor of `.php` files it must yield so a moved tree fails. */
    private const array SCANNED = ['src/MediaProcessing' => 200, 'src/Tasks/User' => 60, 'src/Core/Files/OutputTempPathProvider.php' => 1];

    /** @var list<string> */
    private const array FUNCTIONS = [
        'disk_free_space', 'file', 'file_exists', 'file_get_contents', 'file_put_contents', 'fileatime', 'filectime',
        'filemtime', 'fileperms', 'filesize', 'filetype', 'fopen', 'glob', 'is_dir', 'is_executable', 'is_file',
        'is_link', 'is_readable', 'is_writable', 'lstat', 'mkdir', 'opendir', 'readfile', 'realpath', 'rmdir',
        'scandir', 'stat', 'touch', 'unlink',
    ];

    /** Files whose every path is under the data root or the program. */
    private const array DATA_ROOT_FILES = [
        'src/MediaProcessing/Subtitles/Extraction/EmbeddedText/EmbeddedTextStore.php' => 'the extracted-text store',
        'src/MediaProcessing/Subtitles/Extraction/EmbeddedText/EmbeddedTextExtractionQueue.php' => 'the store\'s queue markers',
        'src/MediaProcessing/Subtitles/Extraction/EmbeddedText/EmbeddedTextExtractionLauncher.php' => 'the worker script and the runtime folder',
        'src/MediaProcessing/Subtitles/Extraction/EmbeddedText/EmbeddedTextCueReader.php' => 'a track in the store',
        'src/MediaProcessing/Subtitles/Extraction/EmbeddedText/PgsTimingReader.php' => 'an image track in the store',
        'src/MediaProcessing/Subtitles/Analysis/Embedded/EmbeddedSubtitleAnalysisService.php' => 'a track in the store',
        'src/MediaProcessing/Subtitles/Received/ReceivedSubtitleStaging.php' => 'the received-subtitle staging folder',
        'src/MediaProcessing/Subtitles/Cleaning/SubtitleRegexProfile.php' => 'a profile file shipped with the program',
        'src/MediaProcessing/SpokenLanguage/SpokenLanguageListener.php' => 'the speech models and the stretches it cuts, in the data root',
        'src/MediaProcessing/Subtitles/Waveform/WaveformReadLock.php' => 'the lock files of waveform reads, in the runtime folder',
        'src/MediaProcessing/Subtitles/Waveform/WaveformReadRequests.php' => 'the pages that wait for waveform reads, in the runtime folder',
        'src/MediaProcessing/Pipeline/Services/KeptHeaderFile.php' => 'the header of an MKV that is edited, in the runtime folder',
        'src/MediaProcessing/Pipeline/Services/KeptHeaderFiles.php' => 'the folder of those headers',
        'src/MediaProcessing/Subtitles/Waveform/WaveformReadLauncher.php' => 'the read script and the runtime folder',
    ];

    /** Single arguments under the data root, in files that otherwise handle media paths. */
    private const array DATA_ROOT_ARGUMENTS = [
        'src/MediaProcessing/Subtitles/Extraction/EmbeddedText/EmbeddedTextExtractor.php' => ['$path', '$directory', '$outputDirectory . DIRECTORY_SEPARATOR . $timingFile'],
        'src/MediaProcessing/Subtitles/Received/ReceivedSubtitleAnalysis.php' => ['$this->staging->pathFor($file)'],
    ];

    public function testEveryFileCallOnAMediaPathUsesPhpsLongSpelling(): void
    {
        $root = realpath(self::REPO_ROOT);
        self::assertIsString($root);
        $offenders = [];

        foreach (self::SCANNED as $scanned => $floor) {
            $files = self::phpFilesIn($root . '/' . $scanned);
            self::assertGreaterThanOrEqual($floor, count($files), $scanned . ' yielded too few files, so the scan collapsed.');

            foreach ($files as $path) {
                $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
                if (isset(self::DATA_ROOT_FILES[$relative])) {
                    continue;
                }
                $source = file_get_contents($path);
                self::assertIsString($source);
                foreach (self::unconvertedCalls($source) as [$line, $function, $argument]) {
                    if (!in_array($argument, self::DATA_ROOT_ARGUMENTS[$relative] ?? [], true)) {
                        $offenders[] = $relative . ':' . $line . ' ' . $function . '(' . $argument . ')';
                    }
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            "A file call on a media path takes it through WindowsLongPath::forPhp(), or a share path past MAX_PATH reads as missing.\n"
            . "A path under the data root is named in this test with its reason.\n  " . implode("\n  ", $offenders),
        );
    }

    public function testTheDetectorFindsABareCallAndPassesAConvertedOne(): void
    {
        $source = <<<'PHP'
        <?php
        // file_exists($comment) is not a call.
        $text = 'is_file($string)';
        $store->unlink($method);
        Cache::filesize($static);
        if (file_exists(WindowsLongPath::forPhp($converted))) {}
        @unlink($bare);
        \filesize($qualified . '/x');
        PHP;

        self::assertSame(
            [[7, 'unlink', '$bare'], [8, 'filesize', "\$qualified . '/x'"]],
            self::unconvertedCalls($source),
        );
    }

    /**
     * Each call to a file function whose first argument is not wrapped in `forPhp()`.
     *
     * @return list<array{int, string, string}> line, function, argument
     */
    private static function unconvertedCalls(string $source): array
    {
        $tokens = token_get_all($source);
        $found = [];
        foreach ($tokens as $index => $token) {
            if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }
            $function = strtolower(ltrim($token[1], '\\'));
            if (!in_array($function, self::FUNCTIONS, true)) {
                continue;
            }
            $before = self::significant($tokens, $index, -1);
            if (is_array($before) && in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                continue;
            }
            $open = self::significantIndex($tokens, $index, 1);
            if ($open === null || $tokens[$open] !== '(') {
                continue;
            }
            $argument = self::firstArgument($tokens, $open);
            if (!str_starts_with($argument, 'WindowsLongPath::forPhp(')) {
                $found[] = [$token[2], $function, $argument];
            }
        }

        return $found;
    }

    /**
     * The text of the argument that starts after the parenthesis at `$open`, with its
     * whitespace collapsed.
     *
     * @param list<array{int, string, int}|string> $tokens
     */
    private static function firstArgument(array $tokens, int $open): string
    {
        $depth = 0;
        $text = '';
        for ($i = $open + 1, $count = count($tokens); $i < $count; $i++) {
            $value = is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            if (in_array($value, ['(', '[', '{'], true) || (is_array($tokens[$i]) && $tokens[$i][0] === T_CURLY_OPEN)) {
                $depth++;
            } elseif (in_array($value, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($value === ',' && $depth === 0) {
                break;
            }
            $text .= $value;
        }

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     * @return array{int, string, int}|string|null
     */
    private static function significant(array $tokens, int $from, int $step): array|string|null
    {
        $index = self::significantIndex($tokens, $from, $step);

        return $index === null ? null : $tokens[$index];
    }

    /** @param list<array{int, string, int}|string> $tokens */
    private static function significantIndex(array $tokens, int $from, int $step): ?int
    {
        for ($i = $from + $step; isset($tokens[$i]); $i += $step) {
            if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $i;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function phpFilesIn(string $path): array
    {
        if (is_file($path)) {
            return [$path];
        }
        if (!is_dir($path)) {
            return [];
        }
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file) {
            /** @var \SplFileInfo $file */
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
