<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\TitleCase;
use App\Library\Extensions\OpeningRules\OpeningChoiceKind;
use App\Web\Help\HelpDialog;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The choices of a Default Apps rule are names, and the one that opens a dialog has the dialog's name. */
final class OpeningRuleOptionNamesTest extends TestCase
{
    public function testTheDialogOffersEveryChoiceUnderANameInTitleCase(): void
    {
        preg_match_all('#<input type="radio" name="opening-rule-kind" value="([^"]+)".*?choice-card__title">([^<]+)<#s', $this->dialog(), $found);

        self::assertSame(array_map(static fn(OpeningChoiceKind $kind): string => $kind->value, OpeningChoiceKind::cases()), $found[1]);
        foreach ($found[2] as $label) {
            self::assertSame(TitleCase::apply($label), $label);
        }
        self::assertContains(HelpDialog::EditSubtitles->title(), $found[2]);
    }

    public function testABrowserIsOfferedTheTwoViewsAndADownload(): void
    {
        preg_match_all('#name="opening-rule-browser" value="([^"]*)".*?<span>([^<]+)</span>#s', $this->dialog(), $found);

        self::assertSame(['preview', 'subtitle_manager', ''], $found[1]);
        self::assertSame(['Preview', HelpDialog::EditSubtitles->title(), 'Download'], $found[2]);
    }

    /** A choice only the desktop app can carry out is the one that asks what a browser does. */
    public function testOnlyADesktopChoiceIsMarkedAsOne(): void
    {
        preg_match_all('#name="opening-rule-kind" value="([^"]+)"\s+data-desktop-only="1"#', $this->dialog(), $found);

        self::assertSame(['default_app', 'ask', 'user_app'], $found[1]);
    }

    private function dialog(): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/opening-rule-modal.php');
    }
}
