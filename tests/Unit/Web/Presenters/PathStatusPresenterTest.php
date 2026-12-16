<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\ReachabilityVerdict;
use App\Web\Presenters\PathStatusPresenter;
use PHPUnit\Framework\TestCase;

/**
 * The markup here is read by `settings-libraries.js`, which fills the path field from
 * `data-path-suggestion` and the acknowledgment field from `data-path-allow-unreachable`.
 * Both halves of that contract are pinned: this file holds the PHP end and
 * `tests/js/settings-libraries.test.js` the browser end, and they name the same two
 * attributes, so renaming either fails one of them.
 */
final class PathStatusPresenterTest extends TestCase
{
    private const string SHARE = '\\\\192.168.1.4\\downloads\\Videos\\Anime';

    public function testAPathWithNoExplanationStillSaysItCannotBeSaved(): void
    {
        $html = PathStatusPresenter::unreachable(new ReachabilityVerdict(), 'Z:\Videos');

        self::assertStringContainsString('cannot be saved yet', $html);
        // The line this replaced invited the user to save a path the save then refused.
        self::assertStringNotContainsString('Save it anyway', $html);
    }

    public function testTheExplanationIsShownWhenThereIsOne(): void
    {
        $html = PathStatusPresenter::unreachable(new ReachabilityVerdict('Drive Z: is not visible.'), 'Z:\Videos');

        self::assertStringContainsString('Drive Z: is not visible.', $html);
        self::assertStringNotContainsString('cannot be saved yet', $html);
    }

    /**
     * The virtual-drive case: nothing resolves, so there is no fix to offer and none is
     * invented. The override still stands, because "this machine cannot open it" is not
     * the same claim as "this path is wrong".
     */
    public function testNoSuggestionButtonIsRenderedWithoutASuggestion(): void
    {
        $html = PathStatusPresenter::unreachable(new ReachabilityVerdict('Drive Z: is not visible.'), 'Z:\Videos');

        self::assertStringNotContainsString('data-path-suggestion', $html);
        self::assertStringContainsString('data-path-allow-unreachable', $html);
    }

    /**
     * The second JS contract, and the requirement "if the user wants it to": an unopenable
     * path is a warning with a way through, not a wall. The attribute carries the PATH,
     * which is what lets the server refuse the acknowledgment once the field has moved
     * on. See LibraryController::acknowledgedPaths().
     */
    public function testTheOverrideCarriesThePathItWasOfferedFor(): void
    {
        $html = PathStatusPresenter::unreachable(new ReachabilityVerdict('Drive Z: is not visible.'), 'Z:\Videos\Anime');

        self::assertStringContainsString('data-path-allow-unreachable="Z:\Videos\Anime"', $html);
        self::assertStringContainsString('Add Anyway', $html);
    }

    /** Offered second: where there is a real fix, it is the better answer and reads first. */
    public function testTheFixIsOfferedBeforeTheOverride(): void
    {
        $html = PathStatusPresenter::unreachable(new ReachabilityVerdict('m', self::SHARE), 'Z:\Videos');

        self::assertLessThan(
            strpos($html, 'data-path-allow-unreachable'),
            strpos($html, 'data-path-suggestion'),
        );
    }

    /** The JS contract: the attribute name and the exact value it will copy into the field. */
    public function testTheSuggestionIsCarriedOnTheAttributeTheScriptReads(): void
    {
        $html = PathStatusPresenter::unreachable(new ReachabilityVerdict('Use the network path.', self::SHARE), 'Z:\Videos');

        self::assertStringContainsString(
            'data-path-suggestion="\\\\192.168.1.4\\downloads\\Videos\\Anime"',
            $html,
        );
    }

    /**
     * `type="button"`. The status line is swapped inside the path dialog's `<form>`, and
     * a button without this defaults to `type="submit"`. One click would save the library
     * with the path the user was trying to replace.
     */
    public function testTheButtonCannotSubmitTheFormItSitsIn(): void
    {
        $html = PathStatusPresenter::unreachable(new ReachabilityVerdict('Use the network path.', self::SHARE), 'Z:\Videos');

        self::assertStringContainsString('<button type="button"', $html);
    }

    /**
     * No `hx-*` of any kind. `hx-target` is inherited from ancestors, so an element that
     * issued a request from inside `#path-input-status` would swap its answer into
     * whatever the field above it targets.
     */
    public function testTheButtonIssuesNoHtmxRequestOfItsOwn(): void
    {
        $html = PathStatusPresenter::unreachable(new ReachabilityVerdict('Use the network path.', self::SHARE), 'Z:\Videos');

        self::assertStringNotContainsString('hx-', $html);
    }

    /**
     * A share name may legally contain `&` and a quote, and the value is interpolated into
     * an attribute. Unescaped, that is markup injection through a path the user typed.
     */
    public function testASuggestionIsEscapedForTheAttributeItSitsIn(): void
    {
        $verdict = new ReachabilityVerdict('m', '\\\\nas\\a"b&c');
        $html = PathStatusPresenter::unreachable($verdict, 'Z:\Videos');

        self::assertStringContainsString('&quot;', $html);
        self::assertStringContainsString('&amp;', $html);
        self::assertStringNotContainsString('a"b&c', $html);
    }

    public function testTheMessageIsEscapedToo(): void
    {
        $html = PathStatusPresenter::unreachable(new ReachabilityVerdict('<script>alert(1)</script>'), 'Z:\Videos');

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    /** The path reaches an attribute too, and it is the rawest user input on the page. */
    public function testThePathIsEscapedForTheOverrideAttribute(): void
    {
        $html = PathStatusPresenter::unreachable(new ReachabilityVerdict(), '"><script>alert(1)</script>');

        self::assertStringNotContainsString('"><script>', $html);
        self::assertStringContainsString('&quot;&gt;&lt;script&gt;', $html);
    }

    // The standing state of the configured paths

    /**
     * Nothing at all, not "all good". The healthy case is every case on a working
     * install, and a banner confirming it would be permanent furniture that says nothing.
     * The empty string is also what lets `.library-reachability:empty` collapse.
     */
    public function testNothingIsRenderedWhenEveryPathIsReachable(): void
    {
        self::assertSame('', PathStatusPresenter::libraryReachability([], []));
    }

    public function testEachUnreachablePathIsNamedWithItsReason(): void
    {
        $html = PathStatusPresenter::libraryReachability([
            'Z:\Videos\Anime' => 'Drive Z: is not visible to Tabularr.',
            '//nas/media'     => 'The network share is not reachable.',
        ], []);

        self::assertStringContainsString('2&nbsp;library paths cannot be opened', $html);
        self::assertStringContainsString('Z:\Videos\Anime', $html);
        self::assertStringContainsString('Drive Z: is not visible', $html);
        self::assertStringContainsString('//nas/media', $html);
    }

    /** A path is shown as Settings shows a library path, and the script matches it by its stored form. */
    public function testAWindowsPathIsShownWithBackslashesAndKeepsItsStoredForm(): void
    {
        $html = PathStatusPresenter::libraryReachability(['C:/media/TV' => ''], []);

        self::assertStringContainsString('data-stored-path="C:/media/TV"', $html);
        self::assertStringContainsString('C:\\media\\TV', strip_tags($html));
        self::assertStringNotContainsString('C:/media/TV', strip_tags($html));
    }

    public function testASinglePathIsWordedInTheSingular(): void
    {
        $html = PathStatusPresenter::libraryReachability(['Z:\Videos' => ''], []);

        self::assertStringContainsString('1&nbsp;library path cannot be opened', $html);
    }

    public function testThePanelCanCheckThePathsAgainImmediately(): void
    {
        $html = PathStatusPresenter::libraryReachability(['Z:\Videos' => ''], []);

        self::assertStringContainsString('Check Again', $html);
        self::assertStringContainsString('hx-post="/settings/libraries/reachability"', $html);
        self::assertStringContainsString('hx-vals=\'{"retry":"1"}\'', $html);
        self::assertStringContainsString('hx-target="closest .library-reachability"', $html);
    }

    /**
     * Without this the panel is alarming rather than informative. An unreachable root
     * is dropped from the scan scope and its indexed rows are deliberately left alone
     * ({@see \App\Library\Scanner\ScanScopeResolver}). A user who is only told the
     * path cannot be opened has every reason to assume the library lost those files.
     */
    public function testThePanelPromisesIndexedFilesAreNotRemoved(): void
    {
        $html = PathStatusPresenter::libraryReachability(['Z:\Videos' => ''], []);

        self::assertStringContainsString('leave whatever is already indexed untouched', $html);
    }

    /** A path with no specific reason still gets a row; it is the path that matters. */
    public function testAPathWithNoReasonIsStillListed(): void
    {
        $html = PathStatusPresenter::libraryReachability(['Z:\Videos' => ''], []);

        self::assertStringContainsString('Z:\Videos', $html);
        self::assertStringNotContainsString('library-reachability-reason', $html);
    }

    /**
     * A skipped probe observed nothing, so the path is reported as unchecked. Dropping it
     * from the answer renders as no callout at all, which is the surface's way of saying
     * every path opens.
     */
    public function testAnUncheckedPathIsNamedWithoutClaimingItIsUnopenable(): void
    {
        $html = PathStatusPresenter::libraryReachability([], [
            '//nas/media' => 'The storage holding this path answered too slowly.',
        ]);

        self::assertStringContainsString('1&nbsp;library path was not checked.', $html);
        self::assertStringContainsString('//nas/media', $html);
        self::assertStringContainsString('answered too slowly', $html);
        self::assertStringNotContainsString('cannot be opened', $html);
    }

    /** The two counts are separate, because one is measured and the other is not. */
    public function testTheUncheckedPathsAreCountedApartFromTheUnopenableOnes(): void
    {
        $html = PathStatusPresenter::libraryReachability(
            ['Z:\Videos' => 'Drive Z: is not visible to Tabularr.'],
            ['//nas/media' => '', '//nas/music' => ''],
        );

        self::assertStringContainsString('1&nbsp;library path cannot be opened right now.', $html);
        self::assertStringContainsString('2&nbsp;library paths were not checked.', $html);
    }

    /**
     * `settings-libraries.js` reads the unmodified list to dot each affected library in the
     * master list. An unchecked path in that list dots a library nothing was measured about.
     */
    public function testTheUncheckedPathsAreInTheirOwnList(): void
    {
        $html = PathStatusPresenter::libraryReachability(
            ['Z:\Videos' => ''],
            ['//nas/media' => ''],
        );

        self::assertStringContainsString('library-reachability-list--unchecked', $html);
        self::assertSame(1, substr_count($html, 'class="library-reachability-list">'));
    }

    public function testUncheckedPathsAndReasonsAreEscaped(): void
    {
        $html = PathStatusPresenter::libraryReachability([], ['<b>p</b>' => '<i>r</i>']);

        self::assertStringNotContainsString('<b>p</b>', $html);
        self::assertStringNotContainsString('<i>r</i>', $html);
        self::assertStringContainsString('&lt;b&gt;p&lt;/b&gt;', $html);
    }

    public function testPathsAndReasonsAreEscaped(): void
    {
        $html = PathStatusPresenter::libraryReachability(['<b>p</b>' => '<i>r</i>'], []);

        self::assertStringNotContainsString('<b>p</b>', $html);
        self::assertStringNotContainsString('<i>r</i>', $html);
        self::assertStringContainsString('&lt;b&gt;p&lt;/b&gt;', $html);
    }
}
