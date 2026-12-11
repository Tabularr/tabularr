<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

final class SubtitleLabelStepViewTest extends TestCase
{
    public function testChangedFlagsNameTheirNewAndOldValuesAndTheCaretUsesTheSharedTooltip(): void
    {
        $panel = [
            'controls' => ['role' => 'keep', 'sdh' => 'keep', 'commentary' => 'keep', 'ad' => 'keep', 'original' => 'keep'],
            'languages' => [],
            'languageNames' => [],
            'hasExternal' => false,
            'applies' => '1 subtitle',
            'rows' => [[
                'key' => 'embedded:1:1',
                'videoName' => 'S01E01',
                'external' => false,
                'number' => '1',
                'format' => 'ASS',
                'language' => ['code' => 'en', 'name' => 'English', 'changed' => false],
                'flags' => [
                    ['field' => 'forced', 'on' => false, 'changed' => true],
                    ['field' => 'default', 'on' => true, 'changed' => true],
                    ['field' => 'sdh', 'on' => false, 'changed' => false],
                ],
                'title' => ['value' => '', 'changed' => false],
                'note' => '',
                'modified' => true,
                'taken' => false,
                'conflict' => '',
                'selected' => false,
            ]],
        ];
        $cspNonce = null;

        ob_start();
        include dirname(__DIR__, 4) . '/src/Web/Views/partials/_subtitle-step-name.php';
        $html = (string) ob_get_clean();

        self::assertStringContainsString('class="track-flag track-flag--forced is-modified" data-tooltip="Forced: off. Was: on"', $html);
        self::assertStringContainsString('class="track-flag is-on is-modified" data-tooltip="Default: on. Was: off"', $html);
        self::assertStringContainsString('class="track-flag" data-tooltip="Hearing Impaired (SDH)"', $html);
        self::assertStringContainsString('aria-label="Pick language" data-tooltip="Pick language"', $html);
        self::assertStringNotContainsString('title="Pick language"', $html);
        self::assertStringContainsString('placeholder="None"', $html, 'A subtitle with no language writes None, capitalized as the Role buttons are.');
    }

    /**
     * The Flags button stands on the line of the Language box, the Role buttons, and the File name
     * box with no label above it, so it is not a labeled field, whose column puts a gap under its
     * control and lifts it off that line.
     */
    public function testTheFlagsButtonStandsOnTheControlsLineWithNoLabelAboveIt(): void
    {
        $panel = [
            'controls' => ['role' => 'keep', 'sdh' => 'keep', 'commentary' => 'keep', 'ad' => 'keep', 'original' => 'keep', 'language' => '', 'file_name' => 'video'],
            'languages' => [],
            'languageNames' => [],
            'hasExternal' => true,
            'applies' => '1 subtitle',
            'rows' => [],
        ];
        $cspNonce = null;

        ob_start();
        include dirname(__DIR__, 4) . '/src/Web/Views/partials/_subtitle-step-name.php';
        $html = (string) ob_get_clean();

        self::assertSame(3, substr_count($html, '<div class="sm-fld">'), 'Language, Role, and File name are labeled fields.');
        self::assertStringContainsString('<details class="sm-label-flags" data-step-keep="label-flags">', $html);
        self::assertDoesNotMatchRegularExpression('/<details class="[^"]*\bsm-fld\b/', $html);
    }

    /** A taken name explains each of its three choices on a line of its own. */
    /**
     * Label's rows take only the height they need, so its cue list starts right under them and no
     * empty band stands between them when one subtitle is selected. The other steps keep rows that
     * fill the step.
     */
    public function testTheCueListStartsRightUnderTheRows(): void
    {
        $view = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Views/partials/_subtitle-step-name.php');
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/subtitle-step.css');

        self::assertStringContainsString('<div class="sm-step-scroll sm-label-rows">', $view);
        self::assertMatchesRegularExpression('/\.sm-label-rows \{\s*flex: 0 1 auto;/', $css);
    }

    public function testATakenNameExplainsEachChoiceOnItsOwnLine(): void
    {
        $panel = [
            'controls' => ['role' => 'keep', 'sdh' => 'keep', 'commentary' => 'keep', 'ad' => 'keep', 'original' => 'keep'],
            'languages' => [],
            'languageNames' => [],
            'hasExternal' => true,
            'applies' => '1 subtitle',
            'rows' => [[
                'key' => 'external:1',
                'videoName' => 'S01E01',
                'external' => true,
                'number' => '',
                'format' => 'SRT',
                'language' => ['code' => 'en', 'name' => 'English', 'changed' => false],
                'flags' => [],
                'title' => ['value' => '', 'changed' => false],
                'now' => 'Show - S01E01.srt',
                'after' => ['prefix' => 'Show - S01E01.', 'changed' => 'en', 'suffix' => '.srt'],
                'keepBoth' => '.1',
                'note' => '',
                'modified' => true,
                'taken' => true,
                'conflict' => 'replace',
                'selected' => false,
            ]],
        ];
        $cspNonce = null;

        ob_start();
        include dirname(__DIR__, 4) . '/src/Web/Views/partials/_subtitle-step-name.php';
        $html = (string) ob_get_clean();

        foreach (['Replace' => 'moves the other file to the trash.', 'Keep Both' => 'adds .1 before the language.', 'Skip' => 'leaves this subtitle as it is.'] as $name => $effect) {
            self::assertStringContainsString(
                '<span class="option-name">' . $name . '</span> <span class="option-lines__effect">' . $effect . '</span>',
                $html,
            );
        }
    }
}
