<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use PHPUnit\Framework\TestCase;

/**
 * A PGS, VobSub, or DVB subtitle is called an image-based subtitle wherever a person reads it,
 * because people call them image-based, image, or PGS subtitles and Edit Subtitles' own toggle
 * says Image-based. The test reads every string a PHP file under src/ writes, every manual and
 * guide page, and the website's name and task lists, and fails on "picture subtitle", "picture
 * track", or "text or picture", so a text that names the old word fails where it is written.
 *
 * A code comment is not read, because a person never sees it. Two files keep the old word on
 * purpose, and the list below says why.
 */
final class ImageBasedSubtitleWordingTest extends TestCase
{
    private const string OLD_WORD = '/\bpictures? (subtitles?|tracks?)\b|\btext or pictures?\b|\bpictures? or (WebVTT|text)\b/i';

    /** The files whose strings keep the old word, each with why. */
    private const array KEEPS_THE_OLD_WORD = [
        'src/Tasks/Batch/Results/BlockedReasons.php' => 'It holds the reasons runs stored before the rename, so a file of such a run still reads as blocked.',
        'src/Web/Config/SettingsSearchKeywords.php' => 'A search for the old word still finds the Tesseract row.',
    ];

    public function testNoTextAPersonReadsCallsAnImageBasedSubtitleAPicture(): void
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        foreach (self::files($root . '/src', '.php') as $path) {
            $relative = self::relative($root, $path);
            if (isset(self::KEEPS_THE_OLD_WORD[$relative])) {
                continue;
            }
            foreach (token_get_all((string) file_get_contents($path)) as $token) {
                if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)
                    && preg_match(self::OLD_WORD, $token[1], $match) === 1) {
                    $found[] = $relative . ':' . $token[2] . ' "' . $match[0] . '"';
                }
            }
        }
        $pages = [
            ...self::files($root . '/site/content', '.md'),
            $root . '/site/data/app-names.json',
            $root . '/site/data/tasks.json',
        ];
        foreach ($pages as $path) {
            foreach (file($path) ?: [] as $number => $line) {
                if (preg_match(self::OLD_WORD, $line, $match) === 1) {
                    $found[] = self::relative($root, $path) . ':' . ($number + 1) . ' "' . $match[0] . '"';
                }
            }
        }

        self::assertSame([], $found, 'Say image-based subtitle, or image-based track, where these say picture.');
    }

    public function testTheGuardFindsTheOldWord(): void
    {
        self::assertSame(1, preg_match(self::OLD_WORD, 'A subtitle track tagged undetermined, text or picture, is tagged'));
        self::assertSame(1, preg_match(self::OLD_WORD, 'No picture subtitle track of the video can be converted'));
        self::assertSame(1, preg_match(self::OLD_WORD, 'leaves a file with a picture or WebVTT subtitle track unconverted'));
        self::assertSame(0, preg_match(self::OLD_WORD, 'An image-based subtitle track, whose cues are pictures'));
    }

    /** @return list<string> */
    private static function files(string $folder, string $extension): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), $extension)) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    private static function relative(string $root, string $path): string
    {
        return ltrim(str_replace('\\', '/', substr($path, strlen($root))), '/');
    }
}
