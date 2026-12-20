<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A description stands under its label, never under its control.
 *
 * docs/STYLE_GUIDELINES.md "Where a field's text goes" states the rule. A text under the control of
 * a dialog row says something about the value, and {@see HINTS} lists each with what it says.
 */
final class DescriptionsStandUnderTheLabelTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views/';

    /**
     * The texts under a control, by view: how each starts, and what it says about the value.
     *
     * @var array<string, array<string, string>>
     */
    private const array HINTS = [
        'partials/ctx-dialog-metadata-choices.php' => [
            '<?= ViewEscape::escape($field[\'shown\'][\'why\'])' => 'Why there is no button to the card that changes the value.',
            '<?= MetadataChoicesDialog::defaultsNoteHtml()' => 'Where the default of each value is set.',
        ],
        'partials/ctx-dialog-release-info.php' => ['<?= ViewEscape::escape($fieldHelp[$name])' => 'The format of the value.'],
        'partials/metadata-choice-field.php' => ['<?= $lineHtml ?>' => 'What the choice resolves to.'],
        'partials/opening-rule-modal.php' => ['</p>' => 'The extensions of the chosen group.'],
        'partials/settings/connections/connection-modal.php' => [
            '<span id="connection-api-key-hint-text">' => 'What is stored.',
            'Enter <code' => 'The running sign-in.',
            '</p>' => 'The running sign-in, the watched folders, and the library paths.',
        ],
        'partials/settings/libraries/path-metadata.php' => [
            '<?= ViewEscape::escape($panel->nfoDiffers)' => 'How many of the selected paths have the value.',
            '<?= MetadataChoicesDialog::defaultsNoteHtml()' => 'Where the default of each value is set.',
        ],
        'partials/settings/libraries/path-modal.php' => ['</p>' => 'The media servers found, the watched folder count, and how many of the selected paths have the value.'],
        'partials/settings/notifications/target-modal.php' => [
            'An address is stored.' => 'What is stored.',
            '<span id="nt-headers-hint-text">' => 'What is stored.',
            '<span id="nt-token-hint-text">' => 'What is stored.',
            'Put a script in <code' => 'Where the choices come from.',
            'From 1 to' => 'The range of the value.',
        ],
        'partials/settings/schedules/schedule-modal.php' => ['</p>' => 'The interval Automatic sets.'],
        'partials/settings/tags/modals.php' => [
            '</span>' => 'The name of the loaded file.',
            '</p>' => 'Which output tag Save Rule makes.',
        ],
        'partials/settings/triggers/wizard-modal.php' => ['No saved presets for this task yet.' => 'Why there is nothing to choose.'],
        'partials/title-edit-dialog.php' => [
            'Folder here:' => 'What is stored.',
            'No tags</span>' => 'What is stored.',
            '<?= OptionName::marked($field->disabledReason)' => 'Why the value cannot change.',
        ],
        'partials/track-preset-builder/_setting-names.php' => [
            '</span>' => 'The example of the value.',
            'A <?= ViewEscape::escape($trackNoun) ?> takes the first' => 'The order of the list above it.',
        ],
        'partials/track-preset-builder/_setting-order.php' => ['A rule decides only between tracks' => 'The order of the list above it.'],
    ];

    /** The folder whose lines say what the chosen option does, and follow the choice. */
    private const string CHOICE_LINES = 'partials/track-preset-builder/';

    public function testEveryTextUnderAControlSaysSomethingAboutTheValue(): void
    {
        $unlisted = [];
        $seen = [];
        foreach ($this->views() as $view => $source) {
            foreach (self::textsUnderControls($source) as [$attributes, $text]) {
                if (str_starts_with($view, self::CHOICE_LINES) && str_contains($attributes, 'data-when=')) {
                    continue;
                }
                $start = array_find(array_keys(self::HINTS[$view] ?? []), static fn(string $start): bool => str_starts_with($text, $start));
                if ($start === null) {
                    $unlisted[] = $view . ': ' . substr($text, 0, 60);
                    continue;
                }
                $seen[$view][$start] = true;
            }
        }
        $gone = [];
        foreach (self::HINTS as $view => $starts) {
            foreach (array_diff(array_keys($starts), array_keys($seen[$view] ?? [])) as $start) {
                $gone[] = $view . ': ' . $start;
            }
        }

        self::assertSame([], $unlisted, 'A description goes in the row\'s .modal-form-desc, under the label. A text about the value is listed in HINTS.');
        self::assertSame([], $gone, 'HINTS lists a text that is no longer under a control.');
    }

    public function testADescriptionUnderAControlIsFound(): void
    {
        $row = '<div class="field modal-form-row"><label>Path</label><div class="modal-form-control"><input><p class="field-help">What it does.</p></div></div>';

        self::assertSame([['', 'What it does.']], array_map(static fn(array $found): array => [$found[0], substr($found[1], 0, 13)], self::textsUnderControls($row)));
    }

    /**
     * Each `field-help` between a dialog row's control and the next row: its attributes and its text.
     *
     * @return list<array{string, string}>
     */
    private static function textsUnderControls(string $source): array
    {
        $found = [];
        preg_match_all('/modal-form-control[^"]*"/', $source, $controls, PREG_OFFSET_CAPTURE);
        foreach ($controls[0] as [$match, $offset]) {
            $from = $offset + strlen($match);
            $end = strpos($source, 'modal-form-row', $from);
            $control = substr($source, $from, ($end === false ? strlen($source) : $end) - $from);
            preg_match_all('/class="field-help[^"]*"((?:<\?.*?\?>|[^>])*)>\s*([^\n]{0,200})/s', $control, $texts, PREG_SET_ORDER);
            foreach ($texts as $text) {
                $found[] = [trim($text[1]), $text[2]];
            }
        }

        return $found;
    }

    /** @return iterable<string, string> */
    private function views(): iterable
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::VIEWS, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                yield str_replace('\\', '/', substr($file->getPathname(), strlen(self::VIEWS))) => (string) file_get_contents($file->getPathname());
            }
        }
    }
}
