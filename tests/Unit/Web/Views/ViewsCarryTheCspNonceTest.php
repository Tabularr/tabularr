<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\ViewInlineHandlerScanner;

/**
 * Every inline `<script>` and `<style>` in the views carries this request's CSP nonce.
 *
 * The ratchet, not a survey. A `<script>` written without the nonce works perfectly under
 * the report-only policy and stops working the day it is enforced, which is the worst
 * possible moment to find out, so the build says so when the file is written instead.
 *
 * The inline `on*=` and `hx-on` attributes are the other half of what a nonce policy
 * refuses, and there are none. The behavior they carried lives in the ES modules that own
 * each partial, reached through a `data-action` attribute and the delegated dispatcher in
 * web/assets/js/app/actions.js.
 *
 * A violation of those two kinds is invisible to a report-only policy, because a browser
 * reports an inline handler when it fires and not when it parses, so nobody would see one
 * until a control was clicked under an enforced policy and did nothing.
 */
#[ReadsFolders('src/Web/Views')]
final class ViewsCarryTheCspNonceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private static function viewRoot(): string
    {
        return dirname(__DIR__, 4) . '/src/Web/Views';
    }

    public function testNoInlineScriptIsMissingTheNonce(): void
    {
        $findings = ViewInlineHandlerScanner::ofKind(
            ViewInlineHandlerScanner::scan(self::viewRoot()),
            ViewInlineHandlerScanner::SCRIPT_WITHOUT_NONCE,
        );

        self::assertSame(
            [],
            $findings,
            "These <script> blocks carry no nonce, so an enforced Content Security Policy refuses them.\n"
            . "Give the tag a nonce from the \$cspNonce template global, or a src= and let the policy\n"
            . "admit it by origin:\n  "
            . ViewInlineHandlerScanner::describe($findings),
        );
    }

    public function testNoInlineStyleIsMissingTheNonce(): void
    {
        $findings = ViewInlineHandlerScanner::ofKind(
            ViewInlineHandlerScanner::scan(self::viewRoot()),
            ViewInlineHandlerScanner::STYLE_WITHOUT_NONCE,
        );

        self::assertSame(
            [],
            $findings,
            "These <style> elements carry no nonce, so an enforced policy refuses them:\n  "
            . ViewInlineHandlerScanner::describe($findings),
        );
    }

    /**
     * A partial carries no script the browser would run, whatever nonce it was given.
     *
     * The nonce is minted per request and the document's policy names the one the page was
     * served with. A partial HTMX fetches later is rendered by its own request, so the
     * nonce in it is one the policy has never heard of and the script is refused outright.
     * Giving it a nonce is what makes this invisible: the tag looks correct in the source
     * and in the swap's HTML, and only the page it lands on can tell.
     *
     * It cost the task monitor its live stream, the task log its scroll position and the
     * extension groups their Add button, none of which said anything. Whatever the script
     * did belongs in a module, reached through `data-on-mount`.
     */
    public function testNoPartialCarriesAScriptTheBrowserWouldRun(): void
    {
        $findings = ViewInlineHandlerScanner::ofKind(
            ViewInlineHandlerScanner::scan(self::viewRoot()),
            ViewInlineHandlerScanner::SCRIPT_IN_PARTIAL,
        );

        self::assertSame(
            [],
            $findings,
            "A partial is fetched by its own request, so the nonce in it is not the one the page's\n"
            . "policy names and an enforced policy refuses the script. Move it into the module that\n"
            . "owns the partial and name a `data-on-mount` action. A `type=\"application/json\"` block\n"
            . "is data and is never executed, so it is fine:\n  "
            . ViewInlineHandlerScanner::describe($findings),
        );
    }

    public function testNoViewCarriesAnInlineHandler(): void
    {
        $findings = ViewInlineHandlerScanner::ofKind(
            ViewInlineHandlerScanner::scan(self::viewRoot()),
            ViewInlineHandlerScanner::INLINE_HANDLER,
        );

        self::assertSame(
            [],
            $findings,
            "An `on*=` attribute is what makes 'unsafe-inline' impossible to grant: the grant that\n"
            . "would let these run lets an injected <script> run too, which is the attack the policy\n"
            . "exists to stop. Give the control a `data-action` and register the behavior in the\n"
            . "module that owns the partial:\n  "
            . ViewInlineHandlerScanner::describe($findings),
        );
    }

    public function testNoViewCarriesAnHxOnAttribute(): void
    {
        $findings = ViewInlineHandlerScanner::ofKind(
            ViewInlineHandlerScanner::scan(self::viewRoot()),
            ViewInlineHandlerScanner::HX_ON,
        );

        self::assertSame(
            [],
            $findings,
            "htmx compiles `hx-on` through `new Function`, which the policy refuses without\n"
            . "'unsafe-eval', and `allowEval` is off in layout.php's htmx-config, so these would not\n"
            . "run at all. Use `data-hx-before-request` or `data-hx-after-request`:\n  "
            . ViewInlineHandlerScanner::describe($findings),
        );
    }

    /**
     * A planted view is reported, which is what says the patterns match markup rather than
     * nothing at all.
     */
    public function testAPlantedViolationIsReported(): void
    {
        $directory = $this->createTemporaryDirectory('view-nonce-scan');
        file_put_contents($directory . '/planted.php', implode("\n", [
            '<div>',
            '<script>window.x = 1;</script>',
            '<style>.a { color: red }</style>',
            '<button onclick="go()">Go</button>',
            '<button hx-on:click="go()">Go</button>',
            '<script src="/assets/ok.js"></script>',
            '<script nonce="abc">window.y = 2;</script>',
            '<style nonce="abc">.b { color: blue }</style>',
            '</div>',
        ]));

        $findings = ViewInlineHandlerScanner::scan($directory);
        $kinds = array_map(static fn(array $finding): string => $finding['kind'], $findings);

        self::assertContains(ViewInlineHandlerScanner::SCRIPT_WITHOUT_NONCE, $kinds);
        self::assertContains(ViewInlineHandlerScanner::STYLE_WITHOUT_NONCE, $kinds);
        self::assertContains(ViewInlineHandlerScanner::INLINE_HANDLER, $kinds);
        self::assertContains(ViewInlineHandlerScanner::HX_ON, $kinds);

        // One tag, one finding: the nonce-bearing and src-bearing tags are clean, and
        // `hx-on:click` is reported as itself rather than twice.
        self::assertCount(4, $findings, ViewInlineHandlerScanner::describe($findings));
    }

    /**
     * A planted partial is reported, and the data block beside it is not.
     *
     * The nonce is the whole point: a script inside a partial is refused with one, so a
     * pattern that looked for its absence would call this file clean. And a data block is
     * reported by nothing, whatever it carries, because the browser never runs it.
     */
    public function testAPlantedScriptInAPartialIsReportedAndADataBlockIsNot(): void
    {
        $directory = $this->createTemporaryDirectory('view-partial-scan');
        mkdir($directory . '/partials');
        file_put_contents($directory . '/partials/planted.php', implode("\n", [
            '<div>',
            '<script nonce="<?= $cspNonce ?>">window.start();</script>',
            '<script nonce="<?= $cspNonce ?>" type="application/json" id="feed">{"a":1}</script>',
            '<script src="/assets/ok.js"></script>',
            '</div>',
        ]));
        // The same two in a page, where they share the document's own nonce and are fine.
        mkdir($directory . '/pages');
        file_put_contents($directory . '/pages/planted.php', implode("\n", [
            '<script nonce="<?= $cspNonce ?>">window.start();</script>',
        ]));

        $findings = ViewInlineHandlerScanner::ofKind(
            ViewInlineHandlerScanner::scan($directory),
            ViewInlineHandlerScanner::SCRIPT_IN_PARTIAL,
        );

        self::assertCount(1, $findings, ViewInlineHandlerScanner::describe($findings));
        self::assertSame('partials/planted.php', $findings[0]['file']);
        self::assertSame(2, $findings[0]['line']);
    }

    /** Prose that quotes a tag is an explanation, not markup, and is never a finding. */
    public function testACommentQuotingATagIsNotReported(): void
    {
        $directory = $this->createTemporaryDirectory('view-nonce-comment');
        file_put_contents($directory . '/commented.php', implode("\n", [
            '<?php',
            '/**',
            ' * An inline `<script>` that fetches the diff, and a `<style>` beside it.',
            ' */',
            '// @import inside an inline <style> is invisible to the preload scanner.',
            '?>',
            '<div></div>',
        ]));

        self::assertSame([], ViewInlineHandlerScanner::scan($directory));
    }
}
