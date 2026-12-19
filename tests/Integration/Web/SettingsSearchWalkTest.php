<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\AppVersion;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\BootError;
use App\Kernel\Bootstrap;
use App\Web\About\ProjectCredits;
use App\Web\Help\HelpPages;
use App\Web\Http\Request;
use App\Web\Models\SettingsSearchEntry;
use App\Web\PlexProvider\PlexProviderGate;
use App\Web\PlexProvider\PlexProviderKeyFile;
use App\Web\Presenters\SettingsValueSummary;
use App\Web\Services\SettingsSearchIndex;
use App\Web\Services\SettingsSearchScope;
use App\Web\Services\SettingsValueLabels;
use App\Web\WebKernel;
use Dom\Element;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once __DIR__ . '/../../../tools/build-help-core.php';

/**
 * Every settings page as the real kernel renders it, walked for what a reader sees, and each
 * thing it finds looked up in the settings search.
 *
 * A section, a labeled row, and an action button outside a row each have to be an entry on
 * that page, under that label, in that section, and the entry's key has to name something on
 * the rendered page, which is what the arrival highlight looks for. The parts a page loads
 * after it opens are fetched and put in place first, because a reader sees them too.
 *
 * Show Advanced only hides markup with a style, so the walk sees every advanced row with it
 * off. The Tabularr Metadata Provider is on, because its Address row and buttons render only then.
 * The help pages are built from site/ for each run, because every package ships them and a
 * page draws a Learn More link only for a topic some built page claims.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SettingsSearchWalkTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Buttons that act on one record or repeat the page's own chrome, which nobody searches
     * for by name: each page's Save and Reset, a list's Refresh, and a record's Edit.
     */
    private const array BUTTONS_NOT_SEARCHED = [
        'Save', 'Reset Defaults', 'Refresh', 'Dismiss', 'Edit', 'Edit…', 'Add', 'Use Metadata Priority',
        'Open Viewer', 'Scanning Settings', 'All tags',
    ];

    /**
     * Entries whose row the page draws only in a state this walk does not set up, while their
     * section is on the page in every state. The search keeps them, because the section they
     * open says what brings the row.
     */
    private const array ROWS_THEIR_SECTION_STANDS_IN_FOR = [
        // Drawn once a password is set, which a fresh install has not.
        'security.current_password',
        // Drawn on the General page once an update feed is configured.
        'updates.channel',
    ];

    /**
     * What the search leaves out on this walk's install, which runs no Desktop Server, has
     * script tasks off, has no work folder and no leave for a task outside the libraries, and has
     * no file set aside.
     * Each is a page and the key of an entry the page does not draw there.
     */
    private const array NOT_OFFERED_HERE = [
        ['libraries', 'work-folders'],
        ['security', 'server.listen'],
        ['backups', 'set-aside'],
        ['script-tasks', 'script-tasks'],
        ['script-tasks', 'script_tasks.check_again'],
        ['script-tasks', 'script_tasks.new_key'],
    ];

    /** A Learn More link or a help button, each of which opens a help page in the help panel. */
    private const string HELP_LINK = '[data-action="help.open"]';

    /** Elements whose content no reader sees until a dialog or a menu opens over the page. */
    private const string CLOSED = 'dialog, template, .modal, [role="dialog"], [popover], .events-table, table, ul, ol';

    private string $root;

    private ?Bootstrap $bootstrap = null;

    private string $savePathBefore = '';

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('settings-search-walk');
        foreach (['log', 'db'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        $savePath = ini_get('session.save_path');
        $this->savePathBefore = $savePath === false ? '' : $savePath;
        ini_set('session.save_path', '');
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
    }

    protected function tearDown(): void
    {
        // The container holds the databases open, and the folder they are in is removed next.
        $this->bootstrap = null;
        gc_collect_cycles();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        BootError::setStderrSink(null);
        ini_set('session.save_path', $this->savePathBefore);
        putenv(BackgroundSupervisor::DISABLED_ENV);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    public function testEverythingASettingsPageShowsIsFoundWhereItIs(): void
    {
        $kernel = $this->boot();
        $index = new SettingsSearchIndex(dirname(__DIR__, 3) . '/src/Web/Views');
        $credits = array_map(
            static fn($credit): string => $credit->name,
            [...ProjectCredits::thanks(), ...ProjectCredits::inspiredBy()],
        );

        $scope = $this->scope($kernel);
        $missing = [];
        $leftOut = [];
        $walked = 0;
        $helpLinks = 0;
        foreach (SettingsSearchIndex::pages() as $page) {
            $slug = $page->value;
            $document = $this->render($kernel, $slug);
            $entries = array_values(array_filter(
                $index->entries(),
                static fn(SettingsSearchEntry $entry): bool => $entry->page === $slug,
            ));

            // A help link opens a help page, which the help panel's own search finds, so the
            // settings search has no entry for one. The walk counts them to show it saw some.
            $helpLinks += count($document->querySelectorAll('.settings-page ' . self::HELP_LINK));

            foreach (self::seen($document) as [$kind, $section, $label]) {
                // The credits are thanks rather than settings, and the app's own license row is
                // named after the app, which the Licenses section above it answers for.
                if ($slug === 'about' && $kind === 'row' && in_array($label, [...$credits, AppVersion::NAME], true)) {
                    continue;
                }
                if ($slug === 'tools' && $section === 'external-tools' && $kind === 'row') {
                    continue;
                }
                $walked++;
                $found = array_values(array_filter(
                    $entries,
                    static fn(SettingsSearchEntry $entry): bool => $entry->label === $label && $entry->section === $section,
                ));
                if ($found === []) {
                    $missing[] = sprintf('%s | %s | #%s | %s: not indexed there', $slug, $kind, $section, $label);
                    continue;
                }
                if (!self::reaches($document, $found[0]->key)) {
                    $missing[] = sprintf('%s | %s | #%s | %s: indexed as %s, which nothing on the page carries', $slug, $kind, $section, $label, $found[0]->key);
                }
            }

            // And the other way: no entry the search offers here sends a reader to a section
            // the page does not draw, or names something the page does not carry.
            foreach ($entries as $entry) {
                if (!$scope->draws($entry)) {
                    $leftOut[] = [$slug, $entry->key];
                    if (self::reaches($document, $entry->key)) {
                        $missing[] = sprintf('%s | %s: left out of the search, and the page carries it', $slug, $entry->key);
                    }
                    continue;
                }
                $section = $entry->section === '' ? null : $document->getElementById($entry->section);
                if ($entry->section !== '' && ($section === null || !$section->matches('.settings-page .settings-section'))) {
                    $missing[] = sprintf('%s | %s: indexed in #%s, which the page does not draw', $slug, $entry->key, $entry->section);
                } elseif (!in_array($entry->key, self::ROWS_THEIR_SECTION_STANDS_IN_FOR, true) && !self::reaches($document, $entry->key)) {
                    $missing[] = sprintf('%s | %s: indexed, and nothing on the page carries it', $slug, $entry->key);
                }
            }
        }

        sort($leftOut);
        $expected = self::NOT_OFFERED_HERE;
        sort($expected);
        self::assertSame($expected, $leftOut, 'The search leaves out other entries than the ones this install does not draw.');
        self::assertGreaterThan(300, $walked, 'The walk found too little to be reading the pages.');
        self::assertGreaterThan(0, $helpLinks, 'No page drew a help link, so the walk is not reading pages with the help pages built.');
        self::assertSame([], $missing, "A reader sees these and the settings search cannot open them:\n" . implode("\n", $missing));
    }

    /** A result opens a page, so one that names what the page does not draw leads nowhere. */
    /**
     * Every value a choice on a settings page offers reads in the search as the label the page
     * shows for it, so the search never shows a stored value such as `beside`. A list reads as
     * the labels of its values.
     */
    public function testEachChoiceReadsInTheSearchAsItsPageShowsIt(): void
    {
        $kernel = $this->boot();
        $index = new SettingsSearchIndex(dirname(__DIR__, 3) . '/src/Web/Views');
        $valueLabels = $this->bootstrap?->getContainer()->get(SettingsValueLabels::class);
        self::assertInstanceOf(SettingsValueLabels::class, $valueLabels);
        $wrong = [];
        $checked = 0;
        foreach (SettingsSearchIndex::pages() as $page) {
            $document = $this->render($kernel, $page->value);
            foreach ($index->entries() as $entry) {
                if ($entry->page !== $page->value || !$entry->isStored()) {
                    continue;
                }
                $labels = $valueLabels->of($entry->key) + $entry->options;
                foreach (self::choicesOf($document, $entry->key) as $value => $label) {
                    $checked++;
                    $shown = SettingsValueSummary::of($entry->key, (string) $value, $entry->unit, $labels);
                    if ($shown !== SettingsValueSummary::clip($label)) {
                        $wrong[] = sprintf('%s | %s = %s: the search shows "%s", the page "%s"', $page->value, $entry->key, $value, $shown, $label);
                    }
                }
                foreach (self::listsOf($document, $entry->key) as [$value, $listed]) {
                    $checked++;
                    $shown = SettingsValueSummary::of($entry->key, (string) $value, $entry->unit, $labels);
                    if ($shown !== SettingsValueSummary::clip(implode(', ', $listed))) {
                        $wrong[] = sprintf('%s | %s = %s: the search shows "%s", the page "%s"', $page->value, $entry->key, $value, $shown, implode(', ', $listed));
                    }
                }
            }
        }

        self::assertGreaterThan(150, $checked, 'The walk found too few choices to be reading the pages.');
        self::assertSame([], $wrong, "The search shows these values otherwise than their page:\n" . implode("\n", $wrong));
    }

    /**
     * Each value a single choice for `$key` offers on the page, with the label the page shows
     * for it: a combobox's options, a list box's options, and a radio's label.
     *
     * @return array<string, string>
     */
    private static function choicesOf(HTMLDocument $document, string $key): array
    {
        $choices = [];
        foreach ($document->querySelectorAll('.settings-page [data-combo]') as $combo) {
            $spec = json_decode((string) $combo->getAttribute('data-combo'), true);
            // A row that posts its key under another name, as Settings, Security does, names the key on the row.
            $named = is_array($spec) && (($spec['name'] ?? null) === $key || $combo->closest('[data-setting-key]')?->getAttribute('data-setting-key') === $key);
            if (!is_array($spec) || !$named || ($spec['multiSelect'] ?? false) === true) {
                continue;
            }
            foreach (is_array($spec['options'] ?? null) ? $spec['options'] : [] as $option) {
                if (is_array($option) && isset($option['value'], $option['label']) && is_scalar($option['value']) && is_string($option['label'])) {
                    $choices[(string) $option['value']] = $option['label'];
                }
            }
        }
        foreach ($document->querySelectorAll('.settings-page select') as $select) {
            if ($select->getAttribute('name') !== $key) {
                continue;
            }
            foreach ($select->querySelectorAll('option') as $option) {
                $choices[(string) $option->getAttribute('value')] = self::text($option);
            }
        }
        foreach ($document->querySelectorAll('.settings-page input[type="radio"]') as $radio) {
            if ($radio->getAttribute('name') !== $key) {
                continue;
            }
            $id = (string) $radio->getAttribute('id');
            $label = $id !== '' ? $document->querySelector('label[for="' . $id . '"]') : null;
            $label ??= $radio->closest('label');
            $title = $label?->querySelector('.choice-card__title, .option-card__title');
            $text = $title !== null ? self::text($title) : ($label !== null ? self::text($label) : '');
            if ($text !== '') {
                $choices[(string) $radio->getAttribute('value')] = $text;
            }
        }

        return $choices;
    }

    /**
     * Each list a combobox for `$key` holds on the page, as its stored value and the labels of
     * its values in order.
     *
     * @return list<array{0: string, 1: list<string>}>
     */
    private static function listsOf(HTMLDocument $document, string $key): array
    {
        $lists = [];
        foreach ($document->querySelectorAll('.settings-page [data-combo]') as $combo) {
            $spec = json_decode((string) $combo->getAttribute('data-combo'), true);
            if (!is_array($spec) || ($spec['name'] ?? null) !== $key || ($spec['multiSelect'] ?? false) !== true) {
                continue;
            }
            $labels = [];
            foreach (is_array($spec['options'] ?? null) ? $spec['options'] : [] as $option) {
                if (is_array($option) && isset($option['value'], $option['label']) && is_scalar($option['value']) && is_string($option['label'])) {
                    $labels[(string) $option['value']] = $option['label'];
                }
            }
            $value = is_string($spec['value'] ?? null) ? $spec['value'] : '';
            $values = array_values(array_filter(array_map('trim', explode(',', $value)), static fn(string $part): bool => $part !== ''));
            $lists[] = [$value, array_map(static fn(string $part): string => $labels[$part] ?? $part, $values)];
            // Every option alone is a list of one, which reads as its label.
            foreach ($labels as $one => $label) {
                $lists[] = [(string) $one, [$label]];
            }
        }

        return $lists;
    }

    public function testTheSearchOffersNothingThisInstallDoesNotDraw(): void
    {
        $kernel = $this->boot();

        self::assertStringNotContainsString('data-setting-key="work-folders"', $this->search($kernel, 'work folders'));
        self::assertStringNotContainsString('data-setting-key="server.listen"', $this->search($kernel, 'reachable from'));
        $scriptTasks = $this->search($kernel, 'script tasks');
        self::assertStringNotContainsString('data-setting-key="script-tasks"', $scriptTasks);
        self::assertStringContainsString('data-setting-key="turn-on"', $scriptTasks);
        self::assertStringNotContainsString('data-setting-key="script_tasks.new_key"', $this->search($kernel, 'new task key'));
    }

    /** The same entries are offered where the page draws them. */
    /** The search answers a stored choice with the label its page shows, as a person reads it. */
    public function testTheSearchShowsAChoiceByItsLabel(): void
    {
        $kernel = $this->boot();

        self::assertStringContainsString('Beside the File', $this->search($kernel, 'working file location'));
        self::assertStringNotContainsString('>beside<', $this->search($kernel, 'working file location'));
        self::assertStringContainsString('Folder, Type, Extension', $this->search($kernel, 'folder files columns'));
        self::assertStringContainsString('Read Only', $this->search($kernel, 'library access'));
    }

    public function testTheSearchOffersWhatAnotherInstallDraws(): void
    {
        $kernel = $this->boot(['tasks_outside_libraries' => true, 'script_tasks_enabled' => true]);

        self::assertStringContainsString('data-setting-key="work-folders"', $this->search($kernel, 'work folders'));
        self::assertTrue(self::reaches($this->render($kernel, 'libraries'), 'work-folders'));
        $scriptTasks = $this->search($kernel, 'script tasks');
        self::assertStringContainsString('data-setting-key="script-tasks"', $scriptTasks);
        self::assertStringNotContainsString('data-setting-key="turn-on"', $scriptTasks);
        self::assertStringContainsString('data-setting-key="script_tasks.new_key"', $this->search($kernel, 'new task key'));
        $page = $this->render($kernel, 'script-tasks');
        foreach (['script-tasks', 'script_tasks.new_key', 'script_tasks.check_again'] as $key) {
            self::assertTrue(self::reaches($page, $key), $key);
        }
        self::assertFalse(self::reaches($page, 'turn-on'));
    }

    /**
     * What a reader sees on one page that the search has to find: each section by its title,
     * each row by its label, and each action button outside a row by its text.
     *
     * @return list<array{0: string, 1: string, 2: string}> kind, section id, text
     */
    private static function seen(HTMLDocument $document): array
    {
        $page = $document->querySelector('.settings-page');
        self::assertNotNull($page);

        $seen = [];
        foreach ($page->querySelectorAll('section.settings-section') as $section) {
            $heading = $section->querySelector('.settings-section-head h2');
            if (self::closed($section) || $heading === null || $section->id === '') {
                continue;
            }
            $seen[] = ['section', $section->id, self::ownText($heading)];
        }
        foreach ($page->querySelectorAll('.settings-row') as $row) {
            $label = self::rowLabel($row);
            if ($label === '' || self::closed($row)) {
                continue;
            }
            $seen[] = ['row', self::sectionOf($row), $label];
        }
        foreach ($page->querySelectorAll('button, a.btn') as $button) {
            $text = self::text($button);
            // A drag handle and a page number have no word in them, and nobody types one.
            if (preg_match('/\p{L}/u', $text) !== 1 || in_array($text, self::BUTTONS_NOT_SEARCHED, true) || self::closed($button)
                || $button->closest('.settings-row') !== null || $button->matches(self::HELP_LINK)) {
                continue;
            }
            $seen[] = ['button', self::sectionOf($button), $text];
        }

        return $seen;
    }

    /** Whether the arrival highlight finds `$key` on the page, as `app/settings-search` looks for it. */
    private static function reaches(HTMLDocument $document, string $key): bool
    {
        foreach ($document->querySelectorAll('.settings-page [data-setting-key]') as $element) {
            if (in_array($key, preg_split('/\s+/', (string) $element->getAttribute('data-setting-key')) ?: [], true)) {
                return true;
            }
        }
        foreach ($document->querySelectorAll('.settings-page [name]') as $control) {
            if ($control->getAttribute('name') === $key) {
                return true;
            }
        }
        // A combobox and the other built controls are described in an attribute, and the
        // script that builds them gives the control this name before the highlight looks.
        $described = '"name":' . json_encode($key);
        foreach ($document->querySelectorAll('.settings-page *') as $element) {
            foreach ($element->attributes as $attribute) {
                if (str_contains(str_replace(' ', '', $attribute->value), $described)) {
                    return true;
                }
            }
        }
        $section = $document->getElementById($key);

        return $section !== null && $section->matches('.settings-page .settings-section');
    }

    private static function rowLabel(Element $row): string
    {
        foreach ($row->children as $child) {
            if ($child->classList->contains('settings-row-key')) {
                foreach ($child->children as $strong) {
                    if ($strong->localName === 'strong') {
                        return self::ownText($strong);
                    }
                }
            }
        }

        return '';
    }

    private static function sectionOf(Element $element): string
    {
        $section = $element->closest('section.settings-section');

        return $section === null ? '' : $section->id;
    }

    private static function closed(Element $element): bool
    {
        return $element->closest(self::CLOSED) !== null;
    }

    /** An element's text without the badges after it, which are tags rather than its name. */
    private static function ownText(Element $element): string
    {
        $clone = $element->cloneNode(true);
        self::assertInstanceOf(Element::class, $clone);
        foreach ($clone->querySelectorAll('.badge, .settings-in-browser, .settings-in-desktop') as $tag) {
            $tag->remove();
        }

        return self::text($clone);
    }

    private static function text(Element $element): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $element->textContent));
    }

    /** One settings page as the kernel answers it, with what it loads on opening put in place. */
    private function render(WebKernel $kernel, string $slug): HTMLDocument
    {
        $response = $kernel->handle(new Request('GET', '/settings/' . $slug, [], ['Accept' => 'text/html']));
        self::assertSame(200, $response->getStatusCode(), '/settings/' . $slug);
        $document = HTMLDocument::createFromString($response->getBody(), LIBXML_NOERROR);

        for ($depth = 0; $depth < 3; $depth++) {
            $loads = [];
            foreach ($document->querySelectorAll('.settings-page [hx-get]') as $element) {
                if (preg_match('/\b(load|revealed|intersect)\b/', (string) $element->getAttribute('hx-trigger')) === 1) {
                    $loads[] = $element;
                }
            }
            if ($loads === []) {
                break;
            }
            foreach ($loads as $element) {
                $url = (string) $element->getAttribute('hx-get');
                $element->removeAttribute('hx-get');
                $parts = explode('?', $url, 2);
                parse_str($parts[1] ?? '', $parsed);
                $query = [];
                foreach ($parsed as $name => $value) {
                    $query[(string) $name] = $value;
                }
                $answer = $kernel->handle(new Request('GET', $parts[0], $query, ['HX-Request' => 'true', 'Accept' => 'text/html']));
                if ($answer->getStatusCode() !== 200) {
                    continue;
                }
                if (str_starts_with((string) $element->getAttribute('hx-swap'), 'outerHTML')) {
                    $element->outerHTML = $answer->getBody();
                } else {
                    $element->innerHTML = $answer->getBody();
                }
            }
        }

        return $document;
    }

    /** The result list the settings search answers `$query` with. */
    private function search(WebKernel $kernel, string $query): string
    {
        $response = $kernel->handle(new Request('GET', '/settings/search', ['q' => $query], ['HX-Request' => 'true', 'Accept' => 'text/html']));
        self::assertSame(200, $response->getStatusCode());

        return $response->getBody();
    }

    private function scope(WebKernel $kernel): SettingsSearchScope
    {
        $scope = $this->bootstrap?->getContainer()->get(SettingsSearchScope::class);
        self::assertInstanceOf(SettingsSearchScope::class, $scope);

        return $scope;
    }

    /** @param array<string, mixed> $settings Values of `global_config` this install sets. */
    private function boot(array $settings = []): WebKernel
    {
        $template = (new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template');
        self::assertTrue($template->isSuccess());
        $config = $template->getValue();
        $global = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
        $global['log_dir'] = $this->root . '/log';
        $global['db_dir'] = $this->root . '/db';
        $global[PlexProviderGate::SETTING] = true;
        $global = [...$global, ...$settings];
        $config['global_config'] = $global;
        $config['libraries'] = [];
        $config['connections'] = [];
        file_put_contents($this->root . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));

        $keyFile = new PlexProviderKeyFile($this->root . '/runtime/' . PlexProviderKeyFile::FILE_NAME, new PrivateDataFile());
        self::assertTrue($keyFile->readOrMake()->isSuccess());

        $help = $this->root . '/help';
        self::assertSame([], \HelpBuild::build(dirname(__DIR__, 3) . '/site', $help)['problems']);

        $bootstrap = new Bootstrap();
        $this->bootstrap = $bootstrap;
        $kernel = new WebKernel($bootstrap);
        $bootstrap->initialize(['silent' => true, 'formatting' => false]);
        $pages = new HelpPages($help);
        self::assertNotSame([], $pages->topics()->all());
        $bootstrap->getContainer()->set(HelpPages::class, $pages);
        $kernel->warmRuntimeBootstrap();

        return $kernel;
    }
}
