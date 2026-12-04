<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use DocProse;
use DocProseParseError;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../tools/doc-prose.php';

/**
 * The guard on the document sweep's guard.
 *
 * `tools/doc-prose-diff.php` is what makes a whole-document rewrite reviewable: it says the
 * rewrite moved nothing a tool reads. A guard that answers "prose only" for a changed
 * heading is worse than no guard, because the diff is then reviewed for prose alone on a
 * promise nothing checked. Every failing case below is paired with the same edit landed on
 * the prose instead, so the test says the guard is reading the change rather than refusing
 * everything.
 *
 * The cases encode the headings, fences, tables, marker regions and link targets that code
 * and other documents cite by their exact text.
 */
final class DocProseDiffTest extends TestCase
{
    /**
     * The baseline: the prose is rewritten and every pinned element stands.
     */
    public function testARewrittenParagraphIsNoDifference(): void
    {
        self::assertSame([], self::compareFixture('paragraph', 'after.md'));
    }

    /**
     * Code and other documents cite a section by its heading text.
     */
    public function testAChangedHeadingIsReported(): void
    {
        self::assertSame([], self::compareFixture('heading-changed', 'allowed.md'));

        $problems = self::compareFixture('heading-changed', 'after.md');

        self::assertCount(1, $problems);
        self::assertStringContainsString('heading changed at line 5', $problems[0]);
        self::assertStringContainsString('Where the data root resolves', $problems[0]);
    }

    /**
     * A heading that kept its text but changed its place still moves the section a reader
     * is sent to.
     */
    public function testAReorderedHeadingIsReported(): void
    {
        self::assertSame([], self::compareFixture('heading-reordered', 'allowed.md'));

        $problems = self::compareFixture('heading-reordered', 'after.md');

        self::assertCount(1, $problems);
        self::assertStringContainsString('heading changed', $problems[0]);
        self::assertStringContainsString('From a backup', $problems[0]);
    }

    /**
     * A command in a fence is run by whoever reads it, so no word of it is prose.
     */
    public function testAChangedLineInsideACodeFenceIsReported(): void
    {
        self::assertSame([], self::compareFixture('fence-line', 'allowed.md'));

        $problems = self::compareFixture('fence-line', 'after.md');

        self::assertCount(1, $problems);
        self::assertStringContainsString('code fence changed at line 8', $problems[0]);
        self::assertStringContainsString('capture after', $problems[0]);
    }

    /**
     * A table is data. A cell that wants rewording is reported and left alone.
     */
    public function testAChangedTableCellIsReported(): void
    {
        self::assertSame([], self::compareFixture('table-cell', 'allowed.md'));

        $problems = self::compareFixture('table-cell', 'after.md');

        self::assertCount(1, $problems);
        self::assertStringContainsString('table changed at line 7', $problems[0]);
        self::assertStringContainsString('The development preview server.', $problems[0]);
    }

    /**
     * `ChangelogFormatTest` parses the region between the markers in
     * `COMMIT_GUIDELINES.md`, so what sits between them is not prose.
     */
    public function testAChangedLineInsideAMarkerRegionIsReported(): void
    {
        self::assertSame([], self::compareFixture('marker-region', 'allowed.md'));

        $problems = self::compareFixture('marker-region', 'after.md');

        self::assertCount(1, $problems);
        self::assertStringContainsString('marker region "categories" changed at line 8', $problems[0]);
        self::assertStringContainsString('Internals', $problems[0]);
    }

    /**
     * The link text is prose and the target is not.
     */
    public function testAChangedLinkTargetIsReported(): void
    {
        self::assertSame([], self::compareFixture('link-target', 'allowed.md'));

        $problems = self::compareFixture('link-target', 'after.md');

        self::assertCount(2, $problems);
        self::assertSame('link removed: DATA_DIRECTORY.md', $problems[0]);
        self::assertSame('link added: DATA_DIRECTORY.md#layout', $problems[1]);
    }

    /**
     * A sentence may stop citing an identifier, and the report is how a reviewer sees which
     * ones it stopped citing.
     */
    public function testARemovedCodeSpanPassesAndIsReported(): void
    {
        $before = self::readFixture('code-span', 'before.md');
        $after = self::readFixture('code-span', 'after.md');

        self::assertSame([], DocProse::compare($before, $after));
        self::assertSame(['`Config::settingBool()`'], DocProse::removedCodeSpans($before, $after));
    }

    /**
     * Joining two sentences rewraps the paragraph, and Markdown reads a line break inside a
     * code span as a space, so a span the new wrap breaks across two lines is still there.
     */
    public function testACodeSpanRewrappedAcrossALineBreakIsNotReportedAsRemoved(): void
    {
        $before = "# Title\n\nRun `php tools/gate.php check` first. It reads the diff.\n";
        $after = "# Title\n\nRun `php tools/gate.php\ncheck` first, because it reads the diff.\n";

        self::assertSame([], DocProse::compare($before, $after));
        self::assertSame([], DocProse::removedCodeSpans($before, $after));
    }

    /**
     * A reference-style definition is a link target too.
     */
    public function testAChangedReferenceDefinitionIsReported(): void
    {
        $before = "# Title\n\nSee [the contract][contract].\n\n[contract]: LIBRARY_SCAN_CONTRACT.md\n";
        $after = "# Title\n\nRead [the contract][contract].\n\n[contract]: TASK_ENGINE.md\n";

        $problems = DocProse::compare($before, $after);

        self::assertCount(2, $problems);
        self::assertSame('link removed: [contract]: LIBRARY_SCAN_CONTRACT.md', $problems[0]);
        self::assertSame('link added: [contract]: TASK_ENGINE.md', $problems[1]);
    }

    /**
     * A document's status header says whether it shipped, and `docs/README.md` describes it
     * as a line other readers rely on.
     */
    public function testAChangedStatusLineIsReported(): void
    {
        $before = "# A plan\n\n**Status:** shipped 2026-09-01\n\nThe decision and why.\n";
        $after = "# A plan\n\n**Status:** open\n\nThe decision, and the reason for it.\n";

        $problems = DocProse::compare($before, $after);

        self::assertCount(1, $problems);
        self::assertStringContainsString('status line changed at line 3', $problems[0]);
        self::assertStringContainsString('**Status:** open', $problems[0]);
    }

    /**
     * A rewrite may not drop a heading, and a count that fell says which one went.
     */
    public function testARemovedHeadingIsReported(): void
    {
        $before = "# Title\n\n## One\n\nText.\n\n## Two\n\nMore text.\n";
        $after = "# Title\n\n## One\n\nText.\n\nMore text.\n";

        $problems = DocProse::compare($before, $after);

        self::assertCount(1, $problems);
        self::assertStringContainsString('the document lost 1', $problems[0]);
        self::assertStringContainsString('## Two', $problems[0]);
    }

    /**
     * A `#` inside a fence is a shell comment, not a heading.
     */
    public function testAHashInsideAFenceIsNotAHeading(): void
    {
        $source = "# Title\n\n```bash\n# install first\ncomposer install\n```\n";

        self::assertSame([['line' => 1, 'text' => '# Title']], DocProse::headings($source));
    }

    /**
     * A sentence carrying two code spans is not a fence, whatever its backtick count.
     */
    public function testTwoCodeSpansOnOneLineDoNotOpenAFence(): void
    {
        $before = "# Title\n\nRead ```a``` and ```b``` before the change.\n";
        $after = "# Title\n\nRead ```a``` and ```b``` first.\n";

        self::assertSame([], DocProse::fences($before));
        self::assertSame([], DocProse::compare($before, $after));
    }

    /**
     * A version with no element list has to be an error, because reporting it as unchanged
     * would pass every real difference in the document.
     */
    public function testAnUnclosedFenceIsAnError(): void
    {
        $this->expectException(DocProseParseError::class);

        DocProse::compare("# Title\n\n```bash\ncomposer install\n", "# Title\n\n```bash\ncomposer install\n");
    }

    /**
     * A marker region that never closes leaves the region a test parses unbounded.
     */
    public function testAnUnclosedMarkerRegionIsAnError(): void
    {
        $this->expectException(DocProseParseError::class);

        DocProse::compare("# Title\n\n<!-- categories:begin -->\n- Docs\n", "# Title\n\n<!-- categories:begin -->\n- Docs\n");
    }

    /**
     * Compares a fixture case's `before` against one of its other versions.
     *
     * A case that must fail also carries an `allowed` version, so the test says that the
     * edit it targets passes when it lands on the prose instead.
     *
     * @return list<string>
     */
    private static function compareFixture(string $case, string $version): array
    {
        return DocProse::compare(
            self::readFixture($case, 'before.md'),
            self::readFixture($case, $version),
        );
    }

    /**
     * Reads one fixture version with the line endings the comparison sees.
     */
    private static function readFixture(string $case, string $version): string
    {
        $path = __DIR__ . '/../../Fixtures/DocProseDiff/' . $case . '/' . $version;
        $source = file_get_contents($path);

        self::assertIsString($source, $path);

        return str_replace("\r\n", "\n", $source);
    }
}
