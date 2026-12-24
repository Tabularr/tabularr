<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;
use Tests\Support\Web\ViewEchoScanner;

/**
 * Every `echo` in the views is escaped or documented as pre-built HTML. There is no third
 * category left, and this is what keeps it that way.
 *
 * ## What changed, and why the list below is empty
 *
 * `src/Web/Views` produces zero Infection mutants: a template's statements are all top
 * level, and `ExcludeNonMutableCodeVisitor` marks anything outside a function as
 * ineligible, so 138 files are ungradable at any settings (trap 25). An Infection run read the
 * escaping family by sampling ~2,000 echoes and reported it clean; walking all 2,145 found
 * 154 `json_encode()` call sites that could put a user-supplied `</script>` into a
 * `<script>` block, which an Infection run fixed, and left 208 echoes the checker could not
 * prove either way.
 *
 * An Infection run drove those 208 to nothing. Roughly half were values that are numbers.
 * `$job->id`, a settings bound, a percentage. And now say so with a cast at the echo.
 * The rest split into markup a presenter had already escaped, which is documented at the
 * parameter it arrives on, and six gaps in the checker itself, the worst of which had it
 * reading a block helper's assignment only as far as its first closing tag and therefore
 * never seeing what the helper returned.
 *
 * Two were real: `pages/settings/backups.php` handed a partial the raw CSRF token under
 * the name `$csrfEsc`, and a table row partial wrote a template parameter straight into
 * a `class` attribute.
 *
 * ## What the numbers here mean
 *
 * `ViewEchoScanner` proves an echo safe only by construction. A literal, a constant,
 * `htmlspecialchars()`, a numeric cast, a `json_encode()` carrying all four `JSON_HEX_*`
 * flags, a member whose class escapes everything it interpolates, or a helper or variable
 * this file assigns from one of those. "Documented" is the single exemption: a name ending
 * in `Html` that the file describes in a `@var` or `@param` line, reported separately from
 * what was proved.
 *
 * The ratchet an Infection run needed is therefore gone rather than emptied: there is no list of
 * allowances to grow, and a new unexplained echo is a failure with a file and a line number
 * rather than a number to raise. Fix one by escaping the value, casting it if it is a
 * number, or documenting a pre-built-HTML parameter in the view's own docblock.
 */
#[ReadsFolders('src/Web/Views')]
final class ViewEchoesAreEscapedOrDocumentedTest extends TestCase
{
    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';

    /**
     * Nothing in the views may be unexplained. There is no list of exceptions here, and
     * that is deliberate: the ratchet an Infection run needed reached zero in an Infection run, and an
     * empty list is the only one that cannot be added to without saying so in a diff.
     */
    public function testNoViewHasAnUnexplainedEcho(): void
    {
        $unexplained = [];

        foreach (ViewEchoScanner::scan(self::VIEWS_DIR) as $row) {
            if ($row['verdict'] === ViewEchoScanner::UNEXPLAINED) {
                $unexplained[] = sprintf('%s:%d  %s', $row['file'], $row['line'], $row['expression']);
            }
        }

        self::assertSame(
            [],
            $unexplained,
            "A view echo could not be proved escaped.
"
            . "Escape it, cast it if it is a number, or document a pre-built-HTML parameter
"
            . "in the view's own docblock — the name has to end in Html and a @var or @param
"
            . "line has to describe it. Do not add an allowance here.
"
            . implode("
", $unexplained),
        );
    }

    /**
     * The scanner has to keep PROVING things, not merely stop complaining. If a change to
     * `ViewEchoScanner` quietly started returning "escaped" for everything, the test above
     * would pass; this one would not.
     *
     * The documented count is capped as well as the proved one. Documentation is the only
     * place the checker takes an author's word, and a drift from dozens to hundreds would
     * mean the views had started writing markup out of variables rather than escaping it.
     * which is exactly the direction this whole exercise ran against.
     */
    public function testTheScannerStillProvesTheBulkOfTheViewsSafe(): void
    {
        $rows = ViewEchoScanner::scan(self::VIEWS_DIR);

        $escaped    = 0;
        $documented = 0;
        foreach ($rows as $row) {
            if ($row['verdict'] === ViewEchoScanner::ESCAPED) {
                $escaped++;
            }
            if ($row['verdict'] === ViewEchoScanner::DOCUMENTED_RAW) {
                $documented++;
            }
        }

        self::assertGreaterThan(2000, count($rows), 'the views should still hold ~2,145 echoes');
        self::assertGreaterThan(2000, $escaped, 'the scanner should still PROVE ~2,101 of them');
        // The settings shell adds one `$sectionHead()` and one `$shellRail()` per page to the
        // documented count, because both are closures a required partial defines, which the
        // scanner cannot read from the page. Eight pages and 37 sections put it at 94 in
        // September 2026. The Triggers page put it at 140 in October 2026, and the Keyboard
        // page's three sections and rail at 152, the help panel's two built bodies at 161, and
        // the help page's rail and the Help page's Start Here and group headers at 165, and
        // Settings → Backups' Library Lists header at 170, and the Metadata Choices dialog's three
        // kinds of lines at 175, and the Media Table page's Presets header at 178,
        // General's Web Server header at 179, and System Schedules, Logs' Support, and General's
        // Date and Time at 182, and Status's Version and Updates as two sections at 183, and
        // Libraries' New Library Paths header at 184, and the Restore Complete dialog that
        // Settings → Backups now draws with the page, rather than fetching it, at 185, and
        // Scanning's New Subtitles header at 186, and Scanning's NFO Files header at 187, and the
        // Matches list that the layout draws in the sidebar of Metadata Matches at 188, and the
        // Subtitles page's Subtitle Cleaning header and rail at 189, and Settings → Backups' Set-Aside
        // Files header at 190, and Finished Output's cards in Setup's Safety step at 191.
        self::assertLessThan(192, $documented, "only ~44 echoes plus the shell's section headers and rails are taken on the author's word");
    }
}
