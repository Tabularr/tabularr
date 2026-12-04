<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\SettingsDefaultHint;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The default-value hint is a *description* of a settings field, not a value in it.
 *
 * The assertions below pin the three ways that could quietly stop being true. The
 * hint submitting, the screen-reader link going missing, and the single-space
 * placeholder being "tidied up" into nothing, which would leave the hint permanently
 * on top of whatever the user typed.
 */
final class SettingsDefaultHintTest extends TestCase
{
    #[Test]
    public function itRendersTheDefaultAsAHintRatherThanFieldContent(): void
    {
        $hint = SettingsDefaultHint::of('temp_dir', 'C:/data/temp');

        self::assertStringContainsString('control-affix-hint', $hint->hintHtml);
        self::assertStringContainsString('C:/data/temp', $hint->hintHtml);

        // A hint that could submit would silently write the default back as an
        // explicit setting the first time the form was saved.
        self::assertStringNotContainsString('<input', $hint->hintHtml);
        self::assertStringNotContainsString('name=', $hint->hintHtml);
    }

    #[Test]
    public function itRendersTheValueInItsOwnSpan(): void
    {
        $hint = SettingsDefaultHint::of('temp_dir', 'C:/data/temp');

        self::assertStringContainsString('<span class="control-affix-hint" id=', $hint->hintHtml);
        self::assertStringContainsString('<span class="control-affix-hint-value">C:/data/temp</span>', $hint->hintHtml);
    }

    #[Test]
    public function itLinksTheHintToTheFieldAsADescription(): void
    {
        $hint = SettingsDefaultHint::of('ui.library_stats_ttl_minutes', '30');

        self::assertStringContainsString('aria-describedby="default-hint-ui-library-stats-ttl-minutes"', $hint->inputAttributesHtml);
        self::assertStringContainsString('id="default-hint-ui-library-stats-ttl-minutes"', $hint->hintHtml);
    }

    /**
     * The hint hides itself through `:placeholder-shown`, which only matches while a
     * NON-EMPTY placeholder is displayed. Drop the space and the hint never hides.
     */
    #[Test]
    public function itKeepsANonEmptyPlaceholderSoTheHintCanHideOnceTheFieldIsUsed(): void
    {
        $hint = SettingsDefaultHint::of('temp_dir', 'C:/data/temp');

        self::assertStringContainsString('placeholder=" "', $hint->inputAttributesHtml);
    }

    #[Test]
    public function itCarriesTheUntruncatedValueOnTheWrapperForTheTooltip(): void
    {
        $long = 'C:/projects/tabularr/data/backups';
        $hint = SettingsDefaultHint::of('db_backup_dir', $long);

        self::assertStringContainsString('title="' . $long . '"', $hint->wrapperAttributesHtml);
    }

    #[Test]
    public function itFallsBackToAPlainPlaceholderWhenThereIsNoDefaultToShow(): void
    {
        $hint = SettingsDefaultHint::of('db_backup_dir', '', fallbackPlaceholder: 'Not configured');

        self::assertSame('', $hint->hintHtml);
        self::assertSame('', $hint->wrapperAttributesHtml);
        self::assertSame(' placeholder="Not configured"', $hint->inputAttributesHtml);
    }

    #[Test]
    public function itEmitsNothingAtAllWhenThereIsNeitherADefaultNorAFallback(): void
    {
        $hint = SettingsDefaultHint::of('unused_empty_field', '   ');

        self::assertSame('', $hint->hintHtml);
        self::assertSame('', $hint->wrapperAttributesHtml);
        self::assertSame('', $hint->inputAttributesHtml);
    }

    /**
     * The hint begins where the caret does, so the two rules that get it out of the
     * way are load-bearing and live in a different file from the markup that needs them.
     *
     * `:placeholder-shown` covers "the field has a value"; `:focus` covers "the field is
     * being edited". A caret blinking underneath the hint reads as a broken control.
     * Asserted against the stylesheet because there is nothing in the DOM to inspect:
     * the failure is a rule that stopped being written.
     */
    #[Test]
    public function theStylesheetStillGetsTheHintOutOfTheWayOnFocusAndOnAValue(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/forms.css');

        self::assertStringContainsString(
            '.control-affix > input:not(:placeholder-shown) ~ .control-affix-hint',
            $css,
            'without this the hint sits on top of whatever the user typed',
        );
        self::assertStringContainsString(
            '.control-affix > input:focus ~ .control-affix-hint',
            $css,
            'without this the caret blinks underneath the hint',
        );
    }

    #[Test]
    public function itEscapesAValueThatWouldOtherwiseCloseTheAttributeOrTheTag(): void
    {
        $hint = SettingsDefaultHint::of('temp_dir', '/tmp/"><script>alert(1)</script>');

        self::assertStringNotContainsString('<script>', $hint->hintHtml);
        self::assertStringNotContainsString('<script>', $hint->wrapperAttributesHtml);
        self::assertStringContainsString('&lt;script&gt;', $hint->hintHtml);
        self::assertStringContainsString('&quot;', $hint->wrapperAttributesHtml);
    }
    public function testTrashDefaultUsesTheLibraryPlaceholder(): void
    {
        $hint = SettingsDefaultHint::of('trash_dir', '', fallbackPlaceholder: 'Inside each library');
        self::assertSame(' placeholder="Inside each library"', $hint->inputAttributesHtml);
        self::assertSame('', $hint->hintHtml);
    }


    public function testTheCompleteHintNormalizesItsIdAndMarksOnlyEnvironmentDefaults(): void
    {
        $hint = \App\Web\Presenters\SettingsDefaultHint::of('..UI.Temp..', ' <root> ');
        self::assertSame(' placeholder=" " aria-describedby="default-hint-ui-temp"', $hint->inputAttributesHtml);
        self::assertSame(' title="&lt;root&gt;" data-title-value', $hint->wrapperAttributesHtml);
        self::assertSame('<span class="control-affix-hint" id="default-hint-ui-temp"><span class="control-affix-hint-value">&lt;root&gt;</span></span>', $hint->hintHtml);
        self::assertSame('<span class="control-affix-hint" id="default-hint-ui-temp" data-visual-nondeterministic><span class="control-affix-hint-value">&lt;root&gt;</span></span>', \App\Web\Presenters\SettingsDefaultHint::of('..UI.Temp..', '<root>', environmentDerived: true)->hintHtml);
    }
}
