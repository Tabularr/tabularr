<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Edit step's toolbar: Set In and Set Out, which start off until one cue is selected, and
 * Download, which downloads the file as it was last saved under its own name.
 */
final class SubtitleStepEditViewTest extends TestCase
{
    public function testTheToolbarSetsTimesFromTheVideoAndDownloadsTheSavedFile(): void
    {
        $html = $this->render('external:41:/tv/Show/.tmp/Show S01E01.1a2b3c4d.srt');

        self::assertMatchesRegularExpression('~<button type="button" class="btn btn--xs" data-action="subtitles\.edit-set-in" aria-keyshortcuts="Alt\+I"[^>]* disabled>Set In</button>~', $html);
        self::assertMatchesRegularExpression('~<button type="button" class="btn btn--xs" data-action="subtitles\.edit-set-out" aria-keyshortcuts="Alt\+O"[^>]* disabled>Set Out</button>~', $html);
        self::assertStringContainsString(
            '<a class="btn btn--xs" href="/ui/subtitles/source-file?source=external%3A41%3A%2Ftv%2FShow%2F.tmp%2FShow%20S01E01.1a2b3c4d.srt&amp;download=1" download data-edit-download'
            . ' data-tooltip="Downloads Show S01E01.en.srt as it was last saved">',
            $html,
        );
    }

    public function testTheWaveformAsksForTheTrackInTheSubtitlesLanguage(): void
    {
        $html = $this->render('external:41:/tv/Show/Show S01E01.en.srt', 'en"x');

        self::assertStringContainsString('<div class="sm-wave" data-edit-wave data-video-id="41" data-language="en&quot;x"', $html);
    }

    public function testTheButtonsStandInTheStepsControlsUnderTheVideoAndTheWaveformAboveTheCues(): void
    {
        $html = $this->render('external:41:/tv/Show/Show S01E01.en.srt');
        $at = static function (string $needle) use ($html): int {
            $found = strpos($html, $needle);
            self::assertNotFalse($found, $needle . ' is not in the step.');

            return $found;
        };

        $controls = $at('class="sm-vl-controls"');
        self::assertGreaterThan($at('data-step-player'), $controls);
        self::assertLessThan($at('data-edit-table'), $at('data-edit-wave data-video-id'));
        self::assertLessThan($at('data-edit-table'), $controls, 'The Tab key reaches the buttons before the rows.');
        $last = $controls;
        foreach (['edit-undo', 'edit-redo', 'edit-insert', 'edit-delete', 'edit-split', 'edit-merge', 'edit-set-in', 'edit-set-out', 'edit-shift', 'edit-find', 'edit-replace', 'edit-wave'] as $action) {
            $next = $at('data-action="subtitles.' . $action . '"');
            self::assertGreaterThan($last, $next, $action . ' stands after the button before it, in the controls.');
            $last = $next;
        }
        foreach (['data-edit-shift ', 'data-edit-find ', 'data-edit-replace ', 'data-edit-download '] as $field) {
            self::assertGreaterThan($controls, $at($field));
        }
    }

    /** The Tab key follows the order of the page, so a group's controls stand in it as they do on the screen. */
    public function testTheButtonsStandInNamedGroupsInTheOrderOfTheScreen(): void
    {
        $xpath = new \DOMXPath($this->document($this->render('external:41:/tv/Show/Show S01E01.en.srt')));
        $groups = [];
        foreach ($xpath->query('//div[@role="toolbar"]/div[@role="group"]') ?: [] as $group) {
            self::assertInstanceOf(\DOMElement::class, $group);
            $heading = $group->getAttribute('aria-labelledby');
            $name = $heading === '' ? $group->getAttribute('aria-label') : $xpath->evaluate('normalize-space(.//*[@id="' . $heading . '"])', $group);
            self::assertIsString($name);
            $controls = [];
            foreach ($xpath->query('.//button | .//a | .//input', $group) ?: [] as $control) {
                self::assertInstanceOf(\DOMElement::class, $control);
                $says = trim((string) preg_replace('~\s+~', ' ', $control->textContent));
                $controls[] = match (true) {
                    $control->getAttribute('aria-label') !== '' => $control->getAttribute('aria-label'),
                    $says !== '' => $says,
                    default => trim((string) $control->parentNode?->textContent),
                };
            }
            $groups[$name] = $controls;
        }

        self::assertSame([
            'Undo and download' => ['Undo', 'Redo', 'Download'],
            'Cues' => ['Insert Cue', 'Delete', 'Split at Cursor', 'Merge with Next'],
            'Times' => ['Set In', 'Set Out', 'Seconds to shift the checked cues by', 'Shift Checked Cues'],
            'Find and Replace' => ['Text to find', 'Text to put in its place', 'Find Next', 'Replace All', 'Whole Words'],
            'View' => ['Show Waveform', 'Auto Scroll'],
        ], $groups);
        self::assertSame(0.0, $xpath->evaluate('count(//div[@role="toolbar"]/*[not(@role="group")])'), 'Every button stands in a group.');
    }

    public function testATipSaysHowTheArrowKeysChangeATimeUntilAPersonHidesIt(): void
    {
        $xpath = new \DOMXPath($this->document($this->render('external:41:/tv/Show/Show S01E01.en.srt')));
        $guide = '//*[@data-edit-wave]/following-sibling::*[contains(@class, "callout--guide")]';

        $text = $xpath->evaluate('string(' . $guide . ')');
        self::assertIsString($text);
        self::assertStringContainsString("In a cue's start or end, the up and down arrow keys change the part of the time the cursor is on by 1, or by 10 while you hold Shift.", str_replace("\u{a0}", ' ', $text));
        self::assertSame(1.0, $xpath->evaluate('count(' . $guide . '//*[@data-action="tip.hide"][@data-notice-key="help.subtitles.edit-times"])'));
    }

    /** What a person types in a row, in Find, or in Shift while the server draws the step again stays. */
    public function testTheRowsAndTheButtonsStayInThePageWhenTheStepIsDrawnAgain(): void
    {
        $xpath = new \DOMXPath($this->document($this->render('external:41:/tv/Show/Show S01E01.en.srt')));

        foreach (['@role="toolbar"' => 'tools', '@data-edit-table' => 'cues'] as $part => $name) {
            $kept = $xpath->query('//*[' . $part . '][@data-step-keep-always]/@data-step-keep');
            self::assertNotFalse($kept);
            self::assertSame($name . ':external:41:/tv/Show/Show S01E01.en.srt', $kept->item(0)?->nodeValue);
        }
    }

    /** The host's value is the same for every subtitle of a video, so the video plays on when another one is chosen. */
    public function testTheVideoStaysForEverySubtitleOfItsFile(): void
    {
        $kept = [];
        foreach (['external:41:/tv/Show/Show S01E01.en.srt', 'embedded:41:3'] as $focus) {
            $xpath = new \DOMXPath($this->document($this->render($focus)));
            $kept[] = $xpath->evaluate('string(//*[@data-step-player][@data-step-keep-always]/@data-step-keep)');
        }

        self::assertSame(['player:41', 'player:41'], $kept);
    }

    /** A page that holds the cues already is told so in place of getting them again. */
    public function testTheCuesThePageHoldsAreNamedAndNotSent(): void
    {
        $focus = 'external:41:/tv/Show/Show S01E01.en.srt';
        $script = '//script[@data-edit-cues]';

        $sent = new \DOMXPath($this->document($this->render($focus)));
        self::assertSame(0.0, $sent->evaluate('count(' . $script . '[@data-edit-held])'));
        self::assertStringContainsString('"Hi"', Cast::toString($sent->evaluate('string(' . $script . ')')));

        $held = new \DOMXPath($this->document($this->render($focus, extra: ['cues' => [], 'cuesHeld' => true])));
        self::assertSame(1.0, $held->evaluate('count(' . $script . '[@data-edit-held])'));
        self::assertStringNotContainsString('"Hi"', Cast::toString($held->evaluate('string(' . $script . ')')));
    }

    public function testAutoScrollIsOnAndSaysWhatItDoes(): void
    {
        $html = $this->render('external:41:/tv/Show/Show S01E01.en.srt');

        self::assertMatchesRegularExpression('~<label class="switch switch--sm" data-tooltip="[^"]+"><input type="checkbox" role="switch" data-auto-scroll-toggle data-action-change="subtitles\.auto-scroll" checked>.*<span class="switch-label">Auto Scroll</span></label>~s', $html);
    }

    private function document(string $html): \DOMDocument
    {
        $document = new \DOMDocument();
        $errors = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($errors);

        return $document;
    }

    /** @param array{cues?: list<array{key: string, start: int, end: int, text: string}>, cuesHeld?: bool} $extra what differs from the panel of one cue */
    private function render(string $focus, string $language = 'en', array $extra = []): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/_subtitle-step-edit.php', [
            'panel' => $extra + [
                'focus' => $focus, 'videoName' => 'S01E01', 'name' => 'Show S01E01.en.srt', 'position' => 1, 'total' => 1,
                'previous' => '', 'next' => '', 'state' => 'ready', 'reason' => '', 'videoId' => 41, 'language' => $language,
                'cues' => [['key' => '1000:a', 'start' => 1000, 'end' => 2000, 'text' => 'Hi']],
            ],
            'cspNonce' => 'n',
        ]);
    }
}
