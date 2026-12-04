<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\ToggleSwitch;
use PHPUnit\Framework\TestCase;

/**
 * The switch every view draws.
 *
 * Every switch looking and behaving the same depends on this markup, so the element order,
 * the classes, the role and the escaping are pinned here.
 */
final class ToggleSwitchTest extends TestCase
{
    private const string TRACK = '<span class="switch-track" aria-hidden="true"><span class="switch-thumb"></span></span>';

    public function testTheDefaultSwitchIsALabelAroundACheckboxWithTheSwitchRole(): void
    {
        self::assertSame(
            '<label class="switch"><input type="checkbox" role="switch" id="a" checked>' . self::TRACK . '</label>',
            ToggleSwitch::html(true, ['id' => 'a']),
        );
    }

    public function testTheSmallSwitchCarriesItsCaptionAfterTheTrack(): void
    {
        self::assertSame(
            '<label class="switch switch--sm"><input type="checkbox" role="switch">' . self::TRACK
                . '<span class="switch-label">Times</span></label>',
            ToggleSwitch::html(false, caption: 'Times', small: true),
        );
    }

    public function testTheHiddenFieldLabelAttributesAndHookClassAreWrittenInPlace(): void
    {
        self::assertSame(
            '<label class="switch hook" title="Why"><input type="hidden" name="k" value="0">'
                . '<input type="checkbox" role="switch" disabled>' . self::TRACK . '</label>',
            ToggleSwitch::html(false, ['disabled' => true], hidden: ['name' => 'k', 'value' => '0'], label: ['title' => 'Why'], extra: 'hook'),
        );
    }

    public function testASettingIsSmallAndMirrorsItsStateIntoAHiddenField(): void
    {
        self::assertSame(
            '<label class="switch switch--sm"><input type="hidden" name="ui.x" value="1">'
                . '<input type="checkbox" role="switch" class="js-x" aria-labelledby="setting-title-ui-x" data-action-change="settings.toggle" checked>'
                . self::TRACK . '</label>',
            ToggleSwitch::setting('ui.x', true, ['class' => 'js-x']),
        );
        self::assertStringContainsString(
            '<input type="hidden" name="ui.y" value="0"><input type="checkbox" role="switch" data-action-change="settings.check-file" aria-labelledby="setting-title-ui-y">',
            ToggleSwitch::setting('ui.y', false, ['data-action-change' => 'settings.check-file']),
        );
    }

    /**
     * A settings row's switch is named by the row's title, whose id comes from the setting's name,
     * unless the switch names itself, as the form of one setting that posts it as `value` does.
     */
    public function testASettingIsNamedByItsRowsTitleUnlessItNamesItself(): void
    {
        self::assertSame('setting-title-new-subtitles-enabled', ToggleSwitch::titleId('new_subtitles.enabled'));
        self::assertSame('setting-title-ui-top-search-all-libraries', ToggleSwitch::titleId('ui.top_search_all_libraries'));
        self::assertSame('setting-title-a-b', ToggleSwitch::titleId('_A..b_'));
        self::assertStringContainsString('aria-labelledby="setting-title-new-subtitles-enabled"', ToggleSwitch::setting('new_subtitles.enabled', true));

        $named = ToggleSwitch::setting('value', true, ['aria-label' => 'Match Titles by Name']);
        self::assertStringContainsString('aria-label="Match Titles by Name"', $named);
        self::assertStringNotContainsString('aria-labelledby', $named);
        self::assertStringContainsString('aria-labelledby="row-7"', ToggleSwitch::setting('value', true, ['aria-labelledby' => 'row-7']));
        self::assertSame(1, substr_count(ToggleSwitch::setting('value', true, ['aria-labelledby' => 'row-7']), 'aria-labelledby'));
    }

    /** An inverted switch shows the opposite of the value its hidden field posts. */
    public function testAnInvertedSettingShowsTheOppositeOfItsStoredValue(): void
    {
        self::assertSame(
            '<label class="switch switch--sm"><input type="hidden" name="ui.x" value="1">'
                . '<input type="checkbox" role="switch" aria-labelledby="setting-title-ui-x" data-action-change="settings.toggle" data-inverted="1">'
                . self::TRACK . '</label>',
            ToggleSwitch::setting('ui.x', true, inverted: true),
        );
        self::assertStringContainsString(
            '<input type="hidden" name="ui.y" value="0"><input type="checkbox" role="switch" aria-labelledby="setting-title-ui-y" data-action-change="settings.toggle" data-inverted="1" checked>',
            ToggleSwitch::setting('ui.y', false, inverted: true),
        );
    }

    public function testEveryNameValueAndCaptionIsEscaped(): void
    {
        $html = ToggleSwitch::html(false, ['hx-vals' => '{"a":"<b>"}'], 'a & <b>', label: ['data-tooltip' => '"x"']);

        self::assertStringContainsString('hx-vals="{&quot;a&quot;:&quot;&lt;b&gt;&quot;}"', $html);
        self::assertStringContainsString('<span class="switch-label">a &amp; &lt;b&gt;</span>', $html);
        self::assertStringContainsString('data-tooltip="&quot;x&quot;"', $html);
    }
}
