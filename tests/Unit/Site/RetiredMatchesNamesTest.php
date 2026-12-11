<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * No text a person reads names a view or an area of Metadata Matches by a name it no longer has,
 * such as Moved Titles for Title: Moved or Media Server Episodes for Media Server Matching. The
 * site's label check accepts any whole string the app's code still holds, and the app test of the
 * view names, `MatchesViewNamesCarryTheirAreaTest`, knows only the current names, so an old name
 * that some other text of the app still holds passes both. This test reads the website's pages,
 * its templates, the names and tasks the release build exports from the app, and the strings of
 * the app's code and scripts, and fails on each old name.
 *
 * A released version's changelog keeps the names it shipped with, and a migration step that a
 * release holds never changes, so neither is read. Code comments are no text a person reads.
 * Names whose words still name something else, such as Not Found, the *Match State* value of the
 * filter builder, Changed in Plex since, a badge of Set in Plex, and Wrong Episodes, which the
 * task option Skip Wrong Episodes still says, are left out or read with their area, because the
 * test could not tell the old view from the current name.
 */
final class RetiredMatchesNamesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string REPOSITORY = __DIR__ . '/../../..';

    /** Each old name with the name that replaced it, which the failure names. */
    public const array RETIRED = [
        'To Decide'                    => 'Title: No Match',
        'Potential Match'              => 'Title: No Match',
        'Moved Titles'                 => 'Title: Moved',
        'Missing Titles'               => 'Compare: Only on TVDB or Compare: Only on TMDB',
        'Ready to Switch'              => 'Episode: No Match (Wrong Order)',
        'Needs You'                    => 'Episode: No Match',
        'Ended, Shows Right'           => 'Episode: Matched',
        'Kept on TVDB'                 => 'Episode: Matched',
        'Media Server Episodes'        => 'Media Server Matching',
        'Fits Best'                    => 'Closest',
        'TMDB Order That Fits Best'    => 'Closest TMDB Order',
        'Best Fit of Each Series'      => 'Closest Order of Each Series',
        'Next Episode Fit'             => 'Next Episode at Same Number',
        'Episode: Set in Plex'         => 'Episode: Set in Media Servers',
        'Order Found'                  => 'Episode: No Match (Wrong Order)',
        'Media Server: Wrong Episodes' => 'Media Server: No Match',
        'Order Pending'                => 'Media Server: No Match',
        'No Matching Order'            => 'No Perfect Match',
    ];

    /** The folders and files whose text is read, below the repository. */
    private const array PLACES = ['site/content', 'site/templates', 'site/data/app-names.json', 'site/data/tasks.json', 'src', 'web/assets/js/app'];

    /** The folders left out, each with why. */
    private const array SKIPPED = [
        'site/content/changelog'      => 'A released version keeps the names it shipped with.',
        'src/Core/Database/Migration' => 'A released migration step never changes.',
    ];

    public function testNoTextNamesAViewOrAnAreaByAnOldName(): void
    {
        self::assertSame([], self::oldNames(self::REPOSITORY));
    }

    /** The check finds an old name in a page, a template, and a string, and passes a comment and a longer word. */
    public function testTheCheckFindsAnOldNameAndPassesAComment(): void
    {
        $root = $this->createTemporaryDirectory('retired-matches-names');
        mkdir($root . '/site/content/manual', 0o777, true);
        mkdir($root . '/site/templates', 0o777, true);
        mkdir($root . '/src/Web', 0o777, true);
        file_put_contents($root . '/site/content/manual/a.md', "One line.\nThe pair waits on *Moved Titles*.\nNeeds Your Own Key is a name of its own.\n");
        file_put_contents($root . '/site/templates/home.php', "<li>Media Server Episodes, a step</li>\n");
        file_put_contents($root . '/src/Web/A.php', "<?php\n// To Decide in a comment is no text a person reads.\necho 'Listed under To Decide.';\n");

        self::assertSame([
            'site/content/manual/a.md:2 names Moved Titles, now Title: Moved',
            'site/templates/home.php:1 names Media Server Episodes, now Media Server Matching',
            'src/Web/A.php:3 names To Decide, now Title: No Match',
        ], self::oldNames($root));
    }

    /**
     * Each place below `$root` that writes an old name, as "file:line names Old, now New".
     *
     * @return list<string>
     */
    public static function oldNames(string $root): array
    {
        $found = [];
        foreach (self::files($root) as $path) {
            foreach (self::texts((string) file_get_contents($root . '/' . $path), $path) as [$line, $text]) {
                foreach (self::RETIRED as $old => $new) {
                    if (preg_match('/(?<![\pL\pN])' . preg_quote($old, '/') . '(?![\pL\pN])/u', $text) === 1) {
                        $found[] = $path . ':' . $line . ' names ' . $old . ', now ' . $new;
                    }
                }
            }
        }
        sort($found);

        return array_values(array_unique($found));
    }

    /**
     * The files of {@see self::PLACES} below `$root`, as paths relative to it.
     *
     * @return list<string>
     */
    private static function files(string $root): array
    {
        $files = [];
        foreach (self::PLACES as $place) {
            $full = $root . '/' . $place;
            if (is_file($full)) {
                $files[] = $place;
                continue;
            }
            if (!is_dir($full)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($full, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || preg_match('/\.(md|php|js|json)$/', $file->getFilename()) !== 1) {
                    continue;
                }
                $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                if (!array_any(array_keys(self::SKIPPED), static fn(string $skipped): bool => str_starts_with($path, $skipped . '/'))) {
                    $files[] = $path;
                }
            }
        }

        return $files;
    }

    /**
     * The texts a file writes, each with its line: a PHP file's strings and its HTML, a script's
     * lines with their comments taken out, and every line of a page or a data file.
     *
     * @return list<array{0: int, 1: string}>
     */
    private static function texts(string $code, string $path): array
    {
        if (str_ends_with($path, '.php')) {
            $texts = [];
            foreach (token_get_all($code) as $token) {
                if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) {
                    foreach (explode("\n", $token[1]) as $offset => $line) {
                        $texts[] = [$token[2] + $offset, $line];
                    }
                }
            }

            return $texts;
        }
        if (str_ends_with($path, '.js')) {
            $code = (string) preg_replace_callback('~/\*.*?\*/~s', static fn(array $hit): string => str_repeat("\n", substr_count($hit[0], "\n")), $code);
        }
        $texts = [];
        foreach (explode("\n", $code) as $index => $line) {
            $texts[] = [$index + 1, str_ends_with($path, '.js') ? (string) preg_replace('~(^|\s)//.*$~', '', $line) : $line];
        }

        return $texts;
    }
}
