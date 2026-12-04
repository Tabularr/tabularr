<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Words that the guides, the API pages, the website's templates, and the credits never use,
 * as site/README.md "Prose on the site" sets out.
 *
 * - "test server", "test install", "test computer", "test machine", and "test Mac" read as a
 *   note that someone tried a thing once, so a page states how a thing works and gives a
 *   result as an example of it. "A test library" is one a reader makes, and stays.
 * - A service is named by its short form alone, so "TMDB, The Movie Database" is never
 *   written. A label another program shows goes in quotes and keeps that program's spelling,
 *   such as Plex's episode order "The Movie Database (Aired)".
 * - TVDB is TVDB, in Tabularr's own names too, such as the TVDB Title heading. TheTVDB stays
 *   only where its terms ask for a credit by that name, which is a line that says "Metadata
 *   provided by" and the quoted credits "Metadata from TheTVDB" and "Candidates from TheTVDB",
 *   in a quoted label that Plex shows in those words, such as "TheTVDB (Aired)", in code, and
 *   in an address.
 */
final class SiteProseNamesTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** The pages these rules hold, which the guides' session rewrote. */
    private const array TREES = [
        'site/content/guides',
        'site/content/api',
        'site/templates',
        'site/content/credits.json',
    ];

    /**
     * The parts of a line that keep another program's spelling: an italic name, a quoted
     * message, a code span, a link's target, and an address.
     */
    private const string KEPT = '/\*[^*\n]+\*|"[^"\n]*"|`[^`\n]*`|\]\([^)\n]*\)|https?:\/\/\S+/';

    /**
     * The parts of a line that keep the name TheTVDB: a quoted label of Plex's, a quoted credit
     * of Tabularr's, a code span, a link's target, and an address.
     */
    private const string KEPT_THETVDB = '/"TheTVDB(?: \([A-Za-z]+\))?"|"the legacy TheTVDB metadata agent"|"(?:Metadata|Candidates) from TheTVDB"|`[^`\n]*`|\]\([^)\n]*\)|https?:\/\/\S+/';

    /**
     * @return iterable<string, array{string, string, string|null}> Each rule's pattern, what to write instead, and the pattern of the parts it leaves out.
     */
    public static function rules(): iterable
    {
        yield 'test server' => ['/\btest (?:server|install|computer|machine|Mac)s?\b/i', 'State how it works, and give a result as an example rather than as a test on a test server', null];
        yield 'a name spelled out' => ['/The Movie Database|The TV Database|Internet Movie Database/', 'Name the service by its short form alone, such as TMDB', self::KEPT];
        yield 'TheTVDB' => ['/TheTVDB/', 'Write TVDB. TheTVDB stays only in the credit its terms ask for, a line that says "Metadata provided by"', self::KEPT_THETVDB];
    }

    #[DataProvider('rules')]
    public function testNoPageUsesTheWords(string $pattern, string $instead, ?string $kept): void
    {
        $read = 0;
        $offenders = [];
        foreach (self::files() as $file) {
            $read++;
            foreach (self::proseLines($file) as $number => $line) {
                if ($kept !== null && str_contains($line, 'Metadata provided by')) {
                    continue;
                }
                $text = $kept !== null ? (string) preg_replace($kept, '', $line) : $line;
                if (preg_match($pattern, $text) === 1) {
                    $offenders[] = $file . ':' . $number;
                }
            }
        }

        self::assertGreaterThan(60, $read, 'the trees hold the guides, the API pages, and the templates');
        self::assertSame([], $offenders, $instead . ":\n  " . implode("\n  ", $offenders));
    }

    /** Each rule finds its words in prose and leaves the parts that keep another spelling. */
    public function testEachRuleFindsItsWordsAndLeavesWhatItKeeps(): void
    {
        $rules = iterator_to_array(self::rules());
        $finds = static function (string $rule, string $line) use ($rules): bool {
            [$pattern, , $kept] = $rules[$rule];
            if ($kept !== null && str_contains($line, 'Metadata provided by')) {
                return false;
            }

            return preg_match($pattern, $kept !== null ? (string) preg_replace($kept, '', $line) : $line) === 1;
        };

        self::assertTrue($finds('test server', 'On the test server, Plex showed four episodes.'));
        self::assertTrue($finds('test server', 'A Test Server published this way answered.'));
        self::assertTrue($finds('test server', 'The tile from the block above, on a test install with 25 titles.'));
        self::assertTrue($finds('test server', 'On the 16 GB test Mac, Docker Desktop gave its Linux machine 8 GB.'));
        self::assertTrue($finds('test server', 'It took three minutes on the test machines.'));
        self::assertFalse($finds('test server', 'Try it on a test library first.'));

        self::assertTrue($finds('a name spelled out', 'TVDB and TMDB, The Movie Database, count differently.'));
        self::assertFalse($finds('a name spelled out', 'Set Episode ordering to "The Movie Database (Aired)".'));

        self::assertTrue($finds('TheTVDB', 'Sonarr names files in TheTVDB\'s order.'));
        self::assertTrue($finds('TheTVDB', '<p>A TMDB or TheTVDB connection reads each title.</p>'));
        self::assertFalse($finds('TheTVDB', 'Sonarr names files in TVDB\'s order.'));
        self::assertTrue($finds('TheTVDB', 'Under the *TheTVDB Title* heading of the column list.'));
        self::assertTrue($finds('TheTVDB', 'Under the "TheTVDB Details" group of the column list.'));
        self::assertTrue($finds('TheTVDB', 'It says "TheTVDB\'s text, because its connection has no API key of your own."'));
        self::assertTrue($finds('TheTVDB', '| Sonarr | Sonarr has no setting for it, because it always asks TheTVDB. |'));
        self::assertFalse($finds('TheTVDB', 'A show that says "TheTVDB (Aired)" or "TheTVDB" keeps that order.'));
        self::assertFalse($finds('TheTVDB', 'Plex calls it "the legacy TheTVDB metadata agent".'));
        self::assertFalse($finds('TheTVDB', '- "Candidates from TheTVDB" on *Metadata Matches*, and "Metadata from TheTVDB" in the media panel.'));
        self::assertFalse($finds('TheTVDB', 'See [Plex after TVDB](plex-after-thetvdb.md) and https://thetvdb.com/TheTVDB.'));
        self::assertFalse($finds('TheTVDB', '<p>Metadata provided by <a href="https://thetvdb.com">TheTVDB</a>.</p>'));
        self::assertFalse($finds('TheTVDB', 'The class `TheTVDBClient` reads it.'));
    }

    /** The About page keeps the credit TVDB's terms ask for, in TVDB's own name. */
    public function testTheAboutPageKeepsTheCreditByName(): void
    {
        $about = (string) file_get_contents(self::REPO_ROOT . '/site/templates/about.php');

        self::assertStringContainsString('Metadata provided by <a href="https://thetvdb.com" rel="noopener">TheTVDB</a>', $about);
    }

    /**
     * The lines a person reads, by number: fenced code and the comments of a template are left
     * out, because a developer reads those.
     *
     * @return array<int, string>
     */
    private static function proseLines(string $file): array
    {
        $text = (string) file_get_contents(self::REPO_ROOT . '/' . $file);
        if (str_ends_with($file, '.php')) {
            $text = (string) preg_replace_callback(
                '#/\*.*?\*/#s',
                static fn(array $comment): string => str_repeat("\n", substr_count($comment[0], "\n")),
                $text,
            );
        }

        $lines = [];
        $inFence = false;
        foreach (explode("\n", $text) as $index => $line) {
            if (str_starts_with(ltrim($line), '```')) {
                $inFence = !$inFence;
                continue;
            }
            if (!$inFence) {
                $lines[$index + 1] = $line;
            }
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private static function files(): array
    {
        $files = [];
        foreach (self::TREES as $tree) {
            $path = self::REPO_ROOT . '/' . $tree;
            if (is_file($path)) {
                $files[] = $tree;
                continue;
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($iterator as $entry) {
                if ($entry instanceof SplFileInfo && in_array($entry->getExtension(), ['md', 'php', 'json'], true)) {
                    $relative = substr(str_replace('\\', '/', $entry->getPathname()), strlen(str_replace('\\', '/', self::REPO_ROOT)) + 1);
                    $files[] = $relative;
                }
            }
        }
        sort($files);

        return $files;
    }
}
