<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Wordings a newcomer misreads in the manual, the guides, and the topic docs, each with the
 * whole sentence that replaces it. Released changelog entries keep the words they shipped
 * with.
 */
final class WholeSentenceWordingTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** A space, or a line break inside a paragraph, with the marker of a wrapped list item. */
    private const string GAP = '(?:[ \t]+|[ \t]*\R[ \t]*)';

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function wordings(): iterable
    {
        // "On, the default, the fix ends with a step ... Off, a video ... fails" leaves the
        // reader to supply what is on and what then happens. A page says "When the option is
        // on, ..." or "When it is off, ..." instead. A table cell such as "| Off, the default |"
        // names a value, so the start of a cell does not count here.
        yield 'an option explained by a bare On or Off' => [
            '/(?:^|[.!?]' . self::GAP . ')(?:On|Off),/m',
            ['site/content'],
            'Say "When the option is on" or "When it is off"',
        ];
        // "When off, it is cleared." has no subject either, so the reader supplies what is off
        // and what is cleared. It stood in about 25 cells of the settings tables, so the
        // pattern reads every cell and every sentence.
        yield 'an option explained by a bare When on or When off' => [
            '/(?<![A-Za-z])When' . self::GAP . '(?:on|off),/i',
            ['site/content'],
            'Write "When this setting is off, the search text is cleared." with what is off and what happens',
        ];
        // "Off by default, so only short episodes are listed." has no subject, so the reader
        // supplies what is off. A page says "The option is off by default" instead.
        yield 'a default said as a bare On or Off by default' => [
            '/(?:^|[.!?]' . self::GAP . ')(?:On|Off)' . self::GAP . 'by' . self::GAP . 'default\b/m',
            ['site/content'],
            'Write "The option is off by default" or "It is on by default"',
        ];
        // Tabularr and the manual's Title Tags page say "arrives turned off", so a rule or a
        // schedule an import adds is not read as never arriving. The past "arrived off" reads
        // the same way.
        yield 'arrives off' => [
            '/\barriv(?:e|es|ed)' . self::GAP . 'off\b/',
            ['site/content', 'docs'],
            'Write "arrives turned off"',
        ];
        // "It needs Ask Connections to Rescan" leaves the reader to work out that "it" is the
        // renaming, which is what waits for that option.
        yield 'it needs Ask Connections to Rescan' => [
            '/\bIt' . self::GAP . '(?:needs|only' . self::GAP . 'works' . self::GAP . 'with)' . self::GAP . '\*?Ask' . self::GAP . 'Connections/',
            ['site/content', 'docs'],
            'Say "The renaming happens only when Ask Connections to Rescan is on"',
        ];
        // A sentence that ends on its preposition, as Setup no longer does.
        yield 'the address your apps call Tabularr at' => [
            '/\bcalls?' . self::GAP . 'Tabularr' . self::GAP . 'at\b/',
            ['site/content', 'docs'],
            'Write "the address at which your apps call Tabularr"',
        ];
    }

    /**
     * @param list<string> $trees
     */
    #[DataProvider('wordings')]
    public function testNoPageUsesTheWording(string $pattern, array $trees, string $instead): void
    {
        $read = 0;
        $offenders = [];
        foreach (self::files($trees) as $file) {
            $read++;
            $text = (string) file_get_contents(self::REPO_ROOT . '/' . $file);
            if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[0] as [, $offset]) {
                    $offenders[] = $file . ':' . (substr_count(substr($text, 0, $offset), "\n") + 1);
                }
            }
        }

        self::assertGreaterThan(100, $read, 'the trees hold hundreds of pages');
        self::assertSame([], $offenders, $instead . ":\n  " . implode("\n  ", $offenders));
    }

    /** Each pattern finds the wording it names and leaves the sentence that replaces it. */
    public function testEachPatternFindsItsWordingAndNotTheReplacement(): void
    {
        $patterns = array_map(static fn(array $wording): string => $wording[0], iterator_to_array(self::wordings()));

        self::assertMatchesRegularExpression($patterns['an option explained by a bare On or Off'], 'It is lost. On, the default, the fix ends.');
        self::assertMatchesRegularExpression($patterns['an option explained by a bare On or Off'], "Off, it has none.");
        self::assertDoesNotMatchRegularExpression($patterns['an option explained by a bare On or Off'], 'When the option is on, the fix ends. When it is off, a video fails.');
        self::assertDoesNotMatchRegularExpression($patterns['an option explained by a bare On or Off'], '| *Off* | Nothing is sent. |');

        $bareWhen = $patterns['an option explained by a bare When on or When off'];
        self::assertMatchesRegularExpression($bareWhen, '| *Enabled* | When off, the rule is kept but does not run. |');
        self::assertMatchesRegularExpression($bareWhen, "The search text stays. When
off, it is cleared.");
        self::assertMatchesRegularExpression($bareWhen, 'When on, it asks first.');
        self::assertDoesNotMatchRegularExpression($bareWhen, '| The search text stays. When this setting is off, the search text is cleared. |');
        self::assertDoesNotMatchRegularExpression($bareWhen, 'When it is off, a video fails.');

        $default = $patterns['a default said as a bare On or Off by default'];
        self::assertMatchesRegularExpression($default, "### Flag Longer Episodes Too\n\nOff by default, so only short episodes are listed.");
        self::assertMatchesRegularExpression($default, 'Writes a list after each backup. Off by default. A list');
        self::assertDoesNotMatchRegularExpression($default, 'The option is off by default, so only short episodes are listed.');
        self::assertDoesNotMatchRegularExpression($default, '| Blank | Off by default | Beside the video |');

        self::assertMatchesRegularExpression($patterns['arrives off'], "A tag rule it adds arrives\noff, and so does a schedule.");
        self::assertMatchesRegularExpression($patterns['arrives off'], 'The event names what arrived off.');
        self::assertDoesNotMatchRegularExpression($patterns['arrives off'], 'A tag rule it adds arrives turned off.');
        self::assertDoesNotMatchRegularExpression($patterns['arrives off'], 'The event names what arrived turned off.');

        self::assertMatchesRegularExpression($patterns['it needs Ask Connections to Rescan'], 'It only works with *Ask Connections to Rescan* on.');
        self::assertDoesNotMatchRegularExpression($patterns['it needs Ask Connections to Rescan'], 'The renaming happens only when *Ask Connections to Rescan* is on.');

        self::assertMatchesRegularExpression($patterns['the address your apps call Tabularr at'], 'Check the address your apps call Tabularr at.');
        self::assertDoesNotMatchRegularExpression($patterns['the address your apps call Tabularr at'], 'Check the address at which your apps call Tabularr.');
    }

    /**
     * @param list<string> $trees
     * @return list<string>
     */
    private static function files(array $trees): array
    {
        $files = [];
        foreach ($trees as $tree) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::REPO_ROOT . '/' . $tree, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (!$file instanceof SplFileInfo || $file->getExtension() !== 'md') {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(self::REPO_ROOT) + 1));
                if (!str_starts_with($relative, 'site/content/changelog/')) {
                    $files[] = $relative;
                }
            }
        }
        sort($files);

        return $files;
    }
}
