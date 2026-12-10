<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\TitleCase;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Config\AppDestination;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\TaskMonitorSidePanel;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Names and commands are in title case, and text read as a phrase is in sentence case.
 *
 * Buttons, dialog titles, headings, column headers, tabs, menu items, field labels and
 * options are names, held to `TitleCase::holds()`. Filter chips are read, and carry a capital
 * after their first word only on a known name. The walk is textual, so a PHP span inside the
 * text reads as a placeholder word, and copy assembled elsewhere is out of reach. See
 * CODING_STANDARDS "Prose — text the user reads".
 */
final class UiCapitalizationTest extends TestCase
{
    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';
    private const string PRESENTERS_DIR = __DIR__ . '/../../../../src/Web/Presenters';
    private const string JS_DIR = __DIR__ . '/../../../../web/assets/js/app';
    private const string FIXTURE = __DIR__ . '/data/ui-capitalization/banned-shapes.php';
    private const string JS_FIXTURE = __DIR__ . '/data/ui-capitalization/banned-shapes.js';

    /** The floors under the walks, well below the tree's counts, so a lost directory fails. */
    private const int MIN_NAMES = 1000;
    private const int MIN_PHRASES = 5;

    /** @var list<array{file: string, kind: string, text: string}>|null The walks read the whole tree, so each runs once per process. */
    private static ?array $nameCache = null;

    /** @var list<array{file: string, kind: string, text: string}>|null */
    private static ?array $phraseCache = null;

    /** @var list<string>|null */
    private static ?array $knownNameCache = null;

    /** The word a PHP span or a template hole stands for inside the text. */
    private const string HOLE = 'X';

    /**
     * Classes and roles that make an element an option to choose rather than a command.
     *
     * A table options row is a setting inside a menu, labeled as a field is.
     */
    private const array OPTION_CLASSES = ['segmented-control__item', 'chip', 'table-options-row'];
    private const array OPTION_ROLES = ['radio', 'menuitemradio', 'menuitemcheckbox', 'option', 'switch', 'checkbox'];

    /** Classes that draw a field's label where the field is a group rather than one input. */
    private const array FIELD_LABEL_CLASSES = [
        'modal-form-label', 'shared-builder-field-label', 'jump-list-form-label', 'tcp-field-label', 'ctx-dialog-label', 'auth-label',
    ];

    /** The option class whose text is a filter value, read as a phrase rather than a name. */
    private const string CHIP_CLASS = 'chip';

    /**
     * Proper nouns that keep their capital inside a sentence-case chip.
     *
     * Feature names come from the task registry and the destinations, so this list holds
     * only the products, platforms and terms that have no page of their own.
     */
    private const array PROPER_NOUNS = [
        'Bazarr', 'Chrome', 'Docker', 'Emby', 'Firefox', 'FrankenPHP', 'Jellyfin', 'Lidarr',
        'Linux', 'Mercure', 'Plex', 'Prowlarr', 'Radarr', 'Readarr', 'Sonarr', 'Tailscale',
        'Windows', 'English', 'Matroska', 'Unicode',
    ];

    /** Feature names a chip may carry that no registry lists. */
    private const array FEATURE_NAMES = [
        'Scan & Update', 'Deep Scan & Update', 'Run Task', 'Task Monitor', 'Edit Tracks',
        'Edit Subtitles', 'Bulk Rename', 'Title Tags', 'Media Managers', 'Media Servers',
    ];

    /**
     * Text the walk reads as a name but which is a sentence, keyed by file and exact text.
     *
     * @return array<string, array<string, string>> file => [exactText => reason]
     */
    private static function exemptions(): array
    {
        $message = 'A heading that is a sentence stays in sentence case.';
        $leadIn = 'The label opens a sentence the list below it finishes.';
        $unit = 'A unit keeps its own case.';
        $token = 'A token modifier is written as the template spells it.';
        $inSentence = 'The Auto Tagging rule dialog reads as one sentence, "Tag a title when any file among its @video files meets the conditions, and leave the tag on when it stops.", and each option is words of it.';

        return [
            'src/Web/Views/partials/ctx-dialog-bulk-rename.php' => [
                'lowercase' => 'The case buttons are written in the case each one applies.',
                'Sentence case' => 'The case buttons are written in the case each one applies.',
            ],
            'src/Web/Views/partials/ctx-dialog-upload.php' => [
                'Choose files or drop them here' => 'The drop zone is labeled with an instruction, which is a sentence.',
            ],
            'src/Web/Views/partials/folder-picker-rows.php' => [
                'X Tabularr cannot reach its folders' => 'The muted note after a library row\'s name is a sentence about the row, which the row\'s open button holds beside the name.',
            ],
            'src/Web/Views/partials/import-report-modal.php' => [
                'This installation took' => $leadIn,
            ],
            'src/Web/Views/partials/restore-report-modal.php' => [
                'The database now holds' => $leadIn,
            ],
            'src/Web/Views/partials/settings/libraries/title-folder-exceptions-list.php' => [
                'Title folders are' => 'The header opens a sentence each row\'s dropdown finishes, such as Title folders are One Folder Down.',
            ],
            'src/Web/Views/partials/settings/tags/modals.php' => [
                'any file' => $inSentence, 'every file' => $inSentence, 'no file' => $inSentence,
                'leave the tag on' => $inSentence, 'take the tag off again' => $inSentence,
            ],
            'src/Web/Views/partials/subtitle-manager.php' => [
                'browse' => 'The label is a word inside the sentence around it.',
            ],
            'web/assets/js/app/column-builder.js' => [
                '30 px' => $unit, '90 px' => $unit, '160 px' => $unit, '300 px' => $unit, '600 px' => $unit,
            ],
            'web/assets/js/app/filename-token-builder.js' => [
                'none' => $token, 'no' => $token, 'edition-{ }' => $token, 'imdb-{ }' => $token, 'tmdb-{ }' => $token, 'tvdb-{ }' => $token,
            ],
            'src/Web/Views/partials/task-monitor-failures.php' => [
                'X failed' => 'The toggle reads as a count of failed files, which is status text.',
            ],
            'src/Web/Views/pages/config-schema.php' => [
                'This version of Tabularr cannot read the configuration' => $message,
            ],
            'src/Web/Views/pages/database-renamed.php' => [
                'The database file needs its new name' => $message,
            ],
            'src/Web/Views/pages/disk-full.php' => [
                "The disk that holds X 's data is full" => $message,
            ],
            'src/Web/Views/pages/shared-copy-held.php' => [
                'This preview leaves the shared database copy alone' => $message,
            ],
            'src/Web/Views/pages/restore-offer.php' => [
                'I understand that everything X recorded since this backup is lost.' => 'The checkbox is a sentence the person agrees to before the restore.',
            ],
            'src/Web/Views/pages/startup-failed.php' => [
                'X could not start' => $message,
            ],
            'src/Web/Views/pages/migration.php' => [
                'This database comes from a newer release' => $message,
                'This database is too old for this version' => $message,
                'The database could not be updated' => $message,
                'The database was not updated' => $message,
            ],
            'src/Web/Views/partials/_subtitle-manager-video.php' => [
                'X more subtitles' => 'The heading counts the files below it, which is status text.',
            ],
            'src/Web/Views/partials/track-issues.php' => [
                'X warnings X' => 'The summary counts the warnings it folds away and names their tracks, which is status text.',
            ],
            'src/Web/Views/partials/settings/libraries/owed-refreshes.php' => [
                'Refreshes are suggested after an upgrade' => $message,
            ],
            'web/assets/js/app/playback-consent.js' => [
                'This browser cannot play X video' => $message,
                'Not converting X video' => $message,
            ],
            'web/assets/js/app/context-menus.js' => [
                'mkvmerge' => 'A tool keeps the spelling of its project.',
            ],
            'App\\Tasks\\User\\Subtitles\\SyncSubtitleFiles' => [
                'Changes to and from 25 fps' => 'A unit keeps its symbol, as fps does beside a frame rate.',
            ],
            'App\\Tasks\\User\\Subtitles\\SyncEmbeddedSubtitles' => [
                'Changes to and from 25 fps' => 'A unit keeps its symbol, as fps does beside a frame rate.',
            ],
        ];
    }

    public function testNamesAndCommandsAreInTitleCase(): void
    {
        $violations = [];
        foreach ($this->names() as $hit) {
            // A question is a sentence, as a confirm dialog's "Discard changes?" is.
            if (TitleCase::holds($hit['text']) || str_ends_with($hit['text'], '?') || $this->isExempt($hit)) {
                continue;
            }
            $violations[] = $hit['file'] . ' [' . $hit['kind'] . ']: ' . $hit['text']
                . ' => ' . TitleCase::apply($hit['text']);
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }

    public function testChipsAreInSentenceCase(): void
    {
        $violations = [];
        foreach ($this->phrases() as $hit) {
            $word = $this->capitalInsidePhrase($hit['text']);
            if ($word === null || $this->isExempt($hit)) {
                continue;
            }
            $violations[] = $hit['file'] . ' [' . $hit['kind'] . ']: ' . $hit['text'] . ' (' . $word . ')';
        }

        self::assertSame([], $violations, implode("\n", $violations));
    }

    public function testTheWalksReadTheWholeTree(): void
    {
        self::assertGreaterThanOrEqual(self::MIN_NAMES, count($this->names()), 'The name walk found almost nothing.');
        self::assertGreaterThanOrEqual(self::MIN_PHRASES, count($this->phrases()), 'The phrase walk found almost nothing.');
    }

    public function testEveryExemptionNamesTextThatStillExists(): void
    {
        $found = [];
        foreach (array_merge($this->names(), $this->phrases()) as $hit) {
            $found[$hit['file']][$hit['text']] = true;
        }
        $stale = [];
        foreach (self::exemptions() as $file => $texts) {
            foreach (array_keys($texts) as $text) {
                if (!isset($found[$file][$text])) {
                    $stale[] = $file . ': ' . $text;
                }
            }
        }

        self::assertSame([], $stale, 'An exemption names text that is gone. Delete the exemption.');
    }

    /** Each shape the walks read fails once in the fixtures, so a walk that stops seeing one fails here. */
    public function testTheWalksFailForEachBannedShape(): void
    {
        $source = (string) file_get_contents(self::FIXTURE);
        $jsSource = (string) file_get_contents(self::JS_FIXTURE);
        $names = array_merge(
            $this->namesFromView($source, 'fixture.php'),
            $this->namesFromLiterals($this->phpCode($source), 'fixture.php', 'view-'),
            $this->namesFromJs($jsSource, 'fixture.js'),
        );
        $failing = [];
        foreach ($names as $hit) {
            if (!TitleCase::holds($hit['text'])) {
                $failing[$hit['kind']] = $hit['text'];
            }
        }
        $kinds = [
            'button', 'summary-button', 'link-button', 'modal-title', 'heading', 'th', 'tab', 'menu-item', 'menu-heading', 'section-title',
            'confirm-title', 'confirm-ok', 'menu-option', 'view-button', 'js-button', 'js-summary-button', 'js-menu-item', 'js-menu-heading',
            'summary', 'js-summary', 'js-modal-title', 'js-heading', 'js-panel-title', 'js-fold-title', 'js-confirm-title', 'js-confirm-ok',
            'label', 'setting-label', 'field-label', 'fact-label', 'option', 'view-option', 'view-choice', 'segmented', 'choice', 'view-label', 'js-label', 'js-option',
        ];
        foreach ($kinds as $kind) {
            self::assertArrayHasKey($kind, $failing, 'The fixtures no longer carry a ' . $kind . ' in sentence case.');
        }
        self::assertSame('Download Update to X', $this->textOf('Download Update to <?= $version ?>'), 'A PHP span reads as one word.');
        self::assertSame('Startup errors', $failing['heading'], 'A hint inside a heading is not part of its name.');
        self::assertContains('Edit group', array_column($names, 'text'), 'Both branches of a conditional dialog title are read.');
        self::assertNotContains('remove-item', array_column($names, 'text'), 'An icon key passed to iconHtml() is not copy.');

        $phrases = array_merge($this->phrasesFromView($source, 'fixture.php'));
        $failingPhrases = [];
        foreach ($phrases as $hit) {
            if ($this->capitalInsidePhrase($hit['text']) !== null) {
                $failingPhrases[$hit['kind']] = $hit['text'];
            }
        }
        self::assertArrayHasKey('chip', $failingPhrases, 'The fixture no longer carries a chip in title case.');
        self::assertNull($this->capitalInsidePhrase('Rescan in Sonarr'), 'A proper noun is allowed.');
        self::assertNull($this->capitalInsidePhrase('Skip in Scan & Update'), 'A feature name is allowed.');
        self::assertNull($this->capitalInsidePhrase('Use the API key'), 'An abbreviation is allowed.');
    }

    /** @param array{file: string, kind: string, text: string} $hit */
    private function isExempt(array $hit): bool
    {
        return isset(self::exemptions()[$hit['file']][$hit['text']]);
    }

    /** @return list<array{file: string, kind: string, text: string}> */
    private function names(): array
    {
        if (self::$nameCache !== null) {
            return self::$nameCache;
        }
        $names = [];
        foreach ($this->files(self::VIEWS_DIR, 'php') as $relative => $source) {
            $names = array_merge($names, $this->namesFromView($source, $relative), $this->namesFromLiterals($this->phpCode($source), $relative, 'view-'));
        }
        foreach ($this->files(self::PRESENTERS_DIR, 'php') as $relative => $source) {
            $names = array_merge($names, $this->namesFromLiterals($source, $relative, 'presenter-'));
        }
        foreach ($this->files(self::JS_DIR, 'js') as $relative => $source) {
            $names = array_merge($names, $this->namesFromJs($source, $relative));
        }
        foreach (AppDestination::cases() as $destination) {
            $names[] = ['file' => 'src/Web/Config/AppDestination.php', 'kind' => 'nav', 'text' => $destination->label()];
        }
        foreach (SettingsDestination::cases() as $destination) {
            $names[] = ['file' => 'src/Web/Config/SettingsDestination.php', 'kind' => 'nav', 'text' => $destination->label()];
        }
        $headings = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            $names[] = ['file' => 'src/Tasks', 'kind' => 'task', 'text' => $definition->getLabel()];
            foreach ([...$definition->getOptionsSchema(), ...$definition->getMasterOptionsSchema()] as $field) {
                if (!is_array($field)) {
                    continue;
                }
                if (is_string($field['heading'] ?? null)) {
                    $headings[$field['heading']] = $definition->getClassName();
                }
                $names = array_merge($names, $this->schemaNames($field, $definition->getClassName()));
            }
        }
        // A task option's heading names the group of fields under it in the Run Task panel.
        foreach ($headings as $heading => $class) {
            $names[] = ['file' => $class, 'kind' => 'option-heading', 'text' => (string) $heading];
        }
        foreach ([...array_values(MasterOptions::SECTIONS), TaskMonitorSidePanel::TASK_GROUP] as $title) {
            $names[] = ['file' => 'src/Tasks/Execution/Models/MasterOptions.php', 'kind' => 'option-section', 'text' => $title];
        }

        return self::$nameCache = $names;
    }

    /** @return list<array{file: string, kind: string, text: string}> */
    private function phrases(): array
    {
        if (self::$phraseCache !== null) {
            return self::$phraseCache;
        }
        $phrases = [];
        foreach ($this->files(self::VIEWS_DIR, 'php') as $relative => $source) {
            $phrases = array_merge($phrases, $this->phrasesFromView($source, $relative));
        }

        return self::$phraseCache = $phrases;
    }

    /** @return list<array{file: string, kind: string, text: string}> */
    private function namesFromView(string $source, string $file): array
    {
        $hits = [];
        foreach ($this->elements($source, 'button') as [$attributes, $inner]) {
            if (!$this->isOption($attributes)) {
                $hits[] = $this->hit($file, $this->kindOf($attributes, 'button'), $inner);
            }
        }
        $hits = array_merge($hits, $this->summaries($source, $file, ''), $this->labelsAndOptions($source, $file, ''));
        // A settings row names its setting in the strong text that leads its key column.
        foreach ($this->elementsWithClass($source, 'div', 'settings-row-key') as $inner) {
            if (preg_match('/<strong\b[^>]*>(.*?)<\/strong>/s', $inner, $strong) === 1) {
                $hits[] = $this->hit($file, 'setting-label', $this->withoutAsides($strong[1]));
            }
        }
        foreach ($this->elements($source, 'a') as [$attributes, $inner]) {
            if (preg_match('/\bclass\s*=\s*"[^"]*\bbtn\b/', $attributes) === 1) {
                $hits[] = $this->hit($file, 'link-button', $inner);
            } elseif (preg_match('/\brole\s*=\s*"(?:tab|menuitem)"/', $attributes) === 1) {
                // A link menu item drops its counts and status text, as a div menu item does.
                $hits[] = $this->hit($file, $this->kindOf($attributes, 'link-button'), $this->withoutAsides($inner));
            }
        }
        $hits = array_merge($hits, $this->headingsAndMenus($source, $file, 'heading', 'menu-item'));
        foreach ($this->elements($source, 'th') as [, $inner]) {
            $hits[] = $this->hit($file, 'th', $inner);
        }
        if (preg_match_all("/ModalChrome::title\\(\\s*'((?:\\\\'|[^'])*)'(\\s*\\.)?/", $source, $titles, PREG_SET_ORDER) > 0) {
            foreach ($titles as $title) {
                $text = stripcslashes($title[1]) . (($title[2] ?? '') !== '' ? ' ' . self::HOLE : '');
                $hits[] = ['file' => $file, 'kind' => 'modal-title', 'text' => trim((string) preg_replace('/\s+/', ' ', $text))];
            }
        }
        // A title chosen by a condition reads both branches, and a title led by a value reads it
        // as the placeholder word.
        if (preg_match_all("/ModalChrome::title\\(\\s*\\$[\\w>-]+\\s*\\?\\s*'((?:\\\\'|[^'])*)'\\s*:\\s*'((?:\\\\'|[^'])*)'/", $source, $branches, PREG_SET_ORDER) > 0) {
            foreach ($branches as $branch) {
                $hits[] = ['file' => $file, 'kind' => 'modal-title', 'text' => stripcslashes($branch[1])];
                $hits[] = ['file' => $file, 'kind' => 'modal-title', 'text' => stripcslashes($branch[2])];
            }
        }
        if (preg_match_all("/ModalChrome::title\\(\\s*\\$[\\w>-]+\\s*\\.\\s*'((?:\\\\'|[^'])*)'/", $source, $tails) > 0) {
            foreach ($tails[1] as $tail) {
                $hits[] = ['file' => $file, 'kind' => 'modal-title', 'text' => self::HOLE . ' ' . trim(stripcslashes($tail))];
            }
        }
        // A settings section is declared as a title beside its icon, and the title heads the
        // section and names it in the page's rail.
        if (preg_match_all("/'title'\\s*=>\\s*'((?:\\\\'|[^'])*)'\\s*,\\s*'icon'/", $source, $sections) > 0) {
            foreach ($sections[1] as $title) {
                $hits[] = ['file' => $file, 'kind' => 'section-title', 'text' => stripcslashes($title)];
            }
        }
        if (preg_match_all('/\bdata-confirm-(title|ok|cancel)\s*=\s*"((?:<\?.*?\?>|[^"])*)"/s', $source, $confirms, PREG_SET_ORDER) > 0) {
            foreach ($confirms as $confirm) {
                $hits[] = $this->hit($file, 'confirm-' . $confirm[1], $confirm[2]);
            }
        }
        // An action menu the shared combobox draws is declared as options with a value, a label
        // and an icon. A label joined to a value reads its hole as the placeholder word.
        if (preg_match_all("/\\[\\s*'value'\\s*=>\\s*'[^']*'\\s*,\\s*'label'\\s*=>\\s*'((?:\\\\'|[^'])*)'(\\s*\\.)?[^\\[\\]]*?'icon'\\s*=>/s", $source, $options, PREG_SET_ORDER) > 0) {
            foreach ($options as $option) {
                $text = stripcslashes($option[1]) . (($option[2] ?? '') !== '' ? ' ' . self::HOLE : '');
                $hits[] = ['file' => $file, 'kind' => 'menu-option', 'text' => trim((string) preg_replace('/\s+/', ' ', $text))];
            }
        }
        // A dropdown the shared combobox draws lists its options as a value and a label.
        $pattern = '/[\'"]value[\'"]\s*=>\s*[^,\[\]]+,\s*[\'"]label[\'"]\s*=>\s*(\'(?:\\\\\'|[^\'])*\'|"(?:\\\\"|[^"])*")/';
        if (preg_match_all($pattern, $this->phpCode($source), $choices) > 0) {
            foreach ($choices[1] as $choice) {
                $hits[] = ['file' => $file, 'kind' => 'view-option', 'text' => stripcslashes(substr($choice, 1, -1))];
            }
        }
        // A pane's fact row is a label and a value. The label names a field and the value is
        // data, so only the label is read. A label joined to a name reads its hole as a word. The
        // literal is matched possessively, since backtracking over a long view exhausts the JIT.
        $factPattern = '/\[\s*\'label\'\s*=>\s*((?:\$[\w>-]+(?:\(\))?\s*\.\s*)?)\'((?:[^\'\\\\]|\\\\.)*+)\'\s*,\s*\'value(?:Html)?\'\s*=>/';
        if (preg_match_all($factPattern, $this->phpCode($source), $facts, PREG_SET_ORDER) > 0) {
            foreach ($facts as $fact) {
                $hits[] = ['file' => $file, 'kind' => 'fact-label', 'text' => ($fact[1] !== '' ? self::HOLE : '') . stripcslashes($fact[2])];
            }
        }
        // A segmented control or a radio group declares its choices as a map of value to label,
        // either named for what it lists or looped over in place.
        $maps = ['/\$(?:\w*[oO]ptions|directions|actions|conflicts)\s*=\s*\[(.*?)\];/s', '/foreach\s*\(\s*\[(.*?)\]\s*as\s*\$\w+\s*=>\s*\$label\b/s'];
        foreach ($maps as $pattern) {
            if (preg_match_all($pattern, $this->phpCode($source), $declared) > 0) {
                foreach ($declared[1] as $map) {
                    $hits = array_merge($hits, $this->mapChoices($map, $file));
                }
            }
        }

        return $this->withWords($hits);
    }

    /**
     * The labels of a value-to-label map, each literal joined to a value reading as the placeholder.
     *
     * @return list<array{file: string, kind: string, text: string}>
     */
    private function mapChoices(string $map, string $file): array
    {
        $literal = '\'(?:\\\\\'|[^\'])*\'';
        $part = '(?:' . $literal . '|\$[\w>-]+(?:\(\))?|[A-Z]\w*::\w+(?:->\w+)?)';
        $pattern = '/[\'"]?(\w*)[\'"]?(?:->value)?\s*=>\s*(' . $part . '(?:\s*\.\s*' . $part . ')*)\s*(?=[,\]]|$)/s';
        if (preg_match_all($pattern, $map, $entries, PREG_SET_ORDER) === 0) {
            return [];
        }
        $hits = [];
        foreach ($entries as [, $key, $expression]) {
            if (in_array($key, ['value', 'optClass', 'icon', 'name', 'description', 'tooltip', 'hint'], true) || !str_contains($expression, "'")) {
                continue;
            }
            $text = preg_replace_callback(
                '/' . $literal . '|\S+/',
                static fn(array $piece): string => str_starts_with($piece[0], "'") ? stripcslashes(substr($piece[0], 1, -1)) : (trim($piece[0]) === '.' ? '' : self::HOLE),
                $expression,
            ) ?? $expression;
            $text = trim((string) preg_replace('/\s+/', ' ', $text));
            // A map of keys to message keys or column names holds identifiers rather than copy.
            if (preg_match('/^[a-z][\w.-]*$/', $text) !== 1) {
                $hits[] = ['file' => $file, 'kind' => 'view-choice', 'text' => $text];
            }
        }

        return $hits;
    }

    /**
     * Disclosure summaries. One drawn as a button is a command, and any other names the group
     * it folds away, so both are names. Its counts and hints are left out.
     *
     * @return list<array{file: string, kind: string, text: string}>
     */
    private function summaries(string $markup, string $file, string $prefix): array
    {
        $hits = [];
        foreach ($this->elements($markup, 'summary') as [$attributes, $inner]) {
            $kind = preg_match('/\bclass\s*=\s*"[^"]*\bbtn\b/', $attributes) === 1 ? 'summary-button' : 'summary';
            $hits[] = $this->hit($file, $prefix . $kind, $this->withoutAsides($inner));
        }

        return $hits;
    }

    /** A view's PHP code alone, so the literal walk reads the markup its strings build and not its HTML. */
    private function phpCode(string $source): string
    {
        if (preg_match_all('/<\?(?:php|=)?(.*?)(?:\?>|$)/s', $source, $blocks) === 0) {
            return '';
        }

        return implode("\n", $blocks[1]);
    }

    /**
     * Headings and menu items in markup, with the hints, counts and buttons inside them removed.
     *
     * @return list<array{file: string, kind: string, text: string}>
     */
    private function headingsAndMenus(string $markup, string $file, string $headingKind, string $menuKind): array
    {
        $hits = [];
        foreach (['h1', 'h2', 'h3', 'h4', 'h5', 'h6'] as $tag) {
            foreach ($this->elements($markup, $tag) as [, $inner]) {
                $hits[] = $this->hit($file, $headingKind, $this->withoutAsides($inner));
            }
        }
        foreach (['div', 'button'] as $tag) {
            foreach ($this->elements($markup, $tag) as [$attributes, $inner]) {
                $isMenuItem = preg_match('/\bclass\s*=\s*"[^"]*(?<![\w-])menu-item(?![\w-])/', $attributes) === 1
                    || preg_match('/\brole\s*=\s*"menuitem"/', $attributes) === 1;
                if ($isMenuItem && $tag === 'div' && !$this->isOption($attributes)) {
                    $hits[] = $this->hit($file, $menuKind, $this->withoutAsides($inner));
                }
            }
        }
        // A menu heading names the group of items below it. It sits inside the menu's own div,
        // so it is matched by its class rather than as the next div.
        foreach ($this->elementsWithClass($markup, 'div|span', 'menu-heading') as $inner) {
            $hits[] = $this->hit($file, str_replace('menu-item', 'menu-heading', $menuKind), $this->withoutAsides($inner));
        }

        return $hits;
    }

    /** The inner source without the buttons, hints, counts and badges a heading or a menu item holds. */
    private function withoutAsides(string $inner): string
    {
        $inner = preg_replace('/<button\b.*?<\/button>/s', ' ', $inner) ?? $inner;

        return preg_replace(
            '/<(span|small|b)\b[^>]*class="[^"]*(?:hint|desc|meta|count|badge|kbd)[^"]*"[^>]*>.*?<\/\1>/s',
            ' ',
            $inner,
        ) ?? $inner;
    }

    /**
     * @param list<array{file: string, kind: string, text: string}> $hits
     * @return list<array{file: string, kind: string, text: string}>
     */
    private function withWords(array $hits): array
    {
        return array_values(array_filter($hits, static fn(array $hit): bool => preg_match('/\p{L}{2}/u', $hit['text']) === 1));
    }

    /** @return list<array{file: string, kind: string, text: string}> */
    private function phrasesFromView(string $source, string $file): array
    {
        $hits = [];
        foreach ($this->elements($source, 'button') as [$attributes, $inner]) {
            if ($this->isChip($attributes)) {
                $hits[] = $this->hit($file, 'chip', $inner);
            }
        }

        return $this->withWords($hits);
    }

    /**
     * Field labels, options and the choices of option buttons in markup.
     *
     * A label drops the control, the hints and the counts it wraps, so only its own words are read.
     *
     * @return list<array{file: string, kind: string, text: string}>
     */
    private function labelsAndOptions(string $markup, string $file, string $prefix): array
    {
        $hits = [];
        foreach ($this->elements($markup, 'label') as [, $inner]) {
            $inner = preg_replace('/<(select|textarea)\b.*?<\/\1>/s', ' ', $inner) ?? $inner;
            $hits[] = $this->hit($file, $prefix . 'label', $this->withoutAsides($inner));
        }
        foreach (self::FIELD_LABEL_CLASSES as $class) {
            foreach ($this->elementsWithClass($markup, 'span|div|p|legend', $class) as $inner) {
                $hits[] = $this->hit($file, $prefix . 'field-label', $this->withoutAsides($inner));
            }
        }
        foreach ($this->elements($markup, 'option') as [, $inner]) {
            $hits[] = $this->hit($file, $prefix . 'option', $inner);
        }
        foreach ($this->elements($markup, 'button') as [$attributes, $inner]) {
            if ($this->isOption($attributes) && !$this->isChip($attributes)) {
                $kind = preg_match('/\bsegmented-control__item\b/', $attributes) === 1 ? 'segmented' : 'choice';
                $hits[] = $this->hit($file, $prefix . $kind, $this->withoutAsides($inner));
            }
        }

        return $hits;
    }

    /**
     * A task option's label and the labels of its choices, as the Run Task panel shows them.
     *
     * @param array<mixed> $field
     * @return list<array{file: string, kind: string, text: string}>
     */
    private function schemaNames(array $field, string $class): array
    {
        $hits = [];
        if (is_string($field['label'] ?? null)) {
            $hits[] = ['file' => $class, 'kind' => 'option-label', 'text' => $field['label']];
        }
        foreach (is_array($field['options'] ?? null) ? $field['options'] : [] as $choice) {
            if (is_array($choice) && is_string($choice['label'] ?? null)) {
                $hits[] = ['file' => $class, 'kind' => 'option-choice', 'text' => $choice['label']];
            }
        }

        return $this->withWords($hits);
    }

    /** @return list<array{file: string, kind: string, text: string}> */
    private function namesFromJs(string $source, string $file): array
    {
        $hits = [];
        $literal = '(`(?:\\\\.|[^`])*`|"(?:\\\\.|[^"])*"|\'(?:\\\\.|[^\'])*\')';
        if (preg_match_all('/\bctxItem\(\s*' . $literal . '\s*,\s*' . $literal . '/s', $source, $items, PREG_SET_ORDER) > 0) {
            foreach ($items as $item) {
                $hits[] = $this->hit($file, 'js-menu-item', $this->jsText(substr($item[2], 1, -1)));
            }
        }
        if (preg_match_all('/\bctxSubmenu\(\s*' . $literal . '/s', $source, $menus, PREG_SET_ORDER) > 0) {
            foreach ($menus as $menu) {
                $hits[] = $this->hit($file, 'js-menu-item', $this->jsText(substr($menu[1], 1, -1)));
            }
        }
        if (preg_match_all('/\bmodalTitleHtml\(\s*' . $literal . '/s', $source, $titles, PREG_SET_ORDER) > 0) {
            foreach ($titles as $title) {
                $hits[] = $this->hit($file, 'js-modal-title', $this->jsText(substr($title[1], 1, -1)));
            }
        }
        if (preg_match_all('/\b(?:okLabel|cancelLabel)\s*:\s*' . $literal . '/s', $source, $labels, PREG_SET_ORDER) > 0) {
            foreach ($labels as $label) {
                $hits[] = $this->hit($file, 'js-confirm-ok', $this->jsText(substr($label[1], 1, -1)));
            }
        }
        if (preg_match_all('/\baltOk\s*:\s*[^{}]*?\{\s*label\s*:\s*' . $literal . '/s', $source, $alternatives, PREG_SET_ORDER) > 0) {
            foreach ($alternatives as $alternative) {
                $hits[] = $this->hit($file, 'js-confirm-ok', $this->jsText(substr($alternative[1], 1, -1)));
            }
        }
        foreach ($this->jsConfirmOptions($source) as $options) {
            if (preg_match('/\btitle\s*:\s*' . $literal . '/s', $options, $title) === 1) {
                $hits[] = $this->hit($file, 'js-confirm-title', $this->jsText(substr($title[1], 1, -1)));
            }
        }
        // A menu group is declared with the heading it is listed under.
        if (preg_match_all('/\bheading\s*:\s*' . $literal . '/s', $source, $groups, PREG_SET_ORDER) > 0) {
            foreach ($groups as $group) {
                $hits[] = $this->hit($file, 'js-menu-heading', $this->jsText(substr($group[1], 1, -1)));
            }
        }
        // A Run Task panel's title and an option fold's title, either of which may join values
        // to literals. The fold title is the third argument of groupedFieldsHtml().
        $joined = '((?:' . $literal . '|[\w.]+)(?:\s*\+\s*(?:' . $literal . '|[\w.]+))*)';
        foreach (['panelHeadHtml' => 'js-panel-title', 'foldHtml' => 'js-fold-title'] as $function => $kind) {
            if (preg_match_all('/\b' . $function . '\(\s*' . $joined . '\s*[,)]/s', $source, $calls, PREG_SET_ORDER) > 0) {
                foreach ($calls as $call) {
                    $hits[] = $this->hit($file, $kind, $this->jsJoinedText($call[1]));
                }
            }
        }
        if (preg_match_all('/\bgroupedFieldsHtml\(/', $source, $folds, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($folds[0] as [$call, $offset]) {
                $argument = $this->jsArgument($source, $offset + strlen($call), 2);
                if ($argument !== null && preg_match('/^' . $joined . '$/s', $argument) === 1) {
                    $hits[] = $this->hit($file, 'js-fold-title', $this->jsJoinedText($argument));
                }
            }
        }
        // A dropdown or a choice list built in a module declares each option as a key and a label.
        if (preg_match_all('/\{\s*(?:value|policy|field)\s*:\s*[^,{}]+,\s*label\s*:\s*' . $joined . '\s*[,}]/s', $source, $choices, PREG_SET_ORDER) > 0) {
            foreach ($choices as $choice) {
                $hits[] = $this->hit($file, 'js-option', $this->jsJoinedText($choice[1]));
            }
        }
        $hits = array_merge($hits, $this->namesFromLiterals($source, $file, 'js-'));

        return array_values(array_filter(
            $this->withWords($hits),
            static fn(array $hit): bool => !str_contains($hit['text'], '//'),
        ));
    }

    /**
     * Buttons, headings and menu items in the markup a file builds from string literals.
     *
     * A presenter and a module both write markup as strings, so the view walk, which masks
     * PHP code, never sees it.
     *
     * @return list<array{file: string, kind: string, text: string}>
     */
    private function namesFromLiterals(string $source, string $file, string $prefix): array
    {
        $markup = $this->jsMarkup($source);
        $hits = [];
        foreach ($this->elements($markup, 'button') as [$attributes, $inner]) {
            if (!$this->isOption($attributes)) {
                $hits[] = $this->hit($file, $prefix . 'button', $inner);
            }
        }
        $hits = array_merge($hits, $this->summaries($markup, $file, $prefix), $this->labelsAndOptions($markup, $file, $prefix));

        return $this->withWords(array_merge($hits, $this->headingsAndMenus($markup, $file, $prefix . 'heading', $prefix . 'menu-item')));
    }

    /**
     * The options object of every `confirmAsk()` and `confirmDialog()` call, braces matched.
     *
     * @return list<string>
     */
    private function jsConfirmOptions(string $source): array
    {
        if (preg_match_all('/\bconfirm(?:Ask|Dialog)\(\s*\{/', $source, $calls, PREG_OFFSET_CAPTURE) === 0) {
            return [];
        }
        $out = [];
        foreach ($calls[0] as [$call, $offset]) {
            $start = $offset + strlen($call) - 1;
            $depth = 0;
            $length = strlen($source);
            for ($i = $start; $i < $length; $i++) {
                $char = $source[$i];
                if ($char === '"' || $char === "'" || $char === '`') {
                    for ($i++; $i < $length && $source[$i] !== $char; $i++) {
                        $i += $source[$i] === '\\' ? 1 : 0;
                    }
                    continue;
                }
                $depth += $char === '{' ? 1 : ($char === '}' ? -1 : 0);
                if ($depth === 0) {
                    $out[] = substr($source, $start, $i - $start + 1);
                    break;
                }
            }
        }

        return $out;
    }

    /** The text of literals and values joined with `+`, each value read as the placeholder word. */
    private function jsJoinedText(string $expression): string
    {
        if (preg_match_all('/`(?:\\\\.|[^`])*`|"(?:\\\\.|[^"])*"|\'(?:\\\\.|[^\'])*\'|[\w.]+/s', $expression, $parts) === 0) {
            return '';
        }
        $text = '';
        foreach ($parts[0] as $part) {
            $text .= preg_match('/^[`"\']/', $part) === 1 ? $this->jsText(substr($part, 1, -1)) : ' ' . self::HOLE . ' ';
        }

        return $text;
    }

    /** The source of a call's argument at this index, from just inside its opening parenthesis. */
    private function jsArgument(string $source, int $start, int $index): ?string
    {
        $depth = 0;
        $current = 0;
        $from = $start;
        $length = strlen($source);
        for ($i = $start; $i < $length; $i++) {
            $char = $source[$i];
            if ($char === '"' || $char === "'" || $char === '`') {
                for ($i++; $i < $length && $source[$i] !== $char; $i++) {
                    $i += $source[$i] === '\\' ? 1 : 0;
                }
                continue;
            }
            if ($char === '/' && ($source[$i + 1] ?? '') === '*') {
                $end = strpos($source, '*/', $i + 2);
                $i = $end === false ? $length : $end + 1;
                continue;
            }
            $depth += in_array($char, ['(', '[', '{'], true) ? 1 : (in_array($char, [')', ']', '}'], true) ? -1 : 0);
            if ($depth < 0 || ($depth === 0 && $char === ',')) {
                if ($current === $index) {
                    return trim(substr($source, $from, $i - $from));
                }
                if ($depth < 0) {
                    return null;
                }
                $current++;
                $from = $i + 1;
            }
        }

        return null;
    }

    /**
     * The markup a module writes, which is its string and template literals joined.
     *
     * Comments are removed first so a `<button>` named in a comment is not read as markup. A
     * literal that is a bare key, such as an icon name passed to `iconHtml()`, carries no copy.
     */
    private function jsMarkup(string $source): string
    {
        $source = preg_replace('#/\*.*?\*/#s', ' ', $source) ?? $source;
        $source = preg_replace('#(?<![:"\'`\\\\])//[^\n]*#', ' ', $source) ?? $source;
        if (preg_match_all('/`(?:\\\\.|[^`])*`|"(?:\\\\.|[^"\n])*"|\'(?:\\\\.|[^\'\n])*\'/s', $source, $literals) === 0) {
            return '';
        }
        $parts = [];
        foreach ($literals[0] as $literal) {
            // An escaped quote is the quote itself, so `class=\"btn\"` reads as an attribute.
            $body = str_replace(['\\"', "\\'"], ['"', "'"], substr($literal, 1, -1));
            $parts[] = preg_match('/^[a-z][a-z0-9-]*$/', $body) === 1 ? ' ' : $this->jsText($body);
        }

        return implode('', $parts);
    }

    /** A JS literal's text: an icon hole is dropped, any other `${…}` hole is the placeholder word. */
    private function jsText(string $literal): string
    {
        $text = '';
        $length = strlen($literal);
        for ($i = 0; $i < $length; $i++) {
            if ($literal[$i] === '$' && ($literal[$i + 1] ?? '') === '{') {
                $depth = 1;
                $start = $i;
                for ($i += 2; $i < $length && $depth > 0; $i++) {
                    $depth += $literal[$i] === '{' ? 1 : ($literal[$i] === '}' ? -1 : 0);
                }
                $hole = substr($literal, $start, $i - $start);
                $i--;
                $text .= preg_match('/icon/i', $hole) === 1 ? ' ' : ' ' . self::HOLE . ' ';
                continue;
            }
            $text .= $literal[$i];
        }
        $text = preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', static fn(array $m): string => mb_chr((int) hexdec($m[1])), $text) ?? $text;

        return $text;
    }

    /**
     * Every element with this tag, as its opening tag's attributes and its inner source.
     *
     * PHP spans are masked to spaces before matching, so a `?>` or `->` inside an attribute
     * does not end the tag, and the inner source is cut from the original at the same offsets.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function elements(string $source, string $tag): array
    {
        $masked = preg_replace_callback('/<\?(?:php|=)?.*?(?:\?>|$)/s', static fn(array $m): string => str_repeat(' ', strlen($m[0])), $source) ?? $source;
        $pattern = '/<' . $tag . '\b([^>]*)>(.*?)<\/' . $tag . '>/is';
        if (preg_match_all($pattern, $masked, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
            return [];
        }
        $out = [];
        foreach ($matches as $match) {
            $out[] = [$match[1][0], substr($source, $match[2][1], strlen($match[2][0]))];
        }

        return $out;
    }

    /**
     * The inner source of every element of these tags carrying this class, nested or not.
     *
     * @return list<string>
     */
    private function elementsWithClass(string $source, string $tags, string $class): array
    {
        $masked = preg_replace_callback('/<\?(?:php|=)?.*?(?:\?>|$)/s', static fn(array $m): string => str_repeat(' ', strlen($m[0])), $source) ?? $source;
        $pattern = '/<(' . $tags . ')\b[^>]*\bclass\s*=\s*"[^"]*(?<![\w-])' . preg_quote($class, '/') . '(?![\w-])[^"]*"[^>]*>(.*?)<\/\1>/is';
        if (preg_match_all($pattern, $masked, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
            return [];
        }

        return array_map(static fn(array $match): string => substr($source, $match[2][1], strlen($match[2][0])), $matches);
    }

    private function isOption(string $attributes): bool
    {
        foreach (self::OPTION_CLASSES as $class) {
            if (preg_match('/\bclass\s*=\s*"[^"]*(?<![\w-])' . preg_quote($class, '/') . '(?![\w-])/', $attributes) === 1) {
                return true;
            }
        }

        return preg_match('/\brole\s*=\s*"(?:' . implode('|', self::OPTION_ROLES) . ')"/', $attributes) === 1;
    }

    private function isChip(string $attributes): bool
    {
        return preg_match('/\bclass\s*=\s*"[^"]*(?<![\w-])' . self::CHIP_CLASS . '(?![\w-])/', $attributes) === 1;
    }

    private function kindOf(string $attributes, string $default): string
    {
        if (preg_match('/\brole\s*=\s*"(tab|menuitem)"/', $attributes, $role) === 1) {
            return $role[1] === 'tab' ? 'tab' : 'menu-item';
        }

        return $default;
    }

    /** @return array{file: string, kind: string, text: string} */
    private function hit(string $file, string $kind, string $inner): array
    {
        return ['file' => $file, 'kind' => $kind, 'text' => $this->textOf($inner)];
    }

    /**
     * The words a person reads in an element's inner source.
     *
     * A PHP span that draws an icon or a spinner reads as nothing, a comment reads as
     * nothing, and any other span reads as one placeholder word. Tags are dropped and
     * entities are decoded.
     */
    private function textOf(string $inner): string
    {
        $text = preg_replace_callback(
            '/<\?(?:php|=)?(.*?)(?:\?>|$)/s',
            static function (array $span): string {
                $code = trim($span[1]);
                if ($code === '' || str_starts_with($code, '//') || str_starts_with($code, '/*')
                    || preg_match('/Icon|icon|Spinner|->html\(|classes\(\)|^(?:if|else|endif|foreach|endforeach)\b/', $code) === 1
                ) {
                    return ' ';
                }

                return ' ' . self::HOLE . ' ';
            },
            $inner,
        ) ?? $inner;
        $text = preg_replace('/<[^>]*>/', ' ', $text) ?? $text;
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * The first word after the first that takes a capital it does not own, or null.
     *
     * A word owns its capital when it is an abbreviation, holds an inner capital or a digit,
     * is a proper noun, is the placeholder, starts a sentence, or belongs to a known name.
     */
    private function capitalInsidePhrase(string $text): ?string
    {
        foreach ($this->knownNames() as $name) {
            $text = str_replace($name, self::HOLE, $text);
        }
        if (preg_match_all("/[\p{L}\p{N}][\p{L}\p{M}\p{N}]*(?:['’][\p{L}\p{M}\p{N}]+)*/u", $text, $words, PREG_OFFSET_CAPTURE) === false) {
            return null;
        }
        foreach ($words[0] as $index => [$word, $offset]) {
            if ($index === 0 || preg_match('/^\p{Lu}/u', $word) !== 1) {
                continue;
            }
            $before = rtrim(substr($text, 0, $offset));
            if ($word === self::HOLE || preg_match('/[.:!?(]$/', $before) === 1
                || preg_match('/\p{N}/u', $word) === 1 || preg_match('/\p{Lu}/u', mb_substr($word, 1)) === 1
                || mb_strlen($word) === 1 || in_array($word, self::PROPER_NOUNS, true)
            ) {
                continue;
            }

            return $word;
        }

        return null;
    }

    /** @return list<string> Names a sentence-case chip may carry, longest first. */
    private function knownNames(): array
    {
        if (self::$knownNameCache !== null) {
            return self::$knownNameCache;
        }
        $names = self::FEATURE_NAMES;
        foreach ((new TaskRegistry())->all() as $definition) {
            $names[] = $definition->getLabel();
        }
        foreach (SettingsDestination::cases() as $destination) {
            $names[] = $destination->label();
        }
        foreach (AppDestination::cases() as $destination) {
            $names[] = $destination->label();
        }
        foreach (ConnectionTypeCatalog::all() as $type) {
            $names[] = $type['label'];
        }
        $names = array_values(array_unique(array_filter($names, static fn(string $name): bool => str_contains($name, ' '))));
        usort($names, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        return self::$knownNameCache = $names;
    }

    /** @return array<string, string> relative path => source */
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
            foreach (['src/', 'web/'] as $marker) {
                $position = strpos($path, '/' . $marker);
                if ($position !== false) {
                    $relative = substr($path, $position + 1);
                    break;
                }
            }
            $out[$relative] = (string) file_get_contents($path);
        }
        ksort($out);

        return $out;
    }
}
