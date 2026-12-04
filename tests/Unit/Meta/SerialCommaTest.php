<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A list of three or more app, service, or format names takes the serial comma in the
 * website, the topic docs, the README files, the API description, the preset templates, the
 * brand guide, and the app's own text.
 *
 * Only a list made of {@see NAMES} alone is checked, because a list of plain words cannot be
 * told from an opening clause or an inner pair without reading the sentence. The changelog
 * pages are history, and the comments of PHP, JavaScript, and Python are no one's reading, so
 * neither is read.
 */
final class SerialCommaTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** The names a list is made of, each a whole word. */
    private const array NAMES = [
        'Sonarr', 'Radarr', 'Lidarr', 'Bazarr', 'Plex', 'Jellyfin', 'Emby', 'Kodi', 'Tdarr', 'Unmanic',
        'FileFlows', 'TMDB', 'TheTVDB', 'TVDB', 'IMDb', 'MusicBrainz', 'Discord', 'ntfy', 'Apprise',
        'FFmpeg', 'MediaInfo', 'MKVToolNix', 'Chrome', 'Edge', 'Firefox', 'Safari', 'Brave',
        'MKV', 'MP4', 'M4V', 'MOV', 'AVI', 'WebM', 'SRT', 'ASS', 'SSA', 'VTT', 'WebVTT', 'PGS', 'VobSub',
    ];

    /** Each folder or file read, with the floor of files it must yield, so a moved folder fails. */
    private const array SCANNED = [
        'site/content' => 200,
        'site/templates' => 10,
        'docs' => 60,
        'README.md' => 1,
        'api/openapi.yaml' => 1,
        'web/assets/templates' => 50,
        'web/assets/js/app' => 200,
        'src' => 1000,
        'bin' => 20,
        'site/src' => 50,
        'presets/src' => 10,
        'presets/templates' => 3,
        'feedback/src' => 10,
        'feedback/templates' => 2,
        'brand/README.md' => 1,
        'brand/logo/guide.py' => 1,
        'deploy/notices/README.md' => 1,
        'deploy/podman/README.md' => 1,
        'deploy/windows/README.md' => 1,
    ];

    private const array EXTENSIONS = ['md', 'php', 'yaml', 'json', 'js'];

    /** Folders under a scanned one that are not read. */
    private const array SKIPPED = ['site/content/changelog/'];

    public function testEveryListOfNamesTakesTheSerialComma(): void
    {
        $problems = [];
        foreach (self::SCANNED as $path => $floor) {
            $files = $this->filesIn($path);
            self::assertGreaterThanOrEqual($floor, count($files), $path . ' yields too few files, so the scan is not reading it.');
            foreach ($files as $file) {
                $text = (string) file_get_contents(self::REPO_ROOT . '/' . $file);
                if (self::missingCommas($text) === []) {
                    continue;
                }
                foreach (self::missingCommas(self::withoutComments($file, $text)) as [$line, $phrase]) {
                    $problems[] = sprintf('%s:%d "%s" needs a comma before its last item', $file, $line, $phrase);
                }
            }
        }

        self::assertSame([], $problems, implode("\n", $problems));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function phrases(): iterable
    {
        yield 'a list with and' => ['Ask Sonarr, Radarr and Lidarr.', ['Sonarr, Radarr and Lidarr']];
        yield 'a list with or' => ['An MKV, MP4\nor M4V file.', ['MKV, MP4 or M4V']];
        yield 'a list of four' => ['Plex, Jellyfin, Emby and Kodi read it.', ['Plex, Jellyfin, Emby and Kodi']];
        yield 'a list with the comma' => ['Ask Sonarr, Radarr, and Lidarr.', []];
        yield 'a list in code and bold' => ['An `MKV`, *MP4* or **M4V** file.', ['`MKV`, *MP4* or **M4V**']];
        yield 'a list of links' => ['[Sonarr](a.md), [Radarr](b.md) or Lidarr.', ['[Sonarr](a.md), [Radarr](b.md) or Lidarr']];
        yield 'a pair that ends a longer list' => ['Ask TMDB, Sonarr and Radarr, and Plex.', []];
        yield 'two names' => ['Next, open Sonarr and Radarr.', []];
        yield 'a name inside a longer word' => ['Use MyPlex, Jellyfin and Emby-like tools.', []];
        yield 'plain words' => ['It reads, writes and deletes.', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('phrases')]
    public function testTheCheckFindsAListOfNamesWithoutTheComma(string $text, array $expected): void
    {
        self::assertSame($expected, array_map(static fn(array $found): string => $found[1], self::missingCommas(str_replace('\n', "\n", $text))));
    }

    public function testACommentIsNotRead(): void
    {
        $list = 'Sonarr, Radarr and Lidarr';
        self::assertSame([[3, $list]], self::missingCommas(self::withoutComments('a.php', "<?php\n// $list\n\$a = '$list'; # $list\n/**\n * $list\n */\n")));
        self::assertSame([[2, $list]], self::missingCommas(self::withoutComments('a.js', "// $list\nconst a = \"$list\";\n/**\n * $list\n */\n")));
        $python = <<<PY
            """$list"""
            # $list
            def f():
                """$list,
                $list"""
                return """
            $list
            """.strip()
            g = "$list"
            h = f"""
            $list"""
            PY;
        self::assertSame([[7, $list], [9, $list], [11, $list]], self::missingCommas(self::withoutComments('a.py', $python)));
        self::assertSame([[1, $list]], self::missingCommas(self::withoutComments('a.md', "* $list\n")));
    }

    /** The text with the comments of PHP, JavaScript, and Python blank, so a line keeps its number. */
    private static function withoutComments(string $file, string $text): string
    {
        if (str_ends_with($file, '.py')) {
            return (string) preg_replace_callback(
                '~^[ \t]*\#.*$|(?:\A|:\n)\s*"""[\s\S]*?"""~m',
                static fn(array $comment): string => str_repeat("\n", substr_count($comment[0], "\n")),
                $text,
            );
        }
        if (str_ends_with($file, '.js')) {
            return (string) preg_replace('~^[ \t]*(?://|/?\*).*$~m', '', $text);
        }
        if (!str_ends_with($file, '.php')) {
            return $text;
        }
        $kept = '';
        foreach (PhpToken::tokenize($text) as $token) {
            $kept .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? str_repeat("\n", substr_count($token->text, "\n")) : $token->text;
        }

        return $kept;
    }

    /**
     * @return list<array{int, string}> Each list without the comma, with its line, its spaces collapsed.
     */
    private static function missingCommas(string $text): array
    {
        $name    = '[*_`\[]*(?:' . implode('|', self::NAMES) . ')(?:[*_`]|\]\([^)\s]*\))*+';
        $pattern = '/(?<![\w-])' . $name . '(?:,\s+' . $name . ')+\s+(?:and|or)\s+' . $name . '(?![\w-])(?!,\s+(?:and|or)\b)/';
        preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);

        $found = [];
        foreach ($matches[0] as [$phrase, $offset]) {
            $found[] = [substr_count($text, "\n", 0, $offset) + 1, (string) preg_replace('/\s+/', ' ', $phrase)];
        }

        return $found;
    }

    /**
     * @return list<string> Paths relative to the repository root, `/` separated.
     */
    private function filesIn(string $path): array
    {
        $root = self::REPO_ROOT . '/' . $path;
        if (is_file($root)) {
            return [$path];
        }
        if (!is_dir($root)) {
            return [];
        }

        $files = [];
        /** @var SplFileInfo $info */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $info) {
            $relative = $path . '/' . str_replace('\\', '/', substr($info->getPathname(), strlen($root) + 1));
            if (!in_array($info->getExtension(), self::EXTENSIONS, true)) {
                continue;
            }
            foreach (self::SKIPPED as $skipped) {
                if (str_starts_with($relative, $skipped)) {
                    continue 2;
                }
            }
            $files[] = $relative;
        }
        sort($files);

        return $files;
    }
}
