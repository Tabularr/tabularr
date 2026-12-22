<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every `.modal-footer` in the views reads as STYLE_GUIDELINES "Dialog actions" says, and every
 * left arrow is a way back that leads a footer.
 *
 * The views are scanned as source text with their PHP masked, and each footer is found by
 * balancing its tags. An `InlineStatus` holder written in PHP stays visible as a status line.
 * A row that breaks a rule fails the build, unless `EXCEPTIONS` names it with the reason the
 * scan cannot tell it from a break. A left arrow outside a footer's first button fails unless
 * `ARROWS_OUTSIDE_FOOTERS` names its view, and one in a script fails unless `SCRIPT_ARROWS`
 * counts it.
 */
final class DialogActionRowsTest extends TestCase
{
    private const string VIEWS_ROOT = 'src/Web/Views';

    /** A button with none of these has no role in an action row. */
    private const array ROLE_CLASSES = ['btn--primary', 'btn--primary-warning', 'btn--danger', 'btn--secondary', 'btn--ghost', 'btn--link'];

    private const array SOLID_CLASSES = ['btn--primary', 'btn--primary-warning'];

    private const array COMMIT_CLASSES = ['btn--primary', 'btn--primary-warning', 'btn--danger'];

    /** Backward navigation, record actions and edit history, the only buttons that lead. */
    private const array LEADING_CLASSES = ['btn--ghost', 'btn--danger', 'btn--link'];

    private const array DISMISS_LABELS = ['Cancel', 'Close'];

    /** An empty element with one of these, or a status role, is a status line waiting for text. */
    private const array STATUS_CLASSES = ['modal-statusbar', 'inline-status', 'field-help'];

    /** Stands in for an `InlineStatus` holder in the masked source, and is no longer than the call. */
    private const string STATUS_PLACEHOLDER = '<s class="inline-status"></s>';

    /** Edit Subtitles moves this element's children into its split footer slot. */
    private const string STEP_FOOTER = 'data-step-part="footer"';

    /** A left arrow, written as an icon case, a Font Awesome class or a script's icon name. */
    private const string LEFT_ARROW = '/Icon::(?:Back|ScrollBack)\b|fa-(?:arrow|angle|chevron|caret|circle-arrow|circle-chevron|square-caret)-left\b|icon(?:Html|Classes)?\(\s*["\'](?:back|scroll-back)["\']/';

    /**
     * Views whose left arrows are not a dialog's way back, with the reason.
     *
     * @var array<string, string>
     */
    private const array ARROWS_OUTSIDE_FOOTERS = [
        'src/Web/Views/layout.php' => 'The topbar Back steps through the browser history of the page, not through a dialog.',
        'src/Web/Views/pages/media-table.php' => 'The table toolbar Back returns through the folders the table opened, not through a dialog.',
        'src/Web/Views/partials/pagination.php' => 'The arrow is the previous page of a list.',
        'src/Web/Views/partials/setup/foot.php' => "Back leads the setup page's own pinned foot, bottom left, and goes to the step before rather than out of a dialog.",
        'src/Web/Views/partials/help/panel.php' => 'Back steps through the pages the help panel showed, and the panel has no footer.',
        'src/Web/Views/partials/library-stats-panel.php' => 'The arrow scrolls the strip of recent titles.',
        'src/Web/Views/partials/media-table/builder-preset-browser-page.php' => "Back leads the Tag Sets view's own foot, bottom left, and goes from a set to the sets rather than out of a dialog.",
    ];

    /**
     * The left arrows each script draws, with the reason each leads a footer.
     *
     * @var array<string, array{int, string}>
     */
    private const array SCRIPT_ARROWS = [
        'web/assets/js/app/help-panel.js' => [1, 'Back steps through the pages the help panel showed, in the frame it draws while a page loads.'],
        'web/assets/js/app/preset-browser-details.js' => [2, 'The way back to the results and the step to the preset before lead a preset\'s details, which have no footer of their own.'],
        'web/assets/js/app/task-preset-dialog.js' => [1, 'Back is the first child of the preset dialog footer it builds.'],
        'web/assets/js/app/track-preset-builder.js' => [1, 'Back is inserted at the start of the standalone builder footer.'],
    ];

    /** Scripts that name every icon rather than draw one. */
    private const array ICON_TABLES = ['icons.js', 'font-awesome-solid-catalog.js', 'utf-symbols.js'];

    private const array VOID_ELEMENTS = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    /**
     * Rows the rules allow that the scan cannot tell apart from a break.
     *
     * @var array<string, array<string, string>> view path to violation to its reason
     */
    private const array EXCEPTIONS = [
        'src/Web/Views/partials/task-monitor-footer.php' => [
            'two solid buttons: "View Results", "View Staged Files", "#task-monitor-real-every", "#task-monitor-real-found", "Download CSV"' => "Each is btn--primary only when it is the run's next step, which \$footerNext names as one of them, and the two Run for Real buttons share that step, so Run for Real is solid only when the button for the files the dry run found does not run, and one is solid at a time.",
        ],
        'src/Web/Views/partials/settings/triggers/wizard-modal.php' => [
            'two solid buttons: "Next", "Save Trigger", "Done"' => 'The wizard shows Next on the first step, Save Trigger on the second and Done on the last, so they replace each other.',
        ],
        'src/Web/Views/partials/set-episode-order/dialog.php' => [
            'two solid buttons: "Review", "set-episode-order.start"' => 'The dialog for several shows Review while a person chooses the orders and Set Order on the step that confirms them, so they replace each other, and the one-series dialog shows only Set Order.',
        ],
        'src/Web/Views/partials/ctx-dialog-trash.php' => [
            '"Dry Run" comes after "an unlabeled button"' => 'Each mode has a Dry Run button and a button that trashes or deletes, and the dialog shows only the active mode\'s two, so the Dry Run button of Titles, drawn after the Files and Folders buttons, always stands before the one button that deletes.',
        ],
        'src/Web/Views/partials/settings/libraries/media-location-modal.php' => [
            'two solid buttons: "Next", "Update Paths"' => 'The dialog shows Next on Locations and Update Paths on Review, so they replace each other.',
        ],
        'src/Web/Views/partials/subtitle-manager.php' => [
            'wrapper .sm-foot-strip holds buttons' => 'Opened from a New Subtitles row, the footer holds that row\'s strip, a callout whose sentence and buttons act on the row, such as Mark as Checked and Ignore, rather than an action row of the dialog, whose own actions run in its steps.',
            'wrapper .sm-foot-strip-note holds buttons' => 'The line above the strip\'s buttons holds the dialog\'s note, whose Refresh shows only while a task the dialog started runs, and no action of the dialog.',
            'wrapper .sm-foot-note holds buttons' => 'The dialog\'s note holds Refresh at its end, which shows only while a task the dialog started runs, beside the sentence that says so, and no action of the dialog.',
        ],
        'src/Web/Views/partials/settings/connections/connection-modal.php' => [
            'two solid buttons: "Save Connection", "Add"' => 'The form shows Test Connection and Save Connection, and the Library Paths step after a new media server shows Skip and Add, so the two rows replace each other.',
            '"Skip" comes after "Save Connection"' => 'The form shows Test Connection and Save Connection, and the Library Paths step after a new media server shows Skip and Add, so the two rows replace each other.',
        ],
    ];

    public function testNoDialogActionRowBreaksTheRules(): void
    {
        $broken = [];
        foreach (self::scan() as $path => $violations) {
            foreach ($violations as $violation) {
                $broken[] = $path . ': ' . $violation;
            }
        }

        self::assertSame(
            [],
            $broken,
            "These action rows break STYLE_GUIDELINES \"Dialog actions\". Fix the row. A row the scan
"
            . "cannot tell from a break goes in EXCEPTIONS with its reason.
" . implode("
", $broken),
        );
    }

    public function testEveryExceptionStillApplies(): void
    {
        $stale = [];
        foreach (self::EXCEPTIONS as $path => $exceptions) {
            $found = self::violationsIn(self::read($path));
            foreach (array_keys($exceptions) as $violation) {
                if (!in_array($violation, $found, true)) {
                    $stale[] = $path . ': ' . $violation;
                }
            }
        }

        self::assertSame([], $stale, "These EXCEPTIONS no longer happen. Remove them.\n" . implode("\n", $stale));
    }

    /** The scan reaches the footers and their buttons, so a clean result is never a vacuous pass. */
    public function testTheScanSeesTheFootersAndTheirButtons(): void
    {
        $footers = 0;
        $buttons = 0;
        foreach (self::viewSources() as $source) {
            foreach (self::footersIn($source) as $footer) {
                $footers++;
                $buttons += count($footer['buttons']);
            }
        }

        self::assertGreaterThan(40, $footers, 'the scan found almost no .modal-footer');
        self::assertGreaterThan(80, $buttons, 'the scan found almost no footer buttons');
    }

    /** A left arrow in a view is on the first button of a footer, unless its view is listed with a reason. */
    public function testEveryLeftArrowInAViewLeadsAFooter(): void
    {
        $stray = [];
        foreach (self::viewSources() as $path => $source) {
            if (isset(self::ARROWS_OUTSIDE_FOOTERS[$path])) {
                continue;
            }
            $leading = [];
            foreach (self::footersIn($source) as $footer) {
                $first = $footer['buttons'][0] ?? null;
                if ($first !== null) {
                    $leading[] = [$first['start'], $first['end']];
                }
            }
            preg_match_all(self::LEFT_ARROW, $source, $arrows, PREG_OFFSET_CAPTURE);
            foreach ($arrows[0] as [, $offset]) {
                $leads = array_filter($leading, static fn(array $range): bool => $offset >= $range[0] && $offset < $range[1]);
                if ($leads === []) {
                    $stray[] = $path . ':' . (substr_count(substr($source, 0, $offset), "\n") + 1);
                }
            }
        }

        self::assertSame(
            [],
            $stray,
            "A left arrow means a way back, which is the first button of a footer, bottom left. Move it there,\n"
            . "or name the view in ARROWS_OUTSIDE_FOOTERS with the reason it is no dialog's way back.\n" . implode("\n", $stray),
        );
    }

    public function testEveryViewOutsideFootersStillDrawsALeftArrow(): void
    {
        $stale = [];
        foreach (array_keys(self::ARROWS_OUTSIDE_FOOTERS) as $path) {
            if (preg_match(self::LEFT_ARROW, self::read($path)) !== 1) {
                $stale[] = $path;
            }
        }

        self::assertSame([], $stale, "These ARROWS_OUTSIDE_FOOTERS draw no left arrow now. Remove them.\n" . implode("\n", $stale));
    }

    /** A script that draws a left arrow is counted in SCRIPT_ARROWS, so a new one is looked at. */
    public function testEveryLeftArrowInAScriptIsCounted(): void
    {
        $repoRoot = dirname(__DIR__, 4);
        $found = [];
        foreach (glob($repoRoot . '/web/assets/js/app/*.js') ?: [] as $file) {
            if (in_array(basename($file), self::ICON_TABLES, true)) {
                continue;
            }
            $count = preg_match_all(self::LEFT_ARROW, (string) file_get_contents($file));
            if ($count > 0) {
                $found['web/assets/js/app/' . basename($file)] = $count;
            }
        }
        $expected = array_map(static fn(array $entry): int => $entry[0], self::SCRIPT_ARROWS);
        ksort($found);
        ksort($expected);

        self::assertSame(
            $expected,
            $found,
            'A script draws a left arrow SCRIPT_ARROWS does not count. Make it the first button of a footer and count it there with the reason.',
        );
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function rowCases(): iterable
    {
        $plain = static fn(string $inner): string => '<div class="modal-footer">' . $inner . '</div>';
        $split = static fn(string $lead, string $end): string => '<div class="modal-footer modal-footer--split">' . $lead
            . '<div class="modal-footer__actions">' . $end . '</div></div>';
        $cancel = '<button class="btn btn--ghost">Cancel</button>';
        $save = '<button class="btn btn--primary">Save</button>';

        yield 'a conforming plain row' => [$plain($cancel . '<button class="btn btn--ghost">Test</button><button class="btn btn--secondary">Apply</button>' . $save), []];
        yield 'a conforming split row' => [
            $split('<button class="btn btn--ghost">Back</button><button class="btn btn--danger">Delete Preset</button><button class="btn btn--link">Reset All</button>'
                . '<div class="modal-statusbar" role="status"></div>', $cancel . $save),
            [],
        ];
        yield 'a report with one ghost Close' => [$plain('<button class="btn btn--ghost">Close</button>'), []];
        yield 'a confirm with two destructive commits' => [$plain($cancel . '<button class="btn btn--danger">Trash Selected</button><button class="btn btn--danger">Trash All</button>'), []];
        yield 'a commit class written in PHP' => [$plain($cancel . '<button class="btn <?= $x ? \'btn--danger\' : \'btn--primary-warning\' ?>">Delete Title</button>'), []];
        yield 'a bare button' => [$plain('<button class="btn">Copy</button>' . $save), ['"Copy" has no role class']];
        yield 'a size is not a role' => [$plain('<button class="btn btn--sm">Copy</button>' . $save), ['"Copy" has no role class']];
        yield 'a Cancel that is not ghost' => [$plain('<button class="btn btn--secondary">Cancel</button>' . $save), ['"Cancel" is not btn--ghost']];
        yield 'a Back that is not ghost' => [$split('<button class="btn btn--danger">Back to Tracks</button>', $save), ['"Back to Tracks" is not btn--ghost']];
        yield 'two solid buttons' => [$plain($cancel . '<button class="btn btn--primary-warning">Move</button>' . $save), ['two solid buttons: "Move", "Save"']];
        yield 'an alternative commit last' => [$plain($cancel . '<button class="btn btn--secondary">Run</button>'), ['the end group ends with "Run", not a commit']];
        yield 'a commit before the alternative' => [$plain($cancel . $save . '<button class="btn btn--secondary">Apply</button>'), [
            '"Apply" comes after "Save"',
            'the end group ends with "Apply", not a commit',
        ]];
        yield 'an action before the dismiss' => [$plain('<button class="btn btn--ghost">Test</button>' . $cancel . $save), ['"Cancel" comes after "Test"']];
        yield 'an action after the alternative' => [$plain('<button class="btn btn--secondary">Apply</button><button class="btn btn--ghost">Test</button>' . $save), ['"Test" comes after "Apply"']];
        yield 'a commit that leads' => [$split('<button class="btn btn--secondary">Apply</button>', $save), ['"Apply" leads, and only Back, record actions and edit history may']];
        yield 'a dismiss that leads' => [$split($cancel, $save), ['"Cancel" leads, and a dismiss opens the end group']];
        yield 'a Back in the end group' => [$plain('<button class="btn btn--ghost">Back</button>' . $save), ['"Back" is in the end group']];
        yield 'a Back after the dismiss' => [$plain($cancel . '<button class="btn btn--ghost">Back</button>' . $save), [
            '"Back" is a way back and is not the first button',
            '"Back" is in the end group',
        ]];
        yield 'a Back after another leading button' => [
            $split('<button class="btn btn--danger">Delete</button><button class="btn btn--ghost">Back</button>', $cancel . $save),
            ['"Back" is a way back and is not the first button'],
        ];
        yield 'a leading Done with the back arrow' => [
            $split('<button class="btn btn--ghost"><i class="<?= Icon::Back->classes() ?>"></i> Done</button>', $cancel . $save),
            [],
        ];
        yield 'a back arrow on a later button' => [
            $split('<button class="btn btn--ghost">Change Task</button><button class="btn btn--ghost"><?= Icon::Back->html() ?> Done</button>', $cancel . $save),
            ['"Done" is a way back and is not the first button'],
        ];
        yield 'a link in the end group' => [$plain('<button class="btn btn--link">Reset All</button>' . $save), ['"Reset All" is btn--link in the end group']];
        yield 'a feature wrapper' => [
            '<div class="modal-footer modal-footer--split"><div class="feature-actions">' . $cancel . $save . '</div></div>',
            ['wrapper .feature-actions holds buttons'],
        ];
        yield 'a named leading history group' => [
            $split('<div class="history" role="group" aria-label="Edit history"><button class="btn btn--ghost">Undo</button><button class="btn btn--ghost">Reset</button></div>', $cancel . $save),
            [],
        ];
        yield 'a dismiss still cannot lead inside a named group' => [
            $split('<div role="group" aria-label="History">' . $cancel . '</div>', $save),
            ['"Cancel" leads, and a dismiss opens the end group'],
        ];
        yield 'a commit still cannot lead inside a named group' => [
            $split('<div role="group" aria-label="History"><button class="btn btn--secondary">Apply</button></div>', $save),
            ['"Apply" leads, and only Back, record actions and edit history may'],
        ];
        yield 'a group without a name remains a feature wrapper' => [
            $split('<div class="feature-actions" role="group"><button class="btn btn--ghost">Undo</button></div>', $cancel . $save),
            ['wrapper .feature-actions holds buttons'],
        ];
        yield 'a spacer' => [$plain('<button class="btn btn--danger">Archive</button><span class="feature-gap"></span>' . $cancel . $save), [
            '"Cancel" comes after "Archive"',
            'empty .feature-gap',
        ]];
        yield 'an end group in a plain footer' => [
            '<div class="modal-footer"><div class="modal-footer__actions">' . $cancel . $save . '</div></div>',
            ['.modal-footer__actions in a footer that is not modal-footer--split'],
        ];
        yield 'an unlabeled button is named by its id' => [$plain('<button class="btn" id="go"><?= $label ?></button>'), [
            '"#go" has no role class',
        ]];
        yield 'a step footer reads as a split footer' => [
            '<div data-step-part="footer"><button class="btn btn--ghost">Back</button><div class="modal-footer__actions">' . $save . '</div></div>',
            [],
        ];
        yield 'a step footer is held to the rules' => [
            '<div data-step-part="footer"><div class="modal-footer__actions"><button class="btn btn--ghost">Back</button>' . $save . '</div></div>',
            ['"Back" is in the end group'],
        ];
        yield 'an unclosed footer' => ['<div class="modal-footer">' . $save, ['a .modal-footer whose end the scan cannot find']];
        yield 'buttons outside a footer are not an action row' => ['<div class="modal-body"><button class="btn">Add</button></div>', []];
        yield 'feedback first in the end group' => [
            $split('<button class="btn btn--ghost">Back</button>', '<div class="inline-status" role="status"></div>' . $cancel . $save),
            [],
        ];
        yield 'feedback before the buttons of a plain footer' => [$plain('<span class="inline-status"></span>' . $cancel . $save), []];
        yield 'feedback outside the end group of a split footer' => [
            $split('<button class="btn btn--ghost">Back</button><div class="inline-status" role="status"></div>', $cancel . $save),
            ['an inline status outside the end group of a split footer'],
        ];
        yield 'feedback after a button in the end group' => [
            $split('', $cancel . '<div class="inline-status" role="status"></div>' . $save),
            ['an inline status after a button'],
        ];
        yield 'feedback after the buttons of a plain footer' => [
            $plain($cancel . $save . '<span class="inline-status" role="status"></span>'),
            ['an inline status after a button'],
        ];
        yield 'an InlineStatus holder written in PHP is an inline status' => [
            $split("<?= InlineStatus::html('', attributes: ['id' => 'x']) ?>", $cancel . $save),
            ['an inline status outside the end group of a split footer'],
        ];
        yield 'a status bar leads a split footer' => [$split('<div class="modal-statusbar"></div>', $cancel . $save), []];
        yield 'a non-button control in the end group is ignored' => [
            $split('', '<div class="segmented-control"><button class="segmented-control__item">Live</button></div>' . $cancel . $save),
            [],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('rowCases')]
    public function testTheRulesReadARow(string $source, array $expected): void
    {
        self::assertSame($expected, self::violationsIn($source));
    }

    /** @return array<string, list<string>> violations not in EXCEPTIONS, by view path */
    private static function scan(): array
    {
        $scan = [];
        foreach (self::viewSources() as $path => $source) {
            $violations = array_values(array_filter(
                self::violationsIn($source),
                static fn(string $violation): bool => !isset(self::EXCEPTIONS[$path][$violation]),
            ));
            if ($violations !== []) {
                $scan[$path] = $violations;
            }
        }

        return $scan;
    }

    /** @return list<string> */
    private static function violationsIn(string $source): array
    {
        $violations = [];
        foreach (self::footersIn($source) as $footer) {
            array_push($violations, ...self::footerViolations($footer));
        }

        return $violations;
    }

    /**
     * @param array{closed: bool, split: bool, buttons: list<array{label: string, classes: list<string>, group: string, arrow: bool, start: int, end: int}>, wrappers: list<string>, spacers: list<string>, plainActions: bool, feedback: list<string>, endSeen: bool} $footer
     * @return list<string>
     */
    private static function footerViolations(array $footer): array
    {
        if (!$footer['closed']) {
            return ['a .modal-footer whose end the scan cannot find'];
        }

        $violations = [];
        $solid = [];
        $end = [];
        foreach ($footer['buttons'] as $index => $button) {
            $classes = $button['classes'];
            $label = $button['label'];
            $isDismiss = in_array($label, self::DISMISS_LABELS, true);
            $isBack = preg_match('/^Back\b/', $label) === 1 || $button['arrow'];
            if ($isBack && $index > 0) {
                $violations[] = '"' . $label . '" is a way back and is not the first button';
            }
            if (array_intersect($classes, self::ROLE_CLASSES) === []) {
                $violations[] = '"' . $label . '" has no role class';
            }
            if (($isDismiss || $isBack) && !in_array('btn--ghost', $classes, true)) {
                $violations[] = '"' . $label . '" is not btn--ghost';
            }
            if (array_intersect($classes, self::SOLID_CLASSES) !== []) {
                $solid[] = '"' . $label . '"';
            }
            if ($button['group'] === 'wrapped') {
                // The wrapper is the break, and the button has no group until it goes.
                continue;
            }
            if ($button['group'] === 'lead') {
                if ($isDismiss) {
                    $violations[] = '"' . $label . '" leads, and a dismiss opens the end group';
                } elseif (array_diff(array_intersect($classes, self::ROLE_CLASSES), self::LEADING_CLASSES) !== []) {
                    $violations[] = '"' . $label . '" leads, and only Back, record actions and edit history may';
                }
                continue;
            }
            if ($isBack) {
                $violations[] = '"' . $label . '" is in the end group';
            }
            if (in_array('btn--link', $classes, true)) {
                $violations[] = '"' . $label . '" is btn--link in the end group';
            }
            $end[] = ['label' => $label, 'rank' => self::endGroupRank($classes, $isDismiss)];
        }

        if (count($solid) > 1) {
            $violations[] = 'two solid buttons: ' . implode(', ', $solid);
        }
        array_push($violations, ...self::orderViolations($end));
        if ($footer['plainActions']) {
            $violations[] = '.modal-footer__actions in a footer that is not modal-footer--split';
        }
        foreach ($footer['wrappers'] as $wrapper) {
            $violations[] = 'wrapper .' . $wrapper . ' holds buttons';
        }
        foreach ($footer['spacers'] as $spacer) {
            $violations[] = $spacer;
        }
        array_push($violations, ...$footer['feedback']);

        return $violations;
    }

    /**
     * Ranks a button by its place in the end group: dismiss, other actions, alternative
     * commits, then the commit.
     *
     * @param list<string> $classes
     */
    private static function endGroupRank(array $classes, bool $isDismiss): int
    {
        if ($isDismiss) {
            return 0;
        }
        if (array_intersect($classes, self::COMMIT_CLASSES) !== []) {
            return 3;
        }

        return in_array('btn--secondary', $classes, true) ? 2 : 1;
    }

    /**
     * @param list<array{label: string, rank: int}> $end
     * @return list<string>
     */
    private static function orderViolations(array $end): array
    {
        $violations = [];
        $highest = null;
        foreach ($end as $button) {
            if ($highest !== null && $button['rank'] < $highest['rank']) {
                $violations[] = '"' . $button['label'] . '" comes after "' . $highest['label'] . '"';
            }
            if ($highest === null || $button['rank'] > $highest['rank']) {
                $highest = $button;
            }
        }

        $last = $end === [] ? null : $end[count($end) - 1];
        if ($last !== null && $highest !== null && $highest['rank'] >= 2 && $last['rank'] !== 3) {
            $violations[] = 'the end group ends with "' . $last['label'] . '", not a commit';
        }

        return $violations;
    }

    /**
     * Finds every `.modal-footer` and step footer in a view and reads its buttons, wrappers and spacers.
     *
     * PHP is masked to spaces first, so offsets into the masked text are offsets into the
     * source, and a class written by PHP is still read from the source.
     *
     * @return list<array{closed: bool, split: bool, buttons: list<array{label: string, classes: list<string>, group: string, arrow: bool, start: int, end: int}>, wrappers: list<string>, spacers: list<string>, plainActions: bool, feedback: list<string>, endSeen: bool}>
     */
    private static function footersIn(string $source): array
    {
        $masked = (string) preg_replace_callback(
            '/<\?(?:php|=)?.*?(?:\?>|\z)/s',
            static function (array $m): string {
                $blank = preg_replace('/[^\n]/', ' ', $m[0]) ?? '';
                if (preg_match('/^<\?=\s*InlineStatus::/', $m[0]) !== 1 || strlen($m[0]) < strlen(self::STATUS_PLACEHOLDER)) {
                    return $blank;
                }

                return self::STATUS_PLACEHOLDER . substr($blank, strlen(self::STATUS_PLACEHOLDER));
            },
            $source,
        );
        preg_match_all('/<(\/?)([a-zA-Z][a-zA-Z0-9-]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/', $masked, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $footers = [];
        foreach ($tags as $index => $tag) {
            $isFooter = in_array('modal-footer', self::classTokens($tag[3][0]), true) || str_contains($tag[3][0], self::STEP_FOOTER);
            if ($tag[1][0] === '' && strtolower($tag[2][0]) === 'div' && $isFooter) {
                $footers[] = self::readFooter($source, $tags, $index);
            }
        }

        return $footers;
    }

    /**
     * @param list<array<int, array{string, int}>> $tags
     * @return array{closed: bool, split: bool, buttons: list<array{label: string, classes: list<string>, group: string, arrow: bool, start: int, end: int}>, wrappers: list<string>, spacers: list<string>, plainActions: bool, feedback: list<string>, endSeen: bool}
     */
    private static function readFooter(string $source, array $tags, int $start): array
    {
        $split = in_array('modal-footer--split', self::classTokens($tags[$start][3][0]), true)
            || str_contains($tags[$start][3][0], self::STEP_FOOTER);
        $footer = ['closed' => false, 'split' => $split, 'buttons' => [], 'wrappers' => [], 'spacers' => [], 'plainActions' => false, 'feedback' => [], 'endSeen' => false];
        /** @var list<array{name: string, classes: list<string>, status: bool, namedGroup: bool, contentStart: int}> $stack */
        $stack = [];
        $buttonName = null;
        $count = count($tags);
        for ($i = $start; $i < $count; $i++) {
            [$whole, $offset] = $tags[$i][0];
            $closing = $tags[$i][1][0] === '/';
            $name = strtolower($tags[$i][2][0]);
            if ($buttonName !== null) {
                // A button's icon and label markup is its content, not the row's structure.
                $buttonName = ($closing && $name === $buttonName) ? null : $buttonName;
                continue;
            }
            if ($closing) {
                $depth = self::depthOf($stack, $name);
                if ($depth === null) {
                    continue;
                }
                $element = $stack[$depth];
                $stack = array_slice($stack, 0, $depth);
                if ($stack === []) {
                    $footer['closed'] = true;

                    return $footer;
                }
                if ($depth === 1) {
                    self::readDirectChild($footer, $element, trim(substr($source, $element['contentStart'], $offset - $element['contentStart'])));
                }
                continue;
            }
            if (in_array($name, self::VOID_ELEMENTS, true) || str_ends_with(rtrim($whole, '> '), '/')) {
                continue;
            }
            $classes = self::classTokens($tags[$i][3][0]);
            if (($name === 'button' || $name === 'a') && in_array('btn', $classes, true)) {
                $button = self::readButton($source, $tags[$i], $stack, $footer);
                $footer['buttons'][] = $button;
                $footer['endSeen'] = $footer['endSeen'] || $button['group'] === 'end';
                $buttonName = $name;
                continue;
            }
            $isStatus = array_intersect($classes, self::STATUS_CLASSES) !== []
                || preg_match('/\s(?:role="(?:status|alert)"|aria-live=)/', $tags[$i][3][0]) === 1;
            $isNamedGroup = self::attribute($tags[$i][3][0], 'role') === 'group'
                && trim(self::attribute($tags[$i][3][0], 'aria-label') ?? '') !== '';
            if (in_array('inline-status', $classes, true)) {
                self::placeFeedback($footer, $stack);
            }
            $stack[] = ['name' => $name, 'classes' => $classes, 'status' => $isStatus, 'namedGroup' => $isNamedGroup, 'contentStart' => $offset + strlen($whole)];
            if ($name === 'div' && count($stack) === 2 && in_array('modal-footer__actions', $classes, true) && !$split) {
                $footer['plainActions'] = true;
            }
        }

        return $footer;
    }

    /**
     * Reports an inline status that is not where footer feedback goes: first in the end group
     * of a split footer, and before the buttons of a plain one. The footer's styles size it to
     * the width the buttons leave only there, and keep it beside them when the footer wraps.
     *
     * @param array{closed: bool, split: bool, buttons: list<array{label: string, classes: list<string>, group: string, arrow: bool, start: int, end: int}>, wrappers: list<string>, spacers: list<string>, plainActions: bool, feedback: list<string>, endSeen: bool} $footer
     * @param list<array{name: string, classes: list<string>, status: bool, namedGroup: bool, contentStart: int}> $stack the open elements, the footer first
     */
    private static function placeFeedback(array &$footer, array $stack): void
    {
        $inActions = count($stack) === 2 && in_array('modal-footer__actions', $stack[1]['classes'], true);
        if (count($stack) === 1 && $footer['split']) {
            $footer['feedback'][] = 'an inline status outside the end group of a split footer';
        } elseif (($inActions || count($stack) === 1) && $footer['endSeen']) {
            $footer['feedback'][] = 'an inline status after a button';
        }
    }

    /**
     * @param list<array{name: string, classes: list<string>, status: bool, namedGroup: bool, contentStart: int}> $stack
     * @return int|null the index of the innermost open element with this tag name
     */
    private static function depthOf(array $stack, string $name): ?int
    {
        for ($depth = count($stack) - 1; $depth >= 0; $depth--) {
            if ($stack[$depth]['name'] === $name) {
                return $depth;
            }
        }

        return null;
    }

    /**
     * Reports an empty direct child of a footer that is no status line, a spacer or a slot a
     * script fills.
     *
     * @param array{closed: bool, split: bool, buttons: list<array{label: string, classes: list<string>, group: string, arrow: bool, start: int, end: int}>, wrappers: list<string>, spacers: list<string>, plainActions: bool, feedback: list<string>, endSeen: bool} $footer
     * @param array{name: string, classes: list<string>, status: bool, namedGroup: bool, contentStart: int} $element
     */
    private static function readDirectChild(array &$footer, array $element, string $content): void
    {
        if ($content !== '' || $element['status']) {
            return;
        }
        $footer['spacers'][] = 'empty .' . ($element['classes'][0] ?? $element['name']);
    }

    /**
     * @param array<int, array{string, int}> $tag
     * @param list<array{name: string, classes: list<string>, status: bool, namedGroup: bool, contentStart: int}> $stack
     * @param array{closed: bool, split: bool, buttons: list<array{label: string, classes: list<string>, group: string, arrow: bool, start: int, end: int}>, wrappers: list<string>, spacers: list<string>, plainActions: bool, feedback: list<string>, endSeen: bool} $footer
     * @return array{label: string, classes: list<string>, group: string, arrow: bool, start: int, end: int}
     */
    private static function readButton(string $source, array $tag, array $stack, array &$footer): array
    {
        [$whole, $offset] = $tag[0];
        $original = substr($source, $offset, strlen($whole));
        preg_match_all('/(?<![\w-])btn--[a-z0-9]+(?:-[a-z0-9]+)*/', (string) self::attribute($original, 'class'), $modifiers);
        $classes = array_values(array_unique(['btn', ...$modifiers[0]]));

        $ancestors = array_slice($stack, 1);
        $inActions = $ancestors !== [] && in_array('modal-footer__actions', $ancestors[0]['classes'], true);
        $inLeadingGroup = $footer['split'] && count($ancestors) === 1 && $ancestors[0]['namedGroup'];
        $wrappers = $inActions || $inLeadingGroup ? array_slice($ancestors, 1) : $ancestors;
        foreach ($wrappers as $wrapper) {
            $name = $wrapper['classes'][0] ?? $wrapper['name'];
            if (!in_array($name, $footer['wrappers'], true)) {
                $footer['wrappers'][] = $name;
            }
        }
        $group = match (true) {
            $wrappers !== [] => 'wrapped',
            $footer['split'] && !$inActions => 'lead',
            default => 'end',
        };
        $end = self::closeOf($source, $offset + strlen($whole));

        return [
            'label'   => self::label($source, $offset + strlen($whole), $original),
            'classes' => $classes,
            'group'   => $group,
            'arrow'   => preg_match(self::LEFT_ARROW, substr($source, $offset, $end - $offset)) === 1,
            'start'   => $offset,
            'end'     => $end,
        ];
    }

    /** The offset of the tag that closes the button or link whose content starts at `$contentStart`. */
    private static function closeOf(string $source, int $contentStart): int
    {
        return preg_match('/<\/(?:button|a)\s*>/i', $source, $m, PREG_OFFSET_CAPTURE, $contentStart) === 1 ? $m[0][1] : $contentStart;
    }

    /** Reads a button's visible text, or its id or action when PHP writes the text. */
    private static function label(string $source, int $contentStart, string $openTag): string
    {
        $close = self::closeOf($source, $contentStart);
        $inner = (string) preg_replace('/<\?(?:php|=)?.*?(?:\?>|\z)/s', ' ', substr($source, $contentStart, $close - $contentStart));
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) preg_replace('/<[^>]*>/', ' ', $inner)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($text !== '') {
            return $text;
        }
        $id = self::attribute($openTag, 'id');
        if ($id !== null && $id !== '') {
            return '#' . $id;
        }

        return self::attribute($openTag, 'data-action') ?? 'an unlabeled button';
    }

    private static function attribute(string $tag, string $name): ?string
    {
        return preg_match('/\s' . preg_quote($name, '/') . '\s*=\s*"([^"]*)"/', $tag, $m) === 1 ? $m[1] : null;
    }

    /** @return list<string> the static class names in a tag's attribute text */
    private static function classTokens(string $attributes): array
    {
        if (preg_match('/(?:^|\s)class\s*=\s*"([^"]*)"/', $attributes, $m) !== 1) {
            return [];
        }

        return preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private static function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 4) . '/' . $path);
    }

    /** @return array<string, string> source text keyed by repo-relative, `/`-separated path */
    private static function viewSources(): array
    {
        $repoRoot = dirname(__DIR__, 4);
        $sources = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repoRoot . '/' . self::VIEWS_ROOT)) as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($repoRoot) + 1));
            $sources[$relative] = (string) file_get_contents($file->getPathname());
        }
        ksort($sources);

        return $sources;
    }
}
