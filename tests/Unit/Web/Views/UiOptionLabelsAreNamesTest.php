<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Presenters\HelpIcon;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\ReadsFolders;

/**
 * Dropdown, radio and segmented-control options are names, not descriptions.
 *
 * An option longer than 32 characters, or one that carries `(`, `:`, `;`, an em
 * dash, or ` - `, is a description stuffed into the control. What the option does
 * belongs in the field's description. Settings descriptions also stay free of the
 * banned-word list and of em dashes. See CODING_STANDARDS "Prose — text the
 * user reads".
 *
 * The same standard covers the prose that is not a settings description: a `title`
 * attribute, the `hx-confirm` and `data-confirm-*` pair the global interceptor turns
 * into a dialog, and an element classed `field-help`, `settings-row-desc`,
 * `modal-form-desc` or `settings-section-desc`. Those are read across the whole view tree and carry no
 * banned word, no em dash and no exclamation mark.
 *
 * The walk is textual, so it sees an attribute whose prose is written where the
 * attribute is, including the copy inside a `<?= ?>` span between two words of it. A
 * string assembled elsewhere and echoed whole into `title="<?= $built ?>"` is out of
 * its reach, which is the limit of reading source rather than rendering it.
 *
 * The exemption list is keyed by relative path and exact label. It starts empty:
 * fix the text rather than exempt it.
 */
#[ReadsFolders('src/Web/Presenters', 'src/Web/Views', 'web/assets/js/app')]
final class UiOptionLabelsAreNamesTest extends TestCase
{
    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';
    private const string JS_DIR = __DIR__ . '/../../../../web/assets/js/app';
    /**
     * Presenters render banner and alert copy as strings rather than as markup in a view,
     * so a walk over the view tree alone never sees it. The library-reachability banner is
     * the worked example: it reached the screen carrying an em dash while every view the
     * guard read was clean.
     */
    private const string PRESENTERS_DIR = __DIR__ . '/../../../../src/Web/Presenters';
    private const string FIXTURE = __DIR__ . '/data/ui-option-labels/banned-shapes.php';
    private const string JS_FIXTURE = __DIR__ . '/data/ui-option-labels/banned-js-strings.js';
    private const int MIN_LABELS = 20;
    private const int MAX_LABEL_LENGTH = 32;

    /**
     * The longest help a hover may carry, in characters.
     *
     * One number, declared on the presenter of the icon that holds longer help and read here so
     * the whole view tree is held to it. Past it the help is a paragraph somebody has to read
     * while holding a pointer still, so it becomes a help icon or the row's own description
     * line.
     */
    private const int MAX_HELP_TEXT_LENGTH = HelpIcon::MAX_HOVER_LENGTH;

    /**
     * The kinds the cap applies to: the two spellings of a hover.
     *
     * A confirm dialog's body and a field's description are read at rest, on the page, and
     * are not held to one sentence.
     */
    private const array HOVER_KINDS = ['title', 'data-tooltip'];

    /**
     * Classes whose whole purpose is to carry help through the tooltip module.
     *
     * A `title` on one of them is the thing that module replaced: it renders after the
     * browser's own delay, in the browser's font, and a keyboard never reaches it.
     */
    private const array TOOLTIP_ONLY_CLASSES = ['help-icon'];

    /**
     * The floor under the help-text walk. The tree carries around 460 of these, so a run
     * that finds fewer than 300 is a walk that lost a directory rather than a tree that
     * lost its tooltips, which is the failure a hit count exists to catch: an extractor
     * finding nothing passes every content assertion.
     */
    private const int MIN_HELP_TEXTS = 300;

    /**
     * Classes whose element body is prose a person reads.
     */
    private const array HELP_CLASSES = [
        'field-help',
        'settings-row-desc',
        'settings-section-desc',
        'modal-form-desc',
        'callout',
        'alert',
    ];

    /**
     * The floor under the JavaScript string walk. The modules carry well over a thousand
     * string literals, so a run that finds fewer than 600 is a scanner that desynchronized
     * on a regular expression or a template literal rather than a tree that lost its copy.
     */
    private const int MIN_JS_STRINGS = 600;

    /**
     * Calls whose argument is written for a log rather than for the screen.
     *
     * A string inside one of these is diagnostic output, which the copy standard does not
     * govern, so the walk skips it by callee name rather than by guessing from the text.
     */
    private const array JS_DIAGNOSTIC_CALLEES = [
        'console.log',
        'console.info',
        'console.warn',
        'console.error',
        'console.debug',
        'console.trace',
        'consoleLog',
        'diagLog',
        'log.debug',
        'log.info',
        'log.warn',
        'log.error',
    ];

    /**
     * @return array<string, array<string, string>> file => [exactLabel => reason]
     */
    private static function exemptions(): array
    {
        /** @var array<string, array<string, string>> $exemptions */
        $exemptions = [
            'web/assets/js/app/filename-token-builder.js' => [
                // The wrap choices are the punctuation itself, not a name with a
                // parenthetical gloss. The rule exists for `Relative (3 hours ago)`.
                '( )' => 'The label is the bracket pair the option wraps a token in.',
            ],
        ];

        return $exemptions;
    }

    private const array BANNED_WORDS = [
        'simply',
        'just',
        'actually',
        'genuinely',
        'please',
        'note that',
        'basically',
        'easily',
        'powerful',
        'seamless',
    ];

    public function testProductionOptionLabelsAreNames(): void
    {
        $violations = [];
        foreach ($this->productionLabels() as $hit) {
            $reason = $this->labelViolation($hit['label']);
            if ($reason === null) {
                continue;
            }
            $fileExemptions = self::exemptions()[$hit['file']] ?? [];
            if (array_key_exists($hit['label'], $fileExemptions)) {
                continue;
            }
            $violations[] = $hit['file'] . ': ' . $reason . ': ' . $hit['label'];
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }

    /** Finder attributes supply copy to the picker and its options panel. */
    public function testFinderDescriptionsAndOptionsFollowTheCopyRules(): void
    {
        $finders = 0;
        $fields = 0;
        foreach ((new TaskRegistry())->all() as $definition) {
            if ($definition->getResultProfile() !== TaskResultProfile::Finder) {
                continue;
            }
            $finders++;
            $label = $definition->getLabel();
            $description = $definition->getDescription();
            self::assertStringStartsWith('Lists ', $description, $label);
            self::assertNull($this->helpTextViolation($description), $label);
            foreach ($definition->getOptionsSchema() as $field) {
                self::assertIsArray($field);
                $fields++;
                self::assertIsString($field['description']);
                self::assertNull($this->helpTextViolation($field['description']), $label);
                $options = $field['options'] ?? [];
                self::assertIsArray($options);
                foreach ($options as $option) {
                    $name = is_array($option) ? $option['label'] : $option;
                    self::assertIsString($name);
                    self::assertNull($this->labelViolation($name), $label . ': ' . $name);
                }
            }
        }
        self::assertGreaterThanOrEqual(19, $finders, 'The walk includes hidden finders and Check tasks.');
        self::assertGreaterThanOrEqual(35, $fields, 'The walk includes the finder option schemas.');
    }

    public function testSettingsDescriptionsAvoidBannedWordsAndEmDashes(): void
    {
        $violations = [];
        foreach ($this->settingsDescriptions() as $hit) {
            $reason = $this->descriptionViolation($hit['text']);
            if ($reason === null) {
                continue;
            }
            $violations[] = $hit['file'] . ': ' . $reason . ': ' . $hit['text'];
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }

    public function testHelpConfirmAndTooltipCopyAvoidsBannedWordsEmDashesAndExclamations(): void
    {
        $violations = [];
        foreach ($this->helpTexts() as $hit) {
            $reason = $this->helpTextViolation($hit['text']);
            if ($reason === null) {
                continue;
            }
            $violations[] = $hit['file'] . ' [' . $hit['kind'] . ']: ' . $reason . ': ' . $hit['text'];
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }

    public function testHoverHelpIsShortEnoughToBeAHover(): void
    {
        $violations = [];
        foreach ($this->helpTexts() as $hit) {
            if (!in_array($hit['kind'], self::HOVER_KINDS, true)) {
                continue;
            }
            $length = $this->hoverTextLength($hit['text']);
            if ($length <= self::MAX_HELP_TEXT_LENGTH) {
                continue;
            }
            $violations[] = $hit['file'] . ' [' . $hit['kind'] . ']: ' . $length . ' characters: '
                . $hit['text'];
        }

        self::assertSame(
            [],
            $violations,
            "Help this long is a paragraph, not a hover. Keep its words and move it "
            . "to HelpIcon::popover() if it fits a dialog's two icons, or put it in the row's description line.\n"
            . implode("\n", $violations),
        );
    }

    /**
     * Help lives on the icon, and the icon carries it as a `data-tooltip`.
     *
     * A `title` on one of these is the native tooltip app/tooltip.js exists to replace, and
     * an element carrying both shows two tooltips on one hover.
     */
    public function testTheHelpIconsCarryNoNativeTitle(): void
    {
        $violations = [];
        foreach ($this->phpFiles(self::VIEWS_DIR) as $relative => $source) {
            $violations = array_merge($violations, $this->helpIconsWithTitle($source, $relative));
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }

    /**
     * The JavaScript half of the cap.
     *
     * A module writes help onto an element as often as a view does, and a string literal is
     * the part of that the walk can measure. One assembled at runtime is out of its reach,
     * the same limit the views have, and the sort through the 61 sites is what covered those.
     */
    public function testJavaScriptHoverHelpIsShortEnoughToBeAHover(): void
    {
        $violations = [];
        foreach ($this->jsFiles(self::JS_DIR) as $relative => $source) {
            foreach ($this->jsHoverHelpFrom($source, $relative) as $hit) {
                if (mb_strlen($hit['text']) <= self::MAX_HELP_TEXT_LENGTH) {
                    continue;
                }
                $violations[] = $hit['file'] . ': ' . mb_strlen($hit['text']) . ' characters: '
                    . $hit['text'];
            }
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }

    /**
     * Both new walks, proved against the fixtures.
     *
     * A cap is the kind of rule that passes for years because nothing is being read. The
     * fixture carries one over-cap hover of each spelling and one help icon wearing a
     * `title`, so a walk that stops seeing them fails here rather than going quiet.
     */
    public function testTheCapWalksSeeTheirBannedShapes(): void
    {
        $source = (string) file_get_contents(self::FIXTURE);
        $overCap = array_values(array_filter(
            $this->helpTextsFrom($source, 'banned-shapes.php'),
            fn(array $hit): bool => in_array($hit['kind'], self::HOVER_KINDS, true)
                && $this->hoverTextLength($hit['text']) > self::MAX_HELP_TEXT_LENGTH,
        ));
        self::assertCount(
            2,
            $overCap,
            'The fixture no longer carries one over-cap title and one over-cap data-tooltip.',
        );
        $kinds = array_values(array_unique(array_column($overCap, 'kind')));
        sort($kinds);
        self::assertSame(
            ['data-tooltip', 'title'],
            $kinds,
            'The cap walk reads only one of the two hover spellings.',
        );

        self::assertNotSame(
            [],
            $this->helpIconsWithTitle($source, 'banned-shapes.php'),
            'The fixture no longer carries a help icon wearing a native title.',
        );

        $jsSource = (string) file_get_contents(self::JS_FIXTURE);
        $jsHits = $this->jsHoverHelpFrom($jsSource, 'banned-js-strings.js');
        $jsOverCap = array_values(array_filter(
            $jsHits,
            fn(array $hit): bool => mb_strlen($hit['text']) > self::MAX_HELP_TEXT_LENGTH,
        ));
        self::assertCount(
            3,
            $jsOverCap,
            'The JavaScript fixture no longer carries one over-cap string per assignment shape: '
            . '`.title =`, `setAttribute("title", …)` and `.dataset.tooltip =`.',
        );
        self::assertNotContains(
            'Indexed.',
            array_column($jsHits, 'text'),
            'The walk read a string that is assigned to something other than a hover.',
        );
    }

    public function testTheHelpTextWalkFindsTheWholeViewTree(): void
    {
        self::assertGreaterThanOrEqual(
            self::MIN_HELP_TEXTS,
            count($this->helpTexts()),
            'The help-text walk found almost nothing. The views path is wrong, or the '
            . 'attribute and class shapes it matches have been renamed.',
        );
    }

    public function testTheWalkFindsAtLeastTwentyOptionLabels(): void
    {
        self::assertGreaterThanOrEqual(
            self::MIN_LABELS,
            count($this->productionLabels()),
            'The option-label walk found almost nothing. The views or JS path is wrong.',
        );
    }

    public function testEveryExemptionNamesALabelThatStillExists(): void
    {
        $found = [];
        foreach ($this->productionLabels() as $hit) {
            $found[$hit['file']][$hit['label']] = true;
        }

        $stale = [];
        foreach (self::exemptions() as $file => $labels) {
            foreach ($labels as $label => $_reason) {
                if (!isset($found[$file][$label])) {
                    $stale[] = $file . ': ' . $label;
                }
            }
        }

        self::assertSame([], $stale, 'Exemption names a label that is gone. Delete the exemption.');
    }

    public function testJavaScriptStringsAvoidBannedWordsEmDashesAndExclamations(): void
    {
        $violations = [];
        foreach ($this->jsUserFacingStrings() as $hit) {
            $reason = $this->helpTextViolation($hit['text']);
            if ($reason === null) {
                continue;
            }
            $violations[] = $hit['file'] . ': ' . $reason . ': ' . $hit['text'];
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }

    public function testTheJavaScriptStringWalkReadsTheWholeModuleTree(): void
    {
        self::assertGreaterThanOrEqual(
            self::MIN_JS_STRINGS,
            count($this->jsUserFacingStrings()),
            'The JavaScript string walk found almost nothing. The module path is wrong, or '
            . 'the scanner lost its place on a regular expression or a template literal.',
        );
    }

    /**
     * The JavaScript walk, proved against its own fixture.
     *
     * Four shapes have to fail and three have to pass. The three are what an extractor gets
     * wrong in opposite directions: a comment read as copy, a diagnostic call read as copy,
     * and a bare em dash placeholder read as prose.
     */
    public function testTheJavaScriptStringWalkFailsForEachBannedShape(): void
    {
        self::assertFileExists(self::JS_FIXTURE);
        $source = (string) file_get_contents(self::JS_FIXTURE);
        $texts = array_column($this->jsUserFacingStringsFrom($source, 'banned-js-strings.js'), 'text');

        $reasons = [];
        foreach ($texts as $text) {
            $reason = $this->helpTextViolation($text);
            if ($reason !== null) {
                $reasons[$reason][] = $text;
            }
        }

        foreach (['emdash', 'exclamation', 'are you sure', 'simply'] as $shape) {
            self::assertArrayHasKey(
                $shape,
                $reasons,
                'The JavaScript fixture no longer contains a string banned for ' . $shape . '.',
            );
        }
        self::assertContains(
            'The folder is missing — check the name.',
            $texts,
            'The walk stopped reading template literals.',
        );

        self::assertNotContains(
            '—',
            $texts,
            'The walk kept a bare em dash placeholder. It carries no words and is data rather than prose.',
        );

        foreach ($texts as $text) {
            self::assertStringNotContainsString(
                '[fixture]',
                $text,
                'The walk read a console argument. Diagnostic output is not screen copy.',
            );
            self::assertStringNotContainsString(
                'fixture.sweep.empty',
                $text,
                'The walk read a diagLog argument. Diagnostic output is not screen copy.',
            );
            self::assertStringNotContainsString(
                'this one is not a string',
                $text,
                'The walk read a comment. A comment is not a string.',
            );
        }
    }

    public function testFixtureFailsForEachBannedShape(): void
    {
        self::assertFileExists(self::FIXTURE);
        $source = (string) file_get_contents(self::FIXTURE);
        $labels = array_merge(
            $this->labelsFromPhp($source, 'banned-shapes.php'),
            $this->labelsFromHtmlOptions($source, 'banned-shapes.php'),
            $this->labelsFromJs($source, 'banned-shapes.php'),
        );
        $found = [];
        foreach ($labels as $hit) {
            $reason = $this->labelViolation($hit['label']);
            if ($reason !== null) {
                $found[$reason][] = $hit['label'];
            }
        }

        foreach (['(', ':', ';', 'emdash', ' - ', 'length'] as $shape) {
            self::assertArrayHasKey(
                $shape,
                $found,
                'The fixture no longer contains a label banned for ' . $shape . '.',
            );
        }

        $descriptions = $this->descriptionsFromSource($source, 'banned-shapes.php');
        $descHits = [];
        foreach ($descriptions as $hit) {
            $reason = $this->descriptionViolation($hit['text']);
            if ($reason !== null) {
                $descHits[] = $reason;
            }
        }
        self::assertNotSame([], $descHits, 'The fixture no longer contains a banned description.');
        self::assertTrue(
            in_array('emdash', $descHits, true) || $this->hasBannedWord(implode(' ', $descHits)),
            'The fixture description must trip the banned-word list or an em dash.',
        );
        $joined = implode(' ', array_column($descriptions, 'text'));
        self::assertNotNull($this->descriptionViolation($joined));
    }

    /**
     * The help-text walk, proved against the same fixture.
     *
     * One entry per shape it reads, so a renamed class or a dropped attribute shows up
     * as a missing key here rather than as a tree that quietly stops being checked. The
     * `title` case that hides its em dash in a `<?= ?>` span is listed on its own,
     * because it is the one an extractor passes by dropping PHP spans wholesale.
     */
    public function testTheHelpTextWalkFailsForEachBannedShape(): void
    {
        $source = (string) file_get_contents(self::FIXTURE);
        $hits = [];
        foreach ($this->helpTextsFrom($source, 'banned-shapes.php') as $hit) {
            $reason = $this->helpTextViolation($hit['text']);
            if ($reason === null) {
                continue;
            }
            $hits[$hit['kind']][] = $reason;
        }

        foreach ([
            'title',
            'hx-confirm',
            'data-confirm-detail',
            'field-help',
            'settings-row-desc',
            'settings-section-desc',
            'modal-form-desc',
        ] as $kind) {
            self::assertArrayHasKey(
                $kind,
                $hits,
                'The fixture no longer contains a banned ' . $kind . ' string.',
            );
        }

        self::assertContains('emdash', $hits['title'], 'The fixture lost its em-dash tooltip.');
        self::assertContains('exclamation', $hits['hx-confirm'], 'The fixture lost its exclamation mark.');
        self::assertContains('simply', $hits['data-confirm-detail'], 'The fixture lost its banned confirm word.');

        $spanned = array_values(array_filter(
            $this->helpTextsFrom($source, 'banned-shapes.php'),
            static fn(array $hit): bool => $hit['kind'] === 'title' && str_contains($hit['text'], '<?='),
        ));
        self::assertNotSame([], $spanned, 'The fixture lost the tooltip whose em dash lives in a PHP span.');
        self::assertSame('emdash', $this->helpTextViolation($spanned[0]['text']));
    }

    /**
     * @return list<array{file: string, label: string}>
     */
    private function productionLabels(): array
    {
        $hits = [];
        foreach ($this->phpFiles(self::VIEWS_DIR) as $relative => $source) {
            $hits = array_merge(
                $hits,
                $this->labelsFromPhp($source, $relative),
                $this->labelsFromHtmlOptions($source, $relative),
            );
        }
        foreach ($this->jsFiles(self::JS_DIR) as $relative => $source) {
            $hits = array_merge($hits, $this->labelsFromJs($source, $relative));
        }

        return $hits;
    }

    /**
     * @return list<array{file: string, text: string}>
     */
    private function settingsDescriptions(): array
    {
        $hits = [];
        $roots = [
            self::VIEWS_DIR . '/pages/settings',
            self::VIEWS_DIR . '/partials/settings',
        ];
        foreach ($roots as $root) {
            foreach ($this->phpFiles($root) as $relative => $source) {
                $hits = array_merge($hits, $this->descriptionsFromSource($source, $relative));
            }
        }

        return $hits;
    }

    /**
     * Every tooltip, confirmation and help panel in the view tree.
     *
     * Three shapes carry the prose the settings rows do not: a `title` attribute, the
     * `hx-confirm` and `data-confirm-*` pair that the global interceptor turns into a
     * dialog, and an element whose class says its body is help text. All three are
     * measured against the same standard as a field description.
     *
     * @return list<array{file: string, kind: string, text: string}>
     */
    private function helpTexts(): array
    {
        $hits = [];
        foreach ($this->phpFiles(self::VIEWS_DIR) as $relative => $source) {
            $hits = array_merge($hits, $this->helpTextsFrom($source, $relative));
        }
        foreach ($this->phpFiles(self::PRESENTERS_DIR) as $relative => $source) {
            $hits = array_merge($hits, $this->helpTextsFrom($source, $relative));
        }

        return $hits;
    }

    /**
     * @return list<array{file: string, kind: string, text: string}>
     */
    private function helpTextsFrom(string $source, string $file): array
    {
        $hits = [];
        $attributes = '/\\b(title|data-tooltip|hx-confirm|data-confirm-[a-z-]+)\\s*=\\s*"([^"]*)"/i';
        if (preg_match_all($attributes, $source, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $hits[] = [
                    'file' => $file,
                    'kind' => mb_strtolower($match[1]),
                    'text' => $match[2],
                ];
            }
        }
        foreach (self::HELP_CLASSES as $class) {
            $element = '/<(span|p|div)\\b[^>]*\\bclass\\s*=\\s*["\'][^"\']*\\b'
                . preg_quote($class, '/')
                . '\\b[^"\']*["\'][^>]*>(.*?)<\\/\\1>/s';
            if (preg_match_all($element, $source, $bodies, PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($bodies as $body) {
                $hits[] = [
                    'file' => $file,
                    'kind' => $class,
                    'text' => trim($body[2]),
                ];
            }
        }

        return $hits;
    }

    /**
     * The prose inside one of those, with PHP code taken out and its literals kept.
     *
     * A view interleaves both, and the halves fail in opposite directions. Checking the
     * raw capture reads `!==` as an exclamation mark, which fired on eight healthy rows.
     * Dropping every `<?php ?>` span instead goes blind to the copy that lives inside
     * one, and `title="… <?= $ok ? '' : ' — inactive' ?>"` is a real shape in this tree.
     * So a span contributes its string literals, with its comments removed first, and
     * everything outside a span is prose as written.
     *
     * @return list<string>
     */
    private function readableParts(string $raw): array
    {
        $parts = [];
        $offset = 0;
        while (($open = strpos($raw, '<?', $offset)) !== false) {
            $parts[] = substr($raw, $offset, $open - $offset);
            $close = strpos($raw, '?>', $open);
            $span = $close === false ? substr($raw, $open) : substr($raw, $open, $close - $open);
            $span = preg_replace('#/\\*.*?\\*/#s', ' ', $span) ?? $span;
            $span = preg_replace('#//[^\n]*#', ' ', $span) ?? $span;
            $literals = "/'((?:\\\\.|[^'])*)'|\"((?:\\\\.|[^\"])*)\"/s";
            if (preg_match_all($literals, $span, $matches, PREG_SET_ORDER) > 0) {
                foreach ($matches as $match) {
                    $parts[] = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
                }
            }
            if ($close === false) {
                return $parts;
            }
            $offset = $close + 2;
        }
        $parts[] = substr($raw, $offset);

        return $parts;
    }

    /**
     * @return list<array{file: string, label: string}>
     */
    private function labelsFromPhp(string $source, string $file): array
    {
        $hits = [];
        if (preg_match_all("/['\"]options['\"]\\s*=>\\s*\\[/", $source, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return $hits;
        }

        foreach ($matches[0] as [$matchText, $offset]) {
            $open = $offset + strlen($matchText) - 1;
            $block = $this->bracketBlock($source, $open);
            if ($block === null) {
                continue;
            }
            if (preg_match_all("/['\"]label['\"]\\s*=>\\s*'((?:\\\\'|[^'])*)'/", $block, $labeled) > 0) {
                foreach ($labeled[1] as $label) {
                    $hits[] = ['file' => $file, 'label' => stripcslashes($label)];
                }
            }
            if (preg_match_all("/['\"]label['\"]\\s*=>\\s*\"((?:\\\\\"|[^\"])*)\"/", $block, $labeledDq) > 0) {
                foreach ($labeledDq[1] as $label) {
                    $hits[] = ['file' => $file, 'label' => stripcslashes($label)];
                }
            }
            if (preg_match_all("/(?:'([^']*)'|\"([^\"]*)\")\\s*=>\\s*'((?:\\\\'|[^'])*)'/", $block, $pairs) > 0) {
                foreach ($pairs[3] as $i => $label) {
                    $key = $pairs[1][$i] !== '' ? $pairs[1][$i] : $pairs[2][$i];
                    // An option's description is a sentence its menu shows under the name, which
                    // the description rules of descriptionsFromSource() read.
                    if ($key === 'label' || $key === 'value' || $key === 'name' || $key === 'description' || str_starts_with($key, '$')) {
                        continue;
                    }
                    $hits[] = ['file' => $file, 'label' => stripcslashes($label)];
                }
            }
        }

        return $hits;
    }

    /**
     * @return list<array{file: string, label: string}>
     */
    private function labelsFromHtmlOptions(string $source, string $file): array
    {
        $hits = [];
        if (preg_match_all('/<option\\b[^>]*>([^<]*)<\\/option>/i', $source, $matches) === 0) {
            return $hits;
        }
        foreach ($matches[1] as $label) {
            $label = trim(html_entity_decode($label, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($label === '' || str_contains($label, '<?=') || str_contains($label, '$')) {
                continue;
            }
            $hits[] = ['file' => $file, 'label' => $label];
        }

        return $hits;
    }

    /**
     * Every string a person reads across the JavaScript modules.
     *
     * @return list<array{file: string, text: string}>
     */
    private function jsUserFacingStrings(): array
    {
        $hits = [];
        foreach ($this->jsFiles(self::JS_DIR) as $relative => $source) {
            $hits = array_merge($hits, $this->jsUserFacingStringsFrom($source, $relative));
        }

        return $hits;
    }

    /**
     * The string and template literals of one module, with comments and diagnostics dropped.
     *
     * Reading the source with a regular expression is what this replaces. A comment holds
     * quotes, a string holds `//`, and a regular expression holds both, so any of the three
     * read on its own desynchronizes the other two and the walk then reports copy that is
     * not copy, or misses copy that is. The scanner below carries one state at a time and
     * MIN_JS_STRINGS is the floor that catches it losing its place.
     *
     * @return list<array{file: string, text: string}>
     */
    private function jsUserFacingStringsFrom(string $source, string $file): array
    {
        $hits = [];
        foreach ($this->jsStringLiterals($source) as $literal) {
            $text = $this->jsProseOf($literal);
            if ($text === '') {
                continue;
            }
            $hits[] = ['file' => $file, 'text' => $text];
        }

        return $hits;
    }

    /**
     * The prose of one literal, or an empty string when it holds none.
     *
     * A module's literals are mostly markup, class names, selectors and keys, and judging
     * those as copy is what makes a walk like this unusable: `row-just-updated` reads as the
     * banned word "just" and `<div data-x="${a ? 1 : 0}">` reads as an exclamation mark. So a
     * hole is dropped, a tag is dropped, and what is left has to read as a sentence, meaning
     * at least one letter and at least one space.
     */
    private function jsProseOf(string $literal): string
    {
        $text = $this->jsWithoutHoles($literal);
        $text = preg_replace('/<[^>]*>/', ' ', $text) ?? $text;
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        if ($text === '' || preg_match('/\p{L}/u', $text) !== 1 || !str_contains($text, ' ')) {
            return '';
        }

        return $text;
    }

    /**
     * Removes every `${...}` hole from a template literal, nesting and all.
     *
     * Matching the hole with a regular expression stops at the first `}`, which leaves the
     * tail of `${a !== "" ? x : y}` behind and that tail reads as an exclamation mark. Braces
     * are counted instead, so a hole that holds an object or a second template goes whole.
     */
    private function jsWithoutHoles(string $text): string
    {
        $out = '';
        $length = strlen($text);
        $index = 0;
        while ($index < $length) {
            if ($text[$index] === '$' && $index + 1 < $length && $text[$index + 1] === '{') {
                $depth = 1;
                $index += 2;
                while ($index < $length && $depth > 0) {
                    if ($text[$index] === '{') {
                        $depth++;
                    } elseif ($text[$index] === '}') {
                        $depth--;
                    }
                    $index++;
                }
                $out .= ' ';
                continue;
            }
            $out .= $text[$index];
            $index++;
        }

        return $out;
    }

    /**
     * Scans JavaScript and returns the contents of every literal outside a diagnostic call.
     *
     * The state machine is the point. It walks one character at a time and is in exactly one
     * of code, line comment, block comment, single quote, double quote or template, so a
     * quote inside a comment and a slash inside a string are both inert. A `/` opens a
     * regular expression only where an expression may start, which is the one place the
     * grammar is genuinely ambiguous, and getting it wrong is what MIN_JS_STRINGS catches.
     *
     * @return list<string>
     */
    private function jsStringLiterals(string $source): array
    {
        $length = strlen($source);
        $out = [];
        $index = 0;
        $previous = '';
        $callee = '';
        $depth = 0;
        $quietUntilDepth = null;

        while ($index < $length) {
            $char = $source[$index];
            $next = $index + 1 < $length ? $source[$index + 1] : '';

            if ($char === '/' && $next === '/') {
                $end = strpos($source, "\n", $index);
                $index = $end === false ? $length : $end;
                continue;
            }
            if ($char === '/' && $next === '*') {
                $end = strpos($source, '*/', $index + 2);
                $index = $end === false ? $length : $end + 2;
                continue;
            }
            if ($char === '/' && $this->jsRegexMayStartAfter($previous)) {
                $index = $this->jsSkipRegex($source, $index);
                $previous = '/';
                continue;
            }
            if ($char === '"' || $char === "'" || $char === '`') {
                [$text, $index] = $this->jsReadLiteral($source, $index, $char);
                if ($quietUntilDepth === null) {
                    $out[] = $text;
                }
                $previous = $char;
                continue;
            }
            if ($char === '(') {
                $depth++;
                if ($quietUntilDepth === null && in_array($callee, self::JS_DIAGNOSTIC_CALLEES, true)) {
                    $quietUntilDepth = $depth;
                }
                $callee = '';
            } elseif ($char === ')') {
                if ($quietUntilDepth !== null && $depth === $quietUntilDepth) {
                    $quietUntilDepth = null;
                }
                $depth = $depth > 0 ? $depth - 1 : 0;
                $callee = '';
            } elseif (preg_match('/[A-Za-z0-9_$.]/', $char) === 1) {
                $callee .= $char;
            } elseif (trim($char) !== '') {
                $callee = '';
            }

            if (trim($char) !== '') {
                $previous = $char;
            }
            $index++;
        }

        return $out;
    }

    /**
     * Reads one literal from its opening quote and returns its contents and the index after it.
     *
     * A template's `${...}` is left in the text rather than evaluated, because what the
     * standard judges is the prose around the hole, and a hole is not a word.
     *
     * @return array{0: string, 1: int}
     */
    private function jsReadLiteral(string $source, int $index, string $quote): array
    {
        $length = strlen($source);
        $position = $index + 1;
        $text = '';
        while ($position < $length) {
            $char = $source[$position];
            if ($char === '\\' && $position + 1 < $length) {
                $text .= $char . $source[$position + 1];
                $position += 2;
                continue;
            }
            if ($char === $quote) {
                return [stripcslashes($text), $position + 1];
            }
            if ($char === "\n" && $quote !== '`') {
                return [stripcslashes($text), $position];
            }
            $text .= $char;
            $position++;
        }

        return [stripcslashes($text), $length];
    }

    /**
     * Whether a `/` at this point opens a regular expression rather than a division.
     */
    private function jsRegexMayStartAfter(string $previous): bool
    {
        return $previous === '' || str_contains('(,=:[!&|?{};+-*%<>~^', $previous);
    }

    /**
     * Returns the index after a regular expression literal, its class brackets respected.
     */
    private function jsSkipRegex(string $source, int $index): int
    {
        $length = strlen($source);
        $position = $index + 1;
        $inClass = false;
        while ($position < $length) {
            $char = $source[$position];
            if ($char === '\\') {
                $position += 2;
                continue;
            }
            if ($char === '[') {
                $inClass = true;
            } elseif ($char === ']') {
                $inClass = false;
            } elseif ($char === '/' && !$inClass) {
                return $position + 1;
            } elseif ($char === "\n") {
                return $position;
            }
            $position++;
        }

        return $length;
    }

    /**
     * @return list<array{file: string, label: string}>
     */
    private function labelsFromJs(string $source, string $file): array
    {
        $hits = [];
        $pattern = '/\\{[^}]{0,500}?\\bvalue\\s*:\\s*[^,]+,[^}]{0,500}?\\blabel\\s*:\\s*([\'"])((?:\\\\.|(?!\\1).)*)\\1'
            . '|'
            . '\\{[^}]{0,500}?\\blabel\\s*:\\s*([\'"])((?:\\\\.|(?!\\3).)*)\\3[^}]{0,500}?\\bvalue\\s*:/s';
        if (preg_match_all($pattern, $source, $matches, PREG_SET_ORDER) === 0) {
            return $hits;
        }
        foreach ($matches as $match) {
            $label = ($match[2] ?? '') !== '' ? $match[2] : ($match[4] ?? '');
            if ($label === '') {
                continue;
            }
            $hits[] = ['file' => $file, 'label' => stripcslashes($label)];
        }

        return $hits;
    }

    /**
     * @return list<array{file: string, text: string}>
     */
    private function descriptionsFromSource(string $source, string $file): array
    {
        $hits = [];
        if (preg_match_all("/['\"]description['\"]\\s*=>\\s*'((?:\\\\'|[^'])*)'/", $source, $matches) > 0) {
            foreach ($matches[1] as $text) {
                $hits[] = ['file' => $file, 'text' => stripcslashes($text)];
            }
        }
        if (preg_match_all("/['\"]description['\"]\\s*=>\\s*\"((?:\\\\\"|[^\"])*)\"/", $source, $matchesDq) > 0) {
            foreach ($matchesDq[1] as $text) {
                $hits[] = ['file' => $file, 'text' => stripcslashes($text)];
            }
        }
        if (preg_match_all('/settings-row-desc["\']?>([^<]+)/', $source, $html) > 0) {
            foreach ($html[1] as $text) {
                $hits[] = ['file' => $file, 'text' => trim($text)];
            }
        }

        return $hits;
    }

    private function labelViolation(string $label): ?string
    {
        if (str_contains($label, '(')) {
            return '(';
        }
        if (str_contains($label, ':')) {
            return ':';
        }
        if (str_contains($label, ';')) {
            return ';';
        }
        if (str_contains($label, '—')) {
            return 'emdash';
        }
        if (str_contains($label, ' - ')) {
            return ' - ';
        }
        if (strlen($label) > self::MAX_LABEL_LENGTH) {
            return 'length';
        }

        return null;
    }

    private function descriptionViolation(string $text): ?string
    {
        if (str_contains($text, '—')) {
            return 'emdash';
        }
        $lower = mb_strtolower($text);
        foreach (self::BANNED_WORDS as $word) {
            // The boundary excludes a hyphen on either side, because `row-just-updated` is a
            // class name rather than the word "just" and `\\b` treats the hyphen as a break.
            $pattern = '/(?<![\\w-])' . preg_quote($word, '/') . '(?![\\w-])/';
            if (preg_match($pattern, $lower) === 1) {
                return $word;
            }
        }

        return null;
    }

    /**
     * A description's rules plus the exclamation mark, over the prose halves of a view.
     */
    private function helpTextViolation(string $raw): ?string
    {
        foreach ($this->readableParts($raw) as $part) {
            if (str_contains($part, '!')) {
                return 'exclamation';
            }
            if (str_contains(mb_strtolower($part), 'are you sure')) {
                return 'are you sure';
            }
            $reason = $this->descriptionViolation($part);
            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * How long a hover reads, counted over the prose halves of the attribute.
     *
     * The raw capture is not the measure. `title="<?= $esc($path) ?>"` is 30 characters of
     * PHP and no words, and a walk that counted those would report a length nobody wrote.
     * So the same decomposition the content rules use decides it: what is outside a PHP span
     * counts as written, a span contributes its string literals, and a value assembled
     * elsewhere is out of reach, which is why the two such cases in this tree were moved off
     * `title` rather than shortened.
     */
    /**
     * Every tag in one view whose class says it carries help and which wears a `title` anyway.
     *
     * @return list<string> one line per offender, ready to print
     */
    private function helpIconsWithTitle(string $source, string $file): array
    {
        $violations = [];
        foreach (self::TOOLTIP_ONLY_CLASSES as $class) {
            $pattern = '/<[a-z][a-z0-9-]*\b[^>]*\bclass\s*=\s*["\'][^"\']*\b'
                . preg_quote($class, '/')
                . '\b[^"\']*["\'][^>]*>/is';
            if (preg_match_all($pattern, $source, $matches) === 0) {
                continue;
            }
            foreach ($matches[0] as $tag) {
                if (preg_match('/\btitle\s*=/i', $tag) === 1) {
                    $violations[] = $file . ' [' . $class . ']: ' . trim($tag);
                }
            }
        }

        return $violations;
    }

    /**
     * Every string literal a module assigns to a hover.
     *
     * Three spellings reach one: `.title =`, `setAttribute("title", …)` and
     * `.dataset.tooltip =`. A template literal's `${…}` holes come out first, because the
     * cap is on the words a reader gets and a hole is not a word.
     *
     * @return list<array{file: string, text: string}>
     */
    private function jsHoverHelpFrom(string $source, string $file): array
    {
        $assignment = '/(?:\.title\s*=\s*|setAttribute\(\s*["\']title["\']\s*,\s*'
            . '|\.dataset\.tooltip\s*=\s*)(["\'`])((?:\\\\.|(?!\1).)*)\1/s';
        if (preg_match_all($assignment, $source, $matches, PREG_SET_ORDER) === 0) {
            return [];
        }

        $hits = [];
        foreach ($matches as $match) {
            $text = trim((string) preg_replace('/\s+/', ' ', $this->jsWithoutHoles(stripcslashes($match[2]))));
            if ($text === '') {
                continue;
            }
            $hits[] = ['file' => $file, 'text' => $text];
        }

        return $hits;
    }

    private function hoverTextLength(string $raw): int
    {
        // An attribute built by PHP concatenation carries no `<?`, because the whole line is
        // already inside one. Wrapping it makes readableParts read it as what it is, so the
        // measure counts the words and not `htmlspecialchars(…, ENT_QUOTES, 'UTF-8')`.
        if (!str_contains($raw, '<?') && preg_match('/\$[A-Za-z_]|->|::/', $raw) === 1) {
            $raw = '<?php ' . $raw . ' ?>';
        }
        $prose = implode(' ', $this->readableParts($raw));
        $prose = trim((string) preg_replace('/\s+/', ' ', $prose));

        return mb_strlen(html_entity_decode($prose, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function hasBannedWord(string $text): bool
    {
        return $this->descriptionViolation($text) !== null && $this->descriptionViolation($text) !== 'emdash';
    }

    private function bracketBlock(string $source, int $open): ?string
    {
        if (!isset($source[$open]) || $source[$open] !== '[') {
            $open = strpos($source, '[', $open);
            if ($open === false) {
                return null;
            }
        }
        $depth = 0;
        $length = strlen($source);
        for ($i = $open; $i < $length; $i++) {
            $ch = $source[$i];
            if ($ch === "'" || $ch === '"') {
                $quote = $ch;
                $i++;
                while ($i < $length) {
                    if ($source[$i] === '\\') {
                        $i++;
                    } elseif ($source[$i] === $quote) {
                        break;
                    }
                    $i++;
                }
                continue;
            }
            if ($ch === '[') {
                $depth++;
            } elseif ($ch === ']') {
                $depth--;
                if ($depth === 0) {
                    return substr($source, $open, $i - $open + 1);
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, string> relative => source
     */
    private function phpFiles(string $root): array
    {
        return $this->files($root, 'php');
    }

    /**
     * @return array<string, string> relative => source
     */
    private function jsFiles(string $root): array
    {
        return $this->files($root, 'js');
    }

    /**
     * @return array<string, string>
     */
    private function files(string $root, string $extension): array
    {
        $out = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== $extension) {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            $relative = $path;
            foreach (['src/Web/Views/', 'web/assets/js/app/'] as $marker) {
                $pos = strpos($path, $marker);
                if ($pos !== false) {
                    $relative = substr($path, $pos);
                    break;
                }
            }
            $out[$relative] = (string) file_get_contents($path);
        }

        return $out;
    }
}
