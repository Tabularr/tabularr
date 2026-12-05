<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A plain segmented control hugs its choices, so its frame ends where its last choice ends.
 *
 * The base frame sets `width: fit-content`, because a flex column or a grid stretches a child
 * to its own width only while the child's width is auto. A frame with its own width therefore
 * keeps to its choices in every parent, which covers the parents a scan of the markup cannot
 * see, such as a column that a compound selector sets or a control that a script builds. A
 * `--fill` control sets `width: 100%` after the base frame, so it still fills its row. An empty
 * bar comes back only when a rule gives a plain control a width or a grow factor of its own,
 * which the tests below refuse.
 */
final class SegmentedControlsHugTheirChoicesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../../';

    /** The markup that draws a segmented control: views, presenters, and the scripts that build one. */
    private const array SOURCES = ['src/Web/Views', 'src/Web/Presenters', 'web/assets/js/app'];

    /**
     * The controls at the top of a partial, in a string a view hands on, or built by a script,
     * with the classes of the parent each one is placed in.
     */
    private const array PLACED_ELSEWHERE = [
        'src/Web/Presenters/GrowthChart.php' => ['growth-chart-head__switches'],
        'src/Web/Presenters/LibraryDefaultViewControl.php' => ['modal-form-control', 'setup-lib__view'],
        'src/Web/Views/partials/ctx-dialog-bulk-rename.php' => ['br-field'],
        'src/Web/Views/partials/set-episode-order/episodes.php' => ['so-inner', 'so-stack'],
        'src/Web/Views/partials/settings/script-tasks/off.php' => ['settings-section-head'],
        'src/Web/Views/partials/settings/tags/pane.php' => ['ttag-tool'],
        'src/Web/Views/partials/settings/tags/_sync-segment.php' => ['modal-form-control'],
        'src/Web/Views/partials/track-preset-builder/_modes.php' => ['modal-form-control'],
        'web/assets/js/app/filename-token-builder.js' => ['br-builder-scope'],
        'web/assets/js/app/task-picker-fields.js' => ['task-picker-mode-row', 'tabs', 'task-picker-run-mode-host'],
    ];

    /**
     * The plain controls that fill their row on purpose, with each choice taking an equal share,
     * so a width on them leaves no empty bar.
     */
    private const array FILLS_ITS_ROW = [
        // At a narrow window the Task dashboard's History range takes the row and `.td-range-option` grows.
        'td-range-options',
    ];

    /** A declaration that sizes a control: a width that is not its content's, or a grow factor. */
    private const string SIZING = '/(?:^|;)\s*(?:width\s*:\s*+(?!fit-content\b|max-content\b)|flex-grow\s*:\s*+(?!0\b)|flex\s*:\s*+(?!none\b|0\b|0 )[\d.])/';

    /** @var array<string, list<array{selector: string, body: string}>>|null */
    private static ?array $rules = null;

    /** The base frame takes its choices' width, and the `--fill` width comes after it so that it wins. */
    #[Test]
    public function theBaseFrameHugsItsChoices(): void
    {
        $base = null;
        $fill = null;
        foreach (self::rules()['segmented-control.css'] ?? [] as $index => $rule) {
            $selectors = self::selectors($rule['selector']);
            if (in_array('.segmented-control', $selectors, true) && preg_match('/(?:^|;)\s*width\s*:\s*fit-content\b/', $rule['body']) === 1) {
                $base = $index;
            }
            if (in_array('.segmented-control--fill', $selectors, true) && preg_match('/(?:^|;)\s*width\s*:\s*100%/', $rule['body']) === 1) {
                $fill = $index;
            }
        }

        self::assertNotNull($base, 'The base .segmented-control rule sets width: fit-content, so no parent stretches the frame past its last choice.');
        self::assertNotNull($fill, 'The .segmented-control--fill rule sets width: 100%, so a fill control spans its row.');
        self::assertGreaterThan($base, $fill, 'The --fill rule comes after the base rule, which has the same specificity, so its width wins.');
    }

    /**
     * No rule on a control's own class, or on `.parent > .segmented-control` for the parent it
     * sits in, gives a plain control a width or a grow factor, which would leave its choices at
     * their own size and an empty bar after them.
     */
    #[Test]
    public function noRuleWidensAPlainControlWhereItSits(): void
    {
        $widened = [];
        foreach (self::controls() as $control) {
            if (in_array('segmented-control--fill', $control['classes'], true) || array_intersect(self::FILLS_ITS_ROW, $control['classes']) !== []) {
                continue;
            }
            $subjects = [];
            foreach ($control['classes'] as $class) {
                if ($class !== 'segmented-control' && !str_starts_with($class, 'segmented-control--')) {
                    $subjects[] = '.' . $class;
                }
            }
            foreach ($control['parents'] ?? [] as $parent) {
                $subjects[] = '.' . $parent . ' > .segmented-control';
            }
            foreach (self::rules() as $file => $rules) {
                foreach ($rules as $rule) {
                    $hit = array_intersect($subjects, self::selectors($rule['selector']));
                    if ($hit !== [] && preg_match(self::SIZING, $rule['body']) === 1) {
                        $widened[] = $control['where'] . ': ' . $file . ' ' . implode(', ', $hit);
                    }
                }
            }
        }

        self::assertSame([], $widened, 'Use a --fill control for one whose choices share the row, or let the plain one end at its last choice.');
    }

    /** The scan finds the controls it is meant to check, so a parser that finds nothing fails here rather than passing. */
    #[Test]
    public function theScanFindsTheDialogControls(): void
    {
        $found = [];
        foreach (self::controls() as $control) {
            $found[$control['where']] = $control['parents'];
        }

        self::assertGreaterThan(40, count($found));
        foreach (['settings/backups/watch-history-restore-dialog.php', 'settings/backups/watch-history-save-dialog.php', 'settings/backups/library-list-export-modal.php'] as $partial) {
            $parents = array_values(array_filter($found, static fn(string $where): bool => str_starts_with($where, 'src/Web/Views/partials/' . $partial . ':'), ARRAY_FILTER_USE_KEY));
            self::assertSame([['field']], $parents, $partial . ' places its control in a .field.');
        }
        $built = array_filter($found, static fn(string $where): bool => str_starts_with($where, 'web/assets/js/app/filename-token-builder.js:'), ARRAY_FILTER_USE_KEY);
        self::assertSame([['br-builder-scope']], array_values($built), 'The scan finds a control a script builds with el().');
    }

    /** Every control a scan cannot place is named with its parent, and every name there is still one. */
    #[Test]
    public function everyControlIsPlaced(): void
    {
        $unplaced = [];
        foreach (self::controls(resolveElsewhere: false) as $control) {
            if ($control['parents'] === null && !in_array('segmented-control--fill', $control['classes'], true)) {
                $unplaced[] = explode(':', $control['where'])[0];
            }
        }
        $unplaced = array_values(array_unique($unplaced));
        sort($unplaced);
        $declared = array_keys(self::PLACED_ELSEWHERE);
        sort($declared);

        self::assertSame($declared, $unplaced, 'Each segmented control whose parent is in another file is named in PLACED_ELSEWHERE with the classes of that parent.');
    }

    /**
     * A width belongs to a `--fill` control, whose choices share it. A width or a grow factor on
     * a plain control, `width: auto` among them, leaves its choices at their own size and an
     * empty bar after them.
     */
    #[Test]
    public function noRuleSizesAPlainControl(): void
    {
        $sized = [];
        foreach (self::rules() as $file => $rules) {
            foreach ($rules as $rule) {
                foreach (self::selectors($rule['selector']) as $selector) {
                    if (preg_match('/(?:^|[\s>+~])\.segmented-control\z/', $selector) === 1 && $selector !== '.segmented-control'
                        && preg_match(self::SIZING, $rule['body']) === 1) {
                        $sized[] = $file . ': ' . $selector;
                    }
                }
            }
        }

        self::assertSame([], $sized, 'Size the `--fill` control instead, or let the plain one end at its last choice.');
    }

    /** The base frame leaves its alignment to the parent, so a control in a toolbar row keeps its place. */
    #[Test]
    public function theBaseFrameSetsNoAlignment(): void
    {
        foreach (self::rules()['segmented-control.css'] ?? [] as $rule) {
            if (in_array('.segmented-control', self::selectors($rule['selector']), true)) {
                self::assertDoesNotMatchRegularExpression('/(?:^|;)\s*(?:align|justify)-self\s*:/', $rule['body']);
            }
        }
    }

    /**
     * Every segmented control in the markup, with its own classes and its parent's. The parent is
     * the element the opening tag sits in, found by counting the tags before it. A control that a
     * script builds with `el()`, `className`, or `classList.add()` has no parent in its file.
     *
     * @return list<array{where: string, classes: list<string>, parents: list<string>|null}>
     */
    private static function controls(bool $resolveElsewhere = true): array
    {
        $token = '(?<![\w-])segmented-control(?![\w-])';
        $controls = [];
        foreach (self::SOURCES as $source) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT . $source, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof SplFileInfo || !in_array($file->getExtension(), ['php', 'js'], true)) {
                    continue;
                }
                $path = str_replace('\\', '/', $file->getPathname());
                $relative = substr($path, (int) strpos($path, $source));
                $text = (string) file_get_contents($path);
                $found = [];
                preg_match_all('/class=\\\\?"((?:<\?.*?\?>|[^"\\\\])*?' . $token . '(?:<\?.*?\?>|[^"\\\\])*)/s', $text, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[1] as [$attribute, $offset]) {
                    // The control's own opening tag is the last one before its class, whether it is a
                    // div, a span, or a nav, so the text before that tag holds its parents.
                    $before = substr($text, 0, $offset);
                    preg_match_all('/<[a-z]/', $before, $opening, PREG_OFFSET_CAPTURE);
                    $own = $opening[0] === [] ? 0 : (int) end($opening[0])[1];
                    $found[] = [$attribute, $offset, self::parentClasses(substr($before, 0, $own))];
                }
                preg_match_all('/(?:\bel\(\s*["\'][\w-]+["\']\s*,\s*|\.className\s*=\s*|\.classList\.add\(\s*)["\'`]([^"\'`]*' . $token . '[^"\'`]*)/', $text, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[1] as [$attribute, $offset]) {
                    $found[] = [$attribute, $offset, null];
                }
                foreach ($found as [$attribute, $offset, $parents]) {
                    $classes = preg_split('/\s+/', trim(preg_replace('/\$\{[^}]*\}|<\?.*?\?>/s', ' ', $attribute) ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    if ($parents === null && $resolveElsewhere) {
                        $parents = self::PLACED_ELSEWHERE[$relative] ?? null;
                    }
                    $controls[] = [
                        'where' => $relative . ':' . (substr_count($text, "\n", 0, $offset) + 1),
                        'classes' => $classes,
                        'parents' => $parents,
                    ];
                }
            }
        }

        return $controls;
    }

    /**
     * The classes of the element open where `$before` ends, or null when the text before holds
     * no open element, as at the top of a partial or in a string a view builds.
     *
     * @return list<string>|null
     */
    private static function parentClasses(string $before): ?array
    {
        preg_match_all('/<(\/?)(div|span|label|section|header|footer|fieldset|form|li|td|dd|nav|p|details)\b((?:[^>"]|"[^"]*")*)>/', $before, $tags, PREG_SET_ORDER);
        $depth = 0;
        foreach (array_reverse($tags) as $tag) {
            if ($tag[1] === '/') {
                $depth++;
                continue;
            }
            if ($depth > 0) {
                $depth--;
                continue;
            }
            if (preg_match('/class=\\\\?"([^"\\\\<$]*)/', $tag[3], $class) !== 1) {
                return [];
            }

            return preg_split('/\s+/', trim($class[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        return null;
    }

    /** @return list<string> the selectors of a selector list, each with its spaces made single */
    private static function selectors(string $list): array
    {
        $selectors = [];
        foreach (preg_split('/,(?![^(]*\))/', $list) ?: [] as $selector) {
            $selectors[] = trim((string) preg_replace('/\s+/', ' ', $selector));
        }

        return $selectors;
    }

    /**
     * The app's style rules by stylesheet in the order they are written, each the innermost
     * block with its selector, so a rule inside a media query counts as the same rule.
     *
     * @return array<string, list<array{selector: string, body: string}>>
     */
    private static function rules(): array
    {
        if (self::$rules !== null) {
            return self::$rules;
        }
        self::$rules = [];
        foreach (glob(self::ROOT . 'web/assets/css/app/*.css') ?: [] as $path) {
            $css = (string) preg_replace('/\/\*.*?\*\//s', '', (string) file_get_contents($path));
            preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
            foreach ($blocks as $block) {
                self::$rules[basename($path)][] = ['selector' => trim($block[1]), 'body' => ';' . $block[2]];
            }
        }

        return self::$rules;
    }
}
