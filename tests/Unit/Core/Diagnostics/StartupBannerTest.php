<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\StartupBanner;
use PHPUnit\Framework\TestCase;

/**
 * The banner's whole value is that it can be found and read at a glance in a busy
 * log, so its geometry is the behavior under test: a constant width, aligned edges,
 * and. The one deliberate exception. A long value that overflows rather than being
 * silently cut, because the longest fields are the database path and the log
 * directory and those are what the banner is read to check.
 */
final class StartupBannerTest extends TestCase
{
    public function testAFieldUsesFiveColumnsOfIndent(): void
    {
        $lines = (new StartupBanner())->render('App', ['Key' => 'value']);

        self::assertStringStartsWith('|     Key: value', $lines[5]);
    }

    public function testMultibyteLabelsAlignContinuationLinesByCharacters(): void
    {
        $lines = (new StartupBanner())->render('App', ['État' => str_repeat('word ', 40)]);
        $fieldLines = array_slice($lines, 5, -1);

        self::assertGreaterThan(1, count($fieldLines));
        foreach ($fieldLines as $index => $line) {
            self::assertSame(StartupBanner::WIDTH, mb_strlen($line, 'UTF-8'));
            self::assertSame(12, mb_strpos($line, 'word', encoding: 'UTF-8'), 'Value column on line ' . $index);
        }
    }

    public function testWordsThatExactlyFillTheValueColumnShareOneLine(): void
    {
        $value = str_repeat('a', 40) . ' ' . str_repeat('b', 59);
        $lines = (new StartupBanner())->render('App', ['K' => $value]);

        self::assertCount(7, $lines);
        self::assertSame('|     K: ' . $value . '|', $lines[5]);
    }

    public function testAOneColumnOverflowMovesTheLastWordToAContinuation(): void
    {
        $value = str_repeat('a', 40) . ' ' . str_repeat('b', 60);
        $lines = (new StartupBanner())->render('App', ['K' => $value]);

        self::assertCount(8, $lines);
        self::assertSame(str_repeat('b', 60), trim($lines[6], '| '));
    }

    public function testWideLabelsPreserveValuesWhenOnlyOneOrZeroColumnsRemain(): void
    {
        foreach ([100, 101] as $length) {
            $lines = (new StartupBanner())->render('App', [str_repeat('L', $length) => 'a b']);

            self::assertSame($length === 100 ? 'a|' : 'a b', substr($lines[5], $length + 8, 3));
            self::assertCount($length === 100 ? 8 : 7, $lines);
        }
    }

    public function testAPathTailCanShareItsLineWithTheFollowingWord(): void
    {
        $path = str_repeat('a', 60) . '/' . str_repeat('b', 60);
        $lines = (new StartupBanner())->render('App', ['K' => 'first ' . $path . ' last']);

        self::assertCount(9, $lines);
        self::assertSame('K: first', trim($lines[5], '| '));
        self::assertSame(str_repeat('a', 60) . '/', trim($lines[6], '| '));
        self::assertSame(str_repeat('b', 60) . ' last', trim($lines[7], '| '));
    }

    public function testMultibyteWordsWrapByCharactersAndRetainEveryWord(): void
    {
        $value = str_repeat('é', 45) . ' ' . str_repeat('à', 45) . ' end';
        $lines = (new StartupBanner())->render('App', ['K' => $value]);

        self::assertCount(7, $lines);
        self::assertSame('|     K: ' . $value . str_repeat(' ', 5) . '|', $lines[5]);
    }

    public function testTwoPathSegmentsWrapWhenTheCombinedLengthExceedsTheColumn(): void
    {
        $path = str_repeat('é', 50) . '/' . str_repeat('à', 49) . '/';
        $lines = (new StartupBanner())->render('App', ['K' => $path]);

        self::assertCount(8, $lines);
        self::assertSame(str_repeat('é', 50) . '/', trim(substr($lines[5], 9), '| '));
        self::assertSame(str_repeat('à', 49) . '/', trim($lines[6], '| '));
    }

    public function testPathSegmentsCanExactlyFillTheColumnBeforeTheNextSegmentWraps(): void
    {
        $path = str_repeat('a', 49) . '/' . str_repeat('b', 49) . '/' . 'end';
        $lines = (new StartupBanner())->render('App', ['K' => $path]);

        self::assertCount(8, $lines);
        self::assertSame('|     K: ' . substr($path, 0, 100) . '|', $lines[5]);
        self::assertSame('end', trim($lines[6], '| '));
    }

    public function testRendersRuledBoxAroundTitleAndFields(): void
    {
        $lines = (new StartupBanner())->render('Tabularr v0.1.0-beta', [
            'Version'  => '0.1.0-beta',
            'Database' => '/home/media/databases/tabularr.db',
        ]);

        // rule, blank, title, blank, rule, 2 fields, rule
        self::assertCount(8, $lines);
        self::assertSame($lines[0], $lines[4], 'The header rule and the separator rule must match.');
        self::assertSame($lines[0], $lines[7], 'The closing rule must match the opening one.');
        // Derived from WIDTH, never a literal: the box is sized by the widest field the
        // banner has to carry (see StartupBanner::WIDTH), so a deliberate resize must not
        // have to hunt down a second copy of the number in a regex.
        self::assertMatchesRegularExpression(
            '/^\|={' . (StartupBanner::WIDTH - 2) . '}\|$/',
            $lines[0],
        );
        self::assertStringContainsString('Tabularr v0.1.0-beta', $lines[2]);
        self::assertStringContainsString('Version: 0.1.0-beta', $lines[5]);
        self::assertStringContainsString('Database: /home/media/databases/tabularr.db', $lines[6]);
    }

    public function testEveryLineIsExactlyOneWidthWide(): void
    {
        $lines = (new StartupBanner())->render('Tabularr', [
            'Version'  => '0.1.0-beta',
            'Runtime'  => 'FrankenPHP worker mode',
            'Platform' => 'Linux 6.1.0-51-amd64 (x86_64)',
        ]);

        foreach ($lines as $index => $line) {
            self::assertSame(
                StartupBanner::WIDTH,
                mb_strlen($line, 'UTF-8'),
                sprintf('Line %d is not %d characters wide: %s', $index, StartupBanner::WIDTH, $line),
            );
        }
    }

    /**
     *  The box is padded by characters, not bytes. This app writes em dashes into its
     * log lines. Three bytes, one column. So byte padding closes the box two columns
     * early on exactly the lines that carry one, and the alignment the banner exists
     * for is gone.
     */
    public function testMultibyteValuesDoNotShortenTheLine(): void
    {
        $lines = (new StartupBanner())->render('Tabularr — v0.1.0-beta', [
            'Runtime' => 'PHP built-in development server — one request per execution',
            'Process' => 'PID 42972 (user: Ståle)',
        ]);

        foreach ($lines as $line) {
            self::assertSame(StartupBanner::WIDTH, mb_strlen($line, 'UTF-8'), $line);
        }

        // The lines carrying the multibyte characters must really be wider in bytes
        // than in columns, or a byte-padding regression would still pass above.
        foreach ([2, 5, 6] as $index) {
            self::assertGreaterThan(StartupBanner::WIDTH, strlen($lines[$index]), $lines[$index]);
        }
    }

    public function testEveryLineIsDelimitedByBoxEdges(): void
    {
        $lines = (new StartupBanner())->render('Tabularr', ['Version' => '0.1.0-beta']);

        foreach ($lines as $line) {
            self::assertStringStartsWith('|', $line);
            self::assertStringEndsWith('|', $line);
        }
    }

    public function testTitleIsCentered(): void
    {
        $lines = (new StartupBanner())->render('Tabularr', []);
        $title = $lines[2];

        $leading = strlen($title) - strlen(ltrim($title, '| '));
        $trailing = strlen($title) - strlen(rtrim($title, '| '));

        // STR_PAD_BOTH puts any odd character on the right, so allow a one-off.
        self::assertLessThanOrEqual(1, abs($leading - $trailing));
        self::assertStringContainsString('Tabularr', $title);
    }

    /**
     *  The line that prompted this: the background-services summary is two sentences
     * and ran ~80 columns past the right edge, which stops the box reading as a box.
     */
    public function testLongValueWrapsInsideTheBox(): void
    {
        $summary = 'scheduler=[SchedulerLauncher] Scheduler launched (pid=549688). '
            . 'watcher=[WatcherSupervisor] No inotify-enabled paths — not launching.';

        $lines = (new StartupBanner())->render('Tabularr', ['Background Services' => $summary]);

        // rule, blank, title, blank, rule, 2 field lines, rule
        self::assertCount(8, $lines);
        foreach ($lines as $line) {
            self::assertSame(StartupBanner::WIDTH, mb_strlen($line, 'UTF-8'), $line);
        }

        // Nothing is lost: the two lines' contents reassemble into the original value.
        $rejoined = trim(trim($lines[5], '|')) . ' ' . trim(trim($lines[6], '|'));
        self::assertSame('Background Services: ' . $summary, $rejoined);
    }

    /** A wrapped value sits under the value column, not under the label. */
    public function testContinuationLinesAlignUnderTheValue(): void
    {
        $lines = (new StartupBanner())->render('Tabularr', [
            'Background Services' => str_repeat('scheduler-said-something ', 8),
        ]);

        $firstValueColumn = strpos($lines[5], 'scheduler-said-something');
        $continuationColumn = strpos($lines[6], 'scheduler-said-something');

        self::assertIsInt($firstValueColumn);
        self::assertSame($firstValueColumn, $continuationColumn);
    }

    /** Wrapping must not disturb a value that already fits. */
    public function testShortValueStaysOnOneLine(): void
    {
        $lines = (new StartupBanner())->render('Tabularr', [
            'Version' => '0.1.0-beta',
            'Runtime' => 'FrankenPHP worker mode',
        ]);

        self::assertCount(8, $lines);
    }

    /**
     *  A path has no spaces, so it wraps at its own separators. Never mid-segment,
     * and never truncated. Truncating would hide exactly the detail an operator opened
     * the banner for: which database this process actually bound.
     */
    public function testOverlongPathWrapsAtSeparatorsWithoutLosingCharacters(): void
    {
        $path = '/mnt/' . str_repeat('very-long-directory-name/', 8) . 'tabularr.db';
        $lines = (new StartupBanner())->render('Tabularr', ['Database' => $path]);

        foreach ($lines as $line) {
            self::assertSame(StartupBanner::WIDTH, mb_strlen($line, 'UTF-8'), $line);
        }

        // Every piece concatenates back into the original. Nothing added, nothing lost.
        $fieldLines = array_slice($lines, 5, count($lines) - 6);
        $rejoined = '';
        foreach ($fieldLines as $line) {
            $rejoined .= trim(trim($line, '|'));
        }
        self::assertSame('Database: ' . $path, $rejoined);

        // Broken only after a separator, so no directory name is cut in half.
        foreach (array_slice($fieldLines, 0, -1) as $line) {
            self::assertStringEndsWith('/', rtrim(trim($line, '|')));
        }
    }

    /**
     * The one case that still overflows: a single segment wider than the box has
     * nowhere legal to break. A ragged edge beats a mangled directory name.
     */
    public function testUnbreakableSegmentKeepsItsLineAndOverflows(): void
    {
        $path = '/mnt/' . str_repeat('x', 140);
        $lines = (new StartupBanner())->render('Tabularr', ['Database' => $path]);

        self::assertStringContainsString(str_repeat('x', 140), implode('', $lines));
        foreach ($lines as $line) {
            self::assertStringEndsWith('|', $line);
        }
    }

    public function testOverlongTitleOverflowsRatherThanBreakingTheBox(): void
    {
        $title = str_repeat('Tabularr ', 15);
        $lines = (new StartupBanner())->render($title, []);

        self::assertStringContainsString(trim($title), $lines[2]);
        self::assertStringStartsWith('|', $lines[2]);
        self::assertStringEndsWith('|', $lines[2]);
    }

    public function testFieldOrderIsPreserved(): void
    {
        $lines = (new StartupBanner())->render('Tabularr', [
            'First'  => 'a',
            'Second' => 'b',
            'Third'  => 'c',
        ]);

        self::assertStringContainsString('First: a', $lines[5]);
        self::assertStringContainsString('Second: b', $lines[6]);
        self::assertStringContainsString('Third: c', $lines[7]);
    }

    public function testRendersWithNoFields(): void
    {
        $lines = (new StartupBanner())->render('Tabularr', []);

        self::assertCount(6, $lines);
        self::assertSame($lines[0], $lines[5]);
    }
}
