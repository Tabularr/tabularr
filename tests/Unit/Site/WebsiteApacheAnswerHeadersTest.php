<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Site\Brand\BrandKit;
use Site\Http\Response;
use Site\Release\ReleasePlan;

/**
 * Apache's own answers on the three websites, such as the redirect that adds a slash to a folder and the
 * refusal of a hidden name, carry only the headers that the rules set with `always`. So each website's
 * rules send Strict-Transport-Security and X-Content-Type-Options that way, for every answer and outside
 * any block of file names, and drop the copy index.php sent first with a plain `unset`, so that no answer
 * carries one of them twice. The refusal of an address with an encoded slash comes before Apache reads
 * the rules, so no rule reaches it. The rules leave out the word `onsuccess`, which is what a plain
 * `unset` means to Apache, because LiteSpeed, which serves the websites, does not document it.
 */
final class WebsiteApacheAnswerHeadersTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The headers every answer carries, Apache's own included. */
    private const array ALWAYS = ['Strict-Transport-Security', 'X-Content-Type-Options'];

    /** The headers index.php sends on a page, which the rules give only the files Apache serves itself. */
    private const array PAGE_ONLY = ['Content-Security-Policy', 'Referrer-Policy'];

    /** @return iterable<string, array{string}> */
    public static function websites(): iterable
    {
        yield 'tabularr.com' => ['site/public/.htaccess'];
        yield 'the preset website' => ['presets/public/.htaccess'];
        yield 'the feedback website' => ['feedback/public/.htaccess'];
    }

    #[DataProvider('websites')]
    public function testApachesOwnAnswersCarryTheHeadersOnce(string $file): void
    {
        $lines = self::topLevelHeaderLines((string) file_get_contents(self::ROOT . '/' . $file));

        foreach (self::ALWAYS as $name) {
            $unset = array_search('Header unset ' . $name, $lines, true);
            $set = array_search('Header always set ' . $name . ' "' . Response::SECURITY_HEADERS[$name] . '"', $lines, true);

            self::assertIsInt($unset, $file . ' drops the copy index.php sent of ' . $name);
            self::assertSame($unset + 1, $set, $file . ' sends ' . $name . ' on every answer, right after it drops the copy');
        }
    }

    /** A plain `Header set` of the same name, anywhere in the rules, would put a second copy on a file's answer. */
    #[DataProvider('websites')]
    public function testNoRuleSetsTheHeadersASecondWay(string $file): void
    {
        $rules = (string) file_get_contents(self::ROOT . '/' . $file);

        foreach (self::ALWAYS as $name) {
            self::assertSame(1, preg_match_all('~^\s*Header\s+(?!unset\s)\S.*\b' . preg_quote($name, '~') . '\b~mi', $rules), $file . ' sets ' . $name . ' once');
        }
    }

    /**
     * index.php sends Content-Security-Policy and Referrer-Policy on every page itself. Under PHP-FPM or
     * CGI, Apache keeps a script's headers in the table that a plain `Header set` does not replace, so a
     * rule outside a block of file names would put a second copy on every page. Each website therefore
     * sets the two only inside a block of the static files' names, which leaves index.php out.
     */
    #[DataProvider('websites')]
    public function testThePagePoliciesAreSetOnlyForTheStaticFiles(string $file): void
    {
        $rules = (string) file_get_contents(self::ROOT . '/' . $file);
        $topLevel = self::topLevelHeaderLines($rules);

        foreach (self::PAGE_ONLY as $name) {
            foreach ($topLevel as $line) {
                self::assertStringNotContainsStringIgnoringCase(' ' . $name . ' ', $line . ' ', $file . ' sets ' . $name . ' outside a block of file names: ' . $line);
            }
            $blocks = self::blocksSetting($rules, $name);
            self::assertNotSame([], $blocks, $file . ' gives the static files ' . $name);
            foreach ($blocks as $pattern) {
                self::assertSame(0, preg_match('~' . $pattern . '~', 'index.php'), $file . ' sets ' . $name . ' on index.php, in the block ' . $pattern);
            }
        }
    }

    /**
     * Every kind of file the release tree of tabularr.com holds in its web root, other than index.php and
     * the rules themselves, gets the two policies from the rules, as it did when they were set for
     * every answer, because Apache serves those files without index.php.
     */
    public function testEveryStaticFileOfTheSiteGetsThePagePolicies(): void
    {
        $rules = (string) file_get_contents(self::ROOT . '/site/public/.htaccess');
        $names = [BrandKit::ZIP];
        foreach (array_keys((new ReleasePlan(self::ROOT . '/site'))->files()) as $path) {
            if (str_starts_with($path, 'public/') && !in_array(basename($path), ['index.php', '.htaccess'], true)) {
                $names[] = basename($path);
            }
        }
        self::assertGreaterThan(200, count($names), 'The release plan lists the web root\'s files');

        foreach (self::PAGE_ONLY as $name) {
            $blocks = self::blocksSetting($rules, $name);
            $missed = array_values(array_unique(array_map(
                static fn(string $file): string => pathinfo($file, PATHINFO_EXTENSION),
                array_filter($names, static fn(string $file): bool => !array_any($blocks, static fn(string $pattern): bool => preg_match('~' . $pattern . '~', $file) === 1)),
            )));
            self::assertSame([], $missed, 'The kinds of file the site serves without ' . $name);
        }
    }

    /**
     * The pattern of each block of file names whose rules set the header.
     *
     * @return list<string>
     */
    private static function blocksSetting(string $rules, string $name): array
    {
        preg_match_all('~^\s*<FilesMatch\s+"([^"]+)">(.*?)^\s*</FilesMatch>~ims', $rules, $blocks, PREG_SET_ORDER);
        $patterns = [];
        foreach ($blocks as [, $pattern, $body]) {
            if (preg_match('~^\s*Header\s+(?:always\s+)?set\s+' . preg_quote($name, '~') . '\s~mi', $body) === 1) {
                $patterns[] = str_replace('~', '\~', $pattern);
            }
        }

        return $patterns;
    }

    /**
     * The `Header` lines of the rules that hold for every answer, which are those outside a block of
     * file names, each with its spaces collapsed.
     *
     * @return list<string>
     */
    private static function topLevelHeaderLines(string $rules): array
    {
        $depth = 0;
        $lines = [];
        foreach (explode("\n", $rules) as $line) {
            $line = trim((string) preg_replace('~\s+~', ' ', $line));
            if (preg_match('~^<Files(Match)?\b~i', $line) === 1) {
                $depth++;
            } elseif (preg_match('~^</Files(Match)?>~i', $line) === 1) {
                $depth--;
            } elseif ($depth === 0 && str_starts_with($line, 'Header ')) {
                $lines[] = $line;
            }
        }

        return $lines;
    }
}
