<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\ReadsFolders;

/**
 * Holds three wordings off the manual, the site's data files, and the text Tabularr shows: the
 * words "test server", a name spelled out after its short form, and TheTVDB outside the credit
 * its terms ask for. It holds a fourth off those and off the rest of the website: a sentence
 * that sets Tabularr above Sonarr, Radarr, Lidarr, or Plex, such as "which Sonarr itself cannot
 * sort by", because Tabularr works beside those apps and never says it does a thing better. A
 * fact a person needs, such as an episode Plex cannot match, is not a comparison and stays.
 *
 * Tabularr's text is every string and every piece of markup in the PHP under `src/`, and every
 * line of `web/assets/js/` that is not a comment, because a label, a message, a log line, and a
 * task's result are written there. Comments, code names, setting keys, and addresses are not
 * text a person reads, and an address is lowercase, so none of them can trip the test.
 */
#[ReadsFolders(
    'feedback/templates',
    'presets/templates',
    'site/content/api',
    'site/content/changelog',
    'site/content/guides',
    'site/content/manual',
    'site/data',
    'site/templates',
    'web/assets/js',
)]
final class ReaderNamesTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** The manual and the site's data, which the website and Tabularr's help show. */
    private const array SITE_TREES = ['site/content/manual', 'site/data'];

    /** The rest of the website, which the comparison rule reads too. */
    private const array WEBSITE_TREES = ['site/content/guides', 'site/content/api', 'site/content/changelog', 'site/content/credits.json', 'site/content/releases.yaml', 'site/templates', 'presets/templates', 'feedback/templates'];

    /** The apps Tabularr works beside, as a pattern. */
    private const string APPS = '(?:Sonarr|Radarr|Lidarr|Plex)';

    /**
     * The clearly comparing phrasings, each with an example. They are narrow on purpose: a
     * sentence that says what another app does or does not do is a fact, and only a sentence
     * that turns that fact into a point for Tabularr is refused.
     *
     * @var array<string, string>
     */
    private const array COMPARISONS = [
        'which Sonarr itself cannot'       => '/\bwhich APPS(?:\'s? [\w ]{1,40}?)? (?:itself |themselves )?(?:cannot|can\'t|can not)\b/i',
        'Sonarr itself cannot'             => '/\bAPPS(?:,? (?:and|or) APPS)? (?:itself|themselves) (?:cannot|can\'t|can not|does not|doesn\'t|do not|don\'t|lacks?|never)\b/i',
        'unlike Plex'                      => '/\bunlike APPS\b/i',
        'better than Radarr'               => '/\b(?:better|faster|smarter|easier|simpler|safer|more \w+) than APPS\b/i',
        'something Sonarr cannot'          => '/\b(?:something|anything|things?|rules?) APPS(?:\'s)?(?:,? (?:and|or) APPS(?:\'s)?)?(?: [\w ]{1,30}?)? (?:cannot|can\'t|can not)\b/i',
        'which Sonarr sometimes gets wrong' => '/\bAPPS(?:, APPS)*(?:,? (?:and|or) APPS)? (?:\w+ )?gets? (?:it |them )?wrong\b/i',
        'what Plex cannot do'              => '/\bwhat APPS(?:,? (?:and|or) APPS)? (?:cannot|can\'t|can not) do\b/i',
    ];

    /**
     * The places that keep the name TheTVDB, each with why. TVDB's terms ask that its data is
     * credited with a direct link to TheTVDB.com, and give "Metadata provided by TheTVDB." as
     * the credit, so the credit keeps the name. A person may still type TheTVDB into the
     * settings search, and the library list's CSV header is a file format a script reads.
     *
     * @var array<string, string>
     */
    private const array KEEPS_THETVDB = [
        // The credit on Settings → About: its name, its sentence, and its mark's alternative text.
        'src/Web/Views/pages/settings/about.php' => 'the credit on Settings → About',
        // The name every "Metadata from TheTVDB" credit beside TVDB's data gives.
        'src/Connections/Tvdb/TvdbModule.php' => 'the name of the credit beside TVDB\'s data',
        'src/Web/Config/SettingsSearchKeywords.php' => 'a word a person may search the settings for',
        'src/Backup/LibraryList/LibraryListExporter.php' => 'a column header of the library list file',
        // The schema step that renames what Tabularr named after the task's former label has to name that label.
        'src/Core/Database/Migration/Steps/V274TvdbTaskName.php' => 'the former label of Get Latest from TVDB',
        // The schema step that marks the names Tabularr made under a task's earlier labels has to name that label.
        'src/Core/Database/Migration/Steps/V348GeneratedNamesAndOptionVersions.php' => 'the former label of Get Latest from TVDB',
        // The schema step that gives saved template copies their new descriptions has to name the descriptions earlier versions shipped.
        'src/Core/Database/Migration/Steps/V314TemplateCopiesTakeTheSecondFixes.php' => 'the descriptions earlier versions of two templates shipped',
        // Jellyfin and Emby name the source of episodes so in a library's options, which Tabularr reads.
        'src/Connections/Jellyfin/Support/JellyfinFamilyEpisodeSource.php' => 'the name Jellyfin and Emby give the source',
        // The names file holds the About credit's label and sentence.
        'site/data/app-names.json' => 'the credit on Settings → About',
    ];

    /** The one name a short form is written with, and the long forms it never needs. */
    private const array SPELLED_OUT = [
        'TMDB' => ['The Movie Database', 'TheMovieDB'],
        'TVDB' => ['TheTVDB', 'The TVDB'],
        'IMDb' => ['Internet Movie Database'],
    ];

    /**
     * Another app's name as its makers write it, with the spellings a person may write in its
     * place. The changelog keeps what it was written with, so it is not read.
     */
    private const array OTHER_APP_NAMES = [
        'tinyMediaManager' => ['Tiny Media Manager', 'TinyMediaManager', 'Tiny MediaManager'],
        'HandBrake' => ['Handbrake'],
        'MKVToolNix' => ['Mkvtoolnix', 'MKVToolnix', 'MkvToolNix', 'MKVtoolnix'],
        'MusicBrainz' => ['Musicbrainz', 'Music Brainz'],
    ];

    /** The topic docs, which the rule on other apps' names reads beside the website. */
    private const array DOC_TREES = ['docs'];

    public function testOtherAppsAreNamedAsTheirMakersWriteThem(): void
    {
        $found = [];
        foreach ($this->texts(true, [...self::SITE_TREES, ...self::WEBSITE_TREES, ...self::DOC_TREES]) as $where => $text) {
            if (str_starts_with($where, 'site/content/changelog/')) {
                continue;
            }
            foreach (self::misspelledApps($text) as $pair) {
                $found[] = $where . ': ' . $pair;
            }
        }

        self::assertSame([], $found, 'Write another app\'s name as its makers write it.');
    }

    public function testNoTextSaysTestServer(): void
    {
        $found = [];
        foreach ($this->texts() as $where => $text) {
            if (self::saysTestServer($text)) {
                $found[] = $where;
            }
        }

        self::assertSame([], $found, 'State what Tabularr does as a fact, and give a result as an illustration rather than as a test someone ran.');
    }

    public function testNoNameIsSpelledOutAfterItsShortForm(): void
    {
        $found = [];
        foreach ($this->texts() as $where => $text) {
            foreach (self::spelledOut($text) as $pair) {
                $found[] = $where . ': ' . $pair;
            }
        }

        self::assertSame([], $found, 'The short form is enough, so a text never spells the name out after it.');
    }

    public function testTheTvdbIsNamedOnlyWhereItsCreditAsksForIt(): void
    {
        $found = [];
        foreach ($this->texts(true) as $where => $text) {
            if (self::namesTheTvdbOutsideTheCredit(explode(':', $where, 2)[0], $text)) {
                $found[] = $where;
            }
        }

        self::assertSame([], $found, 'Say TVDB. Only the credit that TVDB\'s terms ask for keeps the name TheTVDB.');
    }

    public function testNoTextSetsTabularrAboveAnotherApp(): void
    {
        $found = [];
        foreach ($this->texts(true, [...self::SITE_TREES, ...self::WEBSITE_TREES]) as $where => $text) {
            foreach (self::comparisons($text) as $example) {
                $found[] = $where . ': like "' . $example . '"';
            }
        }

        self::assertSame([], $found, 'Say what Tabularr does, and keep a fact about another app only where a person needs it. Never say that Tabularr does a thing another app cannot, or does it better.');
    }

    /**
     * Each rule finds the wording it is there to find, and each reader keeps what a person reads
     * and drops the rest, so a rule that matched nothing or a scan that read nothing cannot pass.
     */
    public function testEachRuleFindsTheWordingItLooksFor(): void
    {
        self::assertTrue(self::saysTestServer('On the test server, Plex showed it.'));
        self::assertFalse(self::saysTestServer('Plex shows it on every server.'));
        self::assertSame(['TMDB, The Movie Database'], self::spelledOut('TVDB and TMDB, The Movie Database, count it differently.'));
        self::assertSame(['TVDB, TheTVDB', 'IMDb, Internet Movie Database'], self::spelledOut('TVDB (TheTVDB) and IMDb, the Internet Movie Database.'));
        self::assertSame([], self::spelledOut('Plex lists The Movie Database (Seasons) for TMDB.'));
        self::assertSame(['Tiny Media Manager for tinyMediaManager', 'Handbrake for HandBrake'], self::misspelledApps('Kodi and Tiny Media Manager write it, and Handbrake reads it.'));
        self::assertSame([], self::misspelledApps('Kodi and tinyMediaManager write it, HandBrake and MKVToolNix read it, and the handbrake setting is a key.'));
        self::assertTrue(self::namesTheTvdbOutsideTheCredit('src/Web/Presenters/A.php', 'Pin to TheTVDB'));
        self::assertFalse(self::namesTheTvdbOutsideTheCredit('src/Web/Views/pages/settings/about.php', 'Metadata provided by TheTVDB.'));

        $page = iterator_to_array(self::markdownLines('a.md', "```text\nTheTVDB (DVD)\n```\nSuch as `TheTVDB (Aired)`, from TheTVDB.\n"));
        self::assertSame(['a.md:4' => 'Such as , from TheTVDB.', 'a.md:5' => ''], $page, 'A code block and a code span hold the names Plex gives, and the prose around them is read.');
        $php = iterator_to_array(self::phpStrings('a.php', "<?php\n// TheTVDB in a comment\n\$a = 'Pin to TheTVDB';\n"));
        self::assertSame(['a.php:3' => "'Pin to TheTVDB'"], $php, 'A comment is not read, and a string is.');
        $script = iterator_to_array(self::scriptLines('a.js', "/** TheTVDB */\n// TheTVDB\nconst a = \"TheTVDB\"; // TheTVDB\n"));
        self::assertSame(['a.js:3' => 'const a = "TheTVDB";', 'a.js:4' => ''], $script, 'A comment is not read, and the code is.');

        self::assertSame(['which Sonarr itself cannot', 'Sonarr itself cannot'], self::comparisons('Sort by Sonarr\'s Custom Format Score, which Sonarr itself cannot sort by.'));
        self::assertSame(['unlike Plex'], self::comparisons('Unlike Plex, Tabularr reads every track.'));
        self::assertSame(['better than Radarr'], self::comparisons('It renames movies better than Radarr.'));
        self::assertSame(['something Sonarr cannot'], self::comparisons('Each rule below reads something Sonarr\'s and Radarr\'s auto tagging can\'t.'));
        self::assertSame(['something Sonarr cannot'], self::comparisons('Rules Sonarr and Radarr can\'t write'));
        self::assertSame(['which Sonarr sometimes gets wrong'], self::comparisons('Alternate titles, which Sonarr, Radarr, and Plex sometimes get wrong or leave out.'));
        self::assertSame(['Sonarr itself cannot'], self::comparisons('Plex itself never shows it.'));
        self::assertSame([], self::comparisons('Names for the episodes Plex cannot match, and a link to fill in what Plex cannot match.'));
        self::assertSame([], self::comparisons('Sonarr cannot yet be told to number a series in another order.'));
        self::assertSame([], self::comparisons('Plex downloads the picture from TMDB itself, and Sonarr calls that address itself.'));
        self::assertSame([], self::comparisons('A file Plex shows as the wrong episode is skipped.'));

        self::assertGreaterThan(10_000, iterator_count($this->texts()), 'The scan reads the manual, the site\'s data, and Tabularr\'s text.');
    }

    /**
     * Each other app's name the text writes another way, as "Tiny Media Manager for tinyMediaManager".
     *
     * @return list<string>
     */
    private static function misspelledApps(string $text): array
    {
        $found = [];
        foreach (self::OTHER_APP_NAMES as $name => $others) {
            foreach ($others as $other) {
                if (preg_match('/(?<![\w-])' . preg_quote($other, '/') . '(?![\w-])/', $text) === 1) {
                    $found[] = $other . ' for ' . $name;
                }
            }
        }

        return $found;
    }

    private static function saysTestServer(string $text): bool
    {
        return preg_match('/\btest\s+servers?\b/i', $text) === 1;
    }

    /**
     * Each short form the text spells out right after it, as "TMDB, The Movie Database".
     *
     * @return list<string>
     */
    private static function spelledOut(string $text): array
    {
        $found = [];
        foreach (self::SPELLED_OUT as $short => $longs) {
            foreach ($longs as $long) {
                $pattern = '/\b' . preg_quote($short, '/') . '\b\s*(?:,|\(|—|\bor\b)\s*(?:the\s+)?' . preg_quote($long, '/') . '\b/i';
                if (preg_match($pattern, $text) === 1) {
                    $found[] = $short . ', ' . $long;
                }
            }
        }

        return $found;
    }

    /**
     * The example of each comparing phrasing the text holds.
     *
     * @return list<string>
     */
    private static function comparisons(string $text): array
    {
        $found = [];
        foreach (self::COMPARISONS as $example => $pattern) {
            if (preg_match(str_replace('APPS', self::APPS, $pattern), $text) === 1) {
                $found[] = $example;
            }
        }

        return $found;
    }

    /**
     * True when a text names TheTVDB outside the credit TVDB's terms ask for. The sentence on the
     * manual's About page that explains the credit names TheTVDB.com with it.
     */
    private static function namesTheTvdbOutsideTheCredit(string $file, string $text): bool
    {
        if (!str_contains($text, 'TheTVDB') || isset(self::KEEPS_THETVDB[$file])) {
            return false;
        }

        return !($file === 'site/content/manual/settings/about.md' && str_contains($text, 'TheTVDB.com'));
    }

    /**
     * Every text the rules read, keyed by its file and line.
     *
     * @param list<string> $trees The website's folders and files to read beside Tabularr's own text.
     * @return \Generator<string, string>
     */
    private function texts(bool $skipCode = false, array $trees = self::SITE_TREES): \Generator
    {
        foreach ($trees as $tree) {
            foreach (self::files($tree, ['md', 'json', 'yaml', 'php']) as $relative => $source) {
                yield from str_ends_with($relative, '.md') && $skipCode ? self::markdownLines($relative, $source) : self::lines($relative, $source);
            }
        }
        foreach (self::files('src', ['php']) as $relative => $source) {
            yield from self::phpStrings($relative, $source);
        }
        foreach (self::files('web/assets/js', ['js']) as $relative => $source) {
            yield from self::scriptLines($relative, $source);
        }
    }

    /**
     * @param list<string> $extensions
     * @return \Generator<string, string> Each file's source, keyed by its path in the repository.
     */
    private static function files(string $tree, array $extensions): \Generator
    {
        $root = realpath(self::REPO_ROOT);
        if (is_file(self::REPO_ROOT . '/' . $tree)) {
            yield $tree => (string) file_get_contents(self::REPO_ROOT . '/' . $tree);

            return;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::REPO_ROOT . '/' . $tree, RecursiveDirectoryIterator::SKIP_DOTS));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!in_array($file->getExtension(), $extensions, true)) {
                continue;
            }
            $path = (string) $file->getRealPath();
            yield str_replace('\\', '/', substr($path, strlen((string) $root) + 1)) => (string) file_get_contents($path);
        }
    }

    /**
     * @return \Generator<string, string>
     */
    private static function lines(string $file, string $source): \Generator
    {
        foreach (preg_split('/\R/', $source) ?: [] as $index => $line) {
            yield $file . ':' . ($index + 1) => $line;
        }
    }

    /**
     * The lines of a Markdown page without its code blocks and code spans, which hold the names
     * Plex or a file gives exactly as they are written there, such as `TheTVDB (DVD)`.
     *
     * @return \Generator<string, string>
     */
    private static function markdownLines(string $file, string $source): \Generator
    {
        $fenced = false;
        foreach (preg_split('/\R/', $source) ?: [] as $index => $line) {
            if (str_starts_with(ltrim($line), '```')) {
                $fenced = !$fenced;
                continue;
            }
            if ($fenced) {
                continue;
            }
            yield $file . ':' . ($index + 1) => (string) preg_replace('/(`+).+?\1/', '', $line);
        }
    }

    /**
     * Each string and each piece of markup of a PHP file, keyed by the line it starts on.
     *
     * @return \Generator<string, string>
     */
    private static function phpStrings(string $file, string $source): \Generator
    {
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) {
                yield $file . ':' . $token[2] => $token[1];
            }
        }
    }

    /**
     * Each line of a script that is not a comment, with a trailing line comment cut off.
     *
     * @return \Generator<string, string>
     */
    private static function scriptLines(string $file, string $source): \Generator
    {
        foreach (preg_split('/\R/', $source) ?: [] as $index => $line) {
            $trimmed = ltrim($line);
            if (str_starts_with($trimmed, '*') || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/*')) {
                continue;
            }
            $comment = strpos($line, ' // ');
            yield $file . ':' . ($index + 1) => $comment === false ? $line : substr($line, 0, $comment);
        }
    }
}
