<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Utils\SettingsPath;
use App\Web\Config\SettingsDestination;
use App\Web\Config\SettingsPage;
use App\Web\Models\SettingsSearchEntry;
use App\Web\Services\SettingsSearchIndex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The global settings search index: what it reads out of the settings views, and how it
 * ranks a query against it.
 *
 * Half of this runs against the real views, because the value of the index is that it
 * agrees with the pages, and a fixture cannot say whether it does. That half is the gate on
 * coverage: a registered key that gains a settings row and does not reach the index fails
 * here, with the key named. The other half runs against a fixture, because the parsing
 * rules are rules rather than facts about today's pages, and pinning them to the live text
 * would make every reworded label a failing test.
 */
#[ReadsFolders('src/Web/Views')]
final class SettingsSearchIndexTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';

    /**
     * Registered keys with no settings row, so nothing for the index to find.
     *
     * Each is config.json deployment config a developer edits, or state the app writes about
     * itself. None of them is offered anywhere in the settings pages, so a reader searching
     * for one would be sent to a page that does not have it. The Developer page lists every
     * registry key over the raw store and remains where these are read and edited.
     *
     * A key leaving this list is a key that gained a row, and
     * {@see self::testEveryRegisteredKeyIsIndexedOrDeclaredToHaveNoRow} is what makes
     * indexing it a step nobody can skip.
     *
     * @var list<string>
     */
    private const array KEYS_WITH_NO_ROW = [
        // Written by Clean Up Tabularr Data once, read to skip the adoption pass.
        'trash.event_copies_adopted',
        // Written by the web bootstrap, read to detect an upgrade.
        'app.last_seen_version',
        // Edited in config.json alone. Settings → Script Tasks says how, and has no setting row.
        'script_tasks_enabled',
        // Edited in config.json alone. The Custom Executable Paths section says so.
        'tools.trusted_folders',
        // config.json deployment config, edited on the Developer page alone.
        'development_mode',
        // Edited in config.json alone, and it counts only while development_mode is on too.
        'skip_update_backup',
        // Edited in config.json alone, and it counts only while development_mode is on too.
        'development.tmdb_base_url',
        'main_log_filename',
        'tdarr_cache_ttl',
        'updates.feed_url',
        // The rest of the web server's shape, which the installer and the service unit own.
        'server.max_execution_time',
        'server.memory_limit_mb',
        'server.port',
        'server.worker_mode',
        'server.worker_watch',
        // The Show Advanced switch's own state, which is the settings UI rather than a
        // setting somebody looks for.
        'ui.show_advanced_settings',
        // The top search's entity types, chosen in that dropdown and saved by it.
        'ui.top_search_types',
        // The mode the bulk-rename dialog opens on, written by that dialog on Apply.
        'ui.bulk_rename_last_mode',
        // Rename sidecars in the bulk-rename dialog, written by that dialog on Apply.
        'ui.bulk_rename_sidecars',
        // The Bulk select visibility toggle belongs to the Edit Tracks dialog.
        'ui.edit_tracks_selector_shown',
        // The help panel's pin, which belongs to the panel's header.
        'ui.help_panel_pinned',
    ];

    /** The raw registry page searches its own table rather than the curated index. */
    private const string PAGE_WITHOUT_AN_ICON = 'developer';

    public function testEverySettingsViewHasAPageIconExceptDeveloper(): void
    {
        $slugs = [];
        foreach (glob(self::VIEWS_DIR . '/pages/settings/*.php') ?: [] as $file) {
            $slugs[] = basename($file, '.php');
        }
        sort($slugs);

        $indexed = array_map(static fn(SettingsDestination $page): string => $page->value, SettingsSearchIndex::pages());
        sort($indexed);

        self::assertSame(
            array_values(array_diff($slugs, [self::PAGE_WITHOUT_AN_ICON])),
            $indexed,
            'Every curated settings view has a catalog icon and belongs to SettingsSearchIndex::pages().',
        );
    }

    public function testIndexedIconsComeFromTheDestinationCatalog(): void
    {
        $entries = $this->liveIndex()->entries();
        self::assertNotSame([], $entries);
        foreach ($entries as $entry) {
            self::assertSame(SettingsDestination::from($entry->page)->icon()->classes(), $entry->pageIcon);
        }
    }

    /** A refused value is named by the label its field shows, so every bounded number a page saves has one. */
    public function testEveryBoundedNumberAPageSavesHasALabel(): void
    {
        $index = $this->liveIndex();
        $checked = 0;
        foreach (SettingsPage::cases() as $page) {
            foreach ($page->keys() as $key) {
                if ((SettingsRegistry::definitions()[$key]['type'] ?? '') !== 'int') {
                    continue;
                }
                $checked++;
                self::assertNotSame($key, $index->labelOf($key), $key . ' has no label.');
            }
        }
        self::assertGreaterThan(10, $checked);
    }

    /**
     * A key is a registered setting, a section that is an entry of its own, or a dotted name a
     * row, a section, or a button declares for something that stores nothing. A declared name
     * is on one page alone, so a link to it cannot land on the wrong one.
     */
    public function testEveryIndexedKeyIsASettingASectionOrADeclaredName(): void
    {
        $declared = [];
        foreach ($this->liveIndex()->entries() as $entry) {
            if ($entry->isStored() || $entry->key === $entry->section) {
                continue;
            }
            self::assertMatchesRegularExpression(
                '/^[a-z0-9_-]+(\.[a-z0-9_-]+)+$/',
                $entry->key,
                sprintf('The index read "%s" off the %s page, which is no setting, no section, and no dotted name.', $entry->key, $entry->page),
            );
            self::assertArrayNotHasKey($entry->key, $declared, $entry->key . ' is declared on two pages.');
            $declared[$entry->key] = true;
        }
        self::assertGreaterThan(60, count($declared));
    }

    /** Each section is found by its title, ahead of the rows it holds. */
    public function testASectionIsFoundByItsTitle(): void
    {
        $hits = $this->liveIndex()->search('extension groups');

        self::assertNotSame([], $hits);
        self::assertSame('extension-groups', $hits[0]->key);
        self::assertSame('/settings/scanning?setting=extension-groups#extension-groups', $hits[0]->targetUrl());
    }

    /** @return array<string, array{string, string, string}> */
    public static function actionsAndUnstoredRows(): array
    {
        return [
            'add to plex' => ['add to plex', 'plex_provider.add', '/settings/metadata?setting=plex_provider.add#plex-provider'],
            'replace address' => ['replace address', 'plex_provider.replace', '/settings/metadata?setting=plex_provider.replace#plex-provider'],
            'create backup' => ['create backup', 'backups.create', '/settings/backups?setting=backups.create#history'],
            'restore latest' => ['restore latest', 'backups.restore_latest', '/settings/backups?setting=backups.restore_latest#history'],
            'optimize databases' => ['optimize databases', 'database.optimize', '/settings/database?setting=database.optimize#maintenance'],
            'add connection' => ['add connection', 'connections.add', '/settings/connections?setting=connections.add'],
            'new task key' => ['new task key', 'script_tasks.new_key', '/settings/script-tasks?setting=script_tasks.new_key#script-tasks'],
            'check again' => ['check again', 'script_tasks.check_again', '/settings/script-tasks?setting=script_tasks.check_again#script-tasks'],
            'a shortcut' => ['parent folder', 'keyboard.table.parent', '/settings/keyboard?setting=keyboard.table.parent#table'],
            'auto tagging' => ['auto tagging', 'tags.view.rules', '/settings/tags?setting=tags.view.rules'],
            'auto tag' => ['auto tag', 'tags.view.rules', '/settings/tags?setting=tags.view.rules'],
            'automatic tags' => ['automatic tags', 'tags.view.rules', '/settings/tags?setting=tags.view.rules'],
            'sonarr auto tagging' => ['sonarr auto tagging', 'tags.view.rules', '/settings/tags?setting=tags.view.rules'],
            'starter rules' => ['starter rules', 'tags.view.rules', '/settings/tags?setting=tags.view.rules'],
            'tag sets' => ['tag sets', 'tags.view.sets', '/settings/tags?setting=tags.view.sets'],
            'share tags' => ['share tags', 'tags.view.sets', '/settings/tags?setting=tags.view.sets'],
            'export tag set' => ['export tag set', 'tags.view.sets', '/settings/tags?setting=tags.view.sets'],
        ];
    }

    /** A button and a row that store nothing are found by what they say, and open where they are. */
    #[DataProvider('actionsAndUnstoredRows')]
    public function testAnActionOrAnUnstoredRowIsFound(string $query, string $key, string $url): void
    {
        $hits = $this->liveIndex()->search($query);

        self::assertNotSame([], $hits);
        self::assertSame($key, $hits[0]->key);
        self::assertSame($url, $hits[0]->targetUrl());
        self::assertFalse($hits[0]->isStored());
    }

    /** Auto Tagging is found by the other words a person types for it, near the top. */
    public function testAutoTaggingIsAmongTheFirstHitsOfItsOtherNames(): void
    {
        foreach (['tag rules', 'tagging rules', 'rules for tags'] as $query) {
            $keys = array_map(static fn(SettingsSearchEntry $hit): string => $hit->key, $this->liveIndex()->search($query, 3));

            self::assertContains('tags.view.rules', $keys, $query);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function appWideAppearanceQueries(): array
    {
        return [
            'tag chips' => ['Tag chips', 'ui.title_tag_style'],
            'scrollbars' => ['Slim scrollbars', 'ui.thin_scrollbars'],
        ];
    }

    /** Search links both app-wide appearance controls to General's Appearance section. */
    #[DataProvider('appWideAppearanceQueries')]
    public function testAppWideAppearanceSearchTargetsGeneral(string $query, string $key): void
    {
        $hits = array_values(array_filter(
            $this->liveIndex()->search($query),
            static fn(SettingsSearchEntry $entry): bool => $entry->key === $key,
        ));
        self::assertCount(1, $hits);
        self::assertSame('general', $hits[0]->page);
        self::assertSame('Appearance', $hits[0]->sectionTitle);
        self::assertSame('/settings/general?setting=' . $key . '#appearance', $hits[0]->targetUrl());
    }

    /** No view makes the button pattern give up, because a view it gives up on drops out of the index. */
    public function testEveryViewIsReadWithoutThePatternGivingUp(): void
    {
        $action = (new \ReflectionClassConstant(SettingsSearchIndex::class, 'ACTION'))->getValue();
        self::assertIsString($action);
        $files = glob(self::VIEWS_DIR . '/{pages/settings,partials/settings/*,partials}/*.php', GLOB_BRACE) ?: [];
        self::assertGreaterThan(200, count($files));
        foreach ($files as $file) {
            self::assertNotFalse(preg_match_all($action, (string) file_get_contents($file)), $file . ': ' . preg_last_error_msg());
        }
    }

    public function testEmptyTrashIsFoundByGlobalSettingsSearch(): void
    {
        $hits = $this->liveIndex()->search('empty trash');
        $keys = array_map(static fn(SettingsSearchEntry $entry): string => $entry->key, $hits);

        $position = array_search('trash.empty', $keys, true);
        self::assertNotFalse($position);
        self::assertSame(
            '/settings/trash?setting=trash.empty#trashed-files',
            $hits[$position]->targetUrl(),
        );
    }

    public function testEveryRegisteredKeyIsIndexedOrDeclaredToHaveNoRow(): void
    {
        $indexed = array_map(
            static fn(SettingsSearchEntry $entry): string => $entry->key,
            $this->liveIndex()->entries(),
        );

        $editableKeys = array_keys(array_filter(
            SettingsRegistry::definitions(),
            static fn(array $definition): bool => !($definition['internal'] ?? false),
        ));
        $missing = array_values(array_diff(
            $editableKeys,
            $indexed,
            self::KEYS_WITH_NO_ROW,
        ));
        self::assertSame(
            [],
            $missing,
            'Registered settings the global search cannot find. Give the row a literal `name="<key>"` or a '
            . '`data-setting-key`, or list the key in KEYS_WITH_NO_ROW with the reason it has no row: '
            . implode(', ', $missing),
        );

        $stale = array_values(array_intersect(self::KEYS_WITH_NO_ROW, $indexed));
        self::assertSame(
            [],
            $stale,
            'Keys listed as having no settings row that the index found one for: ' . implode(', ', $stale),
        );
    }

    /** Every key a page declares is indexed on that page, so a hit never sends the reader elsewhere. */
    public function testEveryKeyOfASettingsPageIsIndexedOnThatPage(): void
    {
        $pages = [];
        foreach ($this->liveIndex()->entries() as $entry) {
            $pages[$entry->key] = $entry->page;
        }

        foreach (SettingsPage::cases() as $page) {
            foreach ($page->keys() as $key) {
                self::assertSame(
                    $page->value,
                    $pages[$key] ?? null,
                    sprintf('"%s" is declared on the %s page, and the index puts it elsewhere.', $key, $page->value),
                );
            }
        }
    }

    /** An entry is only useful when it can be shown and opened, so every field it is drawn from is filled. */
    public function testEveryEntryNamesItsPageItsSectionAndItsLabel(): void
    {
        foreach ($this->liveIndex()->entries() as $entry) {
            $where = sprintf('%s (%s)', $entry->key, $entry->page);
            self::assertNotSame('', $entry->label, 'No label for ' . $where);
            self::assertNotSame('', $entry->pageTitle, 'No page title for ' . $where);
            self::assertNotSame('', $entry->pageIcon, 'No page icon for ' . $where);
            // An action in the page header is the one entry outside every section.
            self::assertSame($entry->section === '', $entry->sectionTitle === '', 'A section without a title for ' . $where);
            if ($entry->section === '') {
                self::assertFalse($entry->isStored(), 'No section for ' . $where);
            }
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function descriptionsThatOpenWithAnOption(): array
    {
        return [
            'library access' => [
                'library_read_only',
                'Read Only stops every task and action that creates, changes, moves, or deletes a file. Scanning, '
                . 'metadata, playback, tags, and rescans in media managers and media servers keep working.',
            ],
            'tasks outside libraries' => [
                'tasks_outside_libraries',
                'Allowed lets a task run on a folder outside every library, and that folder becomes a work folder. '
                . 'Drive roots, system folders, the trash, and Tabularr\'s own folders stay refused.',
            ],
        ];
    }

    /**
     * A word that a Settings row's dropdown says about its options in its open menu, which an
     * option list under the row's description said before, so the search still finds the row by
     * it. The last four rows hold the person's own presets or libraries, whose options carry no
     * description, so their words stay in the row's description.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function optionLineRows(): array
    {
        return [
            'time display' => ['general.date_format', '2:22 PM'],
            'long names' => ['library.long_names', 'Windows Path Limit'],
            'wrap' => ['tasks.version_tag.wrap', 'between two dots'],
            'default view mode' => ['ui.default_view_mode', 'folder hierarchy'],
            'folder row style' => ['ui.folder_row_style', 'quieter color'],
            'working file location' => ['temp_placement', 'renamed into place'],
            'preset descriptions in menus' => ['ui.preset_menu_descriptions', 'column, filter, and style builders'],
            'default style presets' => ['ui.default_style_presets', 'not hidden'],
            'default column preset' => ['ui.default_column_preset', 'built-in column set'],
            'default filter preset' => ['ui.default_filter_preset', 'across sessions'],
            'default library' => ['ui.default_library', 'last selection across sessions'],
        ];
    }

    /**
     * Words a Settings row showed before its name or its text changed, which a person may still
     * type, by the row's key. Each query is the old words themselves, because a hit answers every
     * word of the query.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function earlierWords(): array
    {
        return [
            'the section Metadata Enrichment' => ['enrichment', 'metadata enrichment'],
            'its Only These Extensions' => ['library.enrich.only_extensions', 'metadata enrichment'],
            'its Exclude Extensions' => ['library.exclude.no_enrich_extensions', 'metadata enrichment not enriched'],
            'its Exclude Path Patterns' => ['library.exclude.no_enrich_patterns', 'metadata enrichment not enriched'],
            'its Detailed MediaInfo' => ['scan.detailed_mediainfo', 'metadata enrichment'],
            'Parallel Enrichment' => ['scan.parallel_enrichment', 'parallel enrichment'],
            'Parallel Enrichment Processes' => ['scan.parallel_enrichment_processes', 'parallel enrichment processes'],
            'the side panel' => ['detail-panel', 'side panel'],
            'the style preset default None' => ['ui.default_style_presets', 'none starts with no styles applied'],
            'the filter preset default No Preset' => ['ui.default_filter_preset', 'no preset applies no filter preset'],
            'the library default All Libraries' => ['ui.default_library', 'all libraries shows the files of every library'],
            'the built-in column preset Default' => ['ui.default_column_preset', 'default is the built-in column set'],
            'a folder row style' => ['ui.folder_row_style', "folder's name and values"],
            'a file name past the limit' => ['library.long_names', 'file name longer than that'],
            'a preset description on hover' => ['ui.preset_menu_descriptions', 'hidden description appears when you hover'],
            'Finished Output from Default Run Options' => ['tasks.default_finished_output', 'default run options'],
            'Finished Output from the Tasks page' => ['tasks.default_finished_output', 'task settings'],
            'Finished Output by the name Install' => ['tasks.default_finished_output', 'install'],
            'a menu of task presets' => ['ui.preset_menu_descriptions', 'explain themselves such as the menus of task presets'],
        ];
    }

    #[DataProvider('earlierWords')]
    public function testTheSearchStillFindsARowByTheWordsItShowedBefore(string $key, string $query): void
    {
        $keys = array_map(
            static fn(SettingsSearchEntry $entry): string => $entry->key,
            (new SettingsSearchIndex(self::VIEWS_DIR))->search($query),
        );

        self::assertContains($key, $keys, sprintf('"%s" does not find %s.', $query, $key));
    }

    /**
     * Settings rows that draw option lines and post no registered key, so the index never
     * lists them. Title Bar is a radio the desktop shell saves on its own.
     */
    private const array UNINDEXED_OPTION_LINE_ROWS = [
        'settings/desktop/section-title-bar.php',
    ];

    /** The settings search finds a row by a word its menu says about an option. */
    #[DataProvider('optionLineRows')]
    public function testTheSearchFindsAWordFromAnOptionLine(string $key, string $query): void
    {
        $keys = array_map(
            static fn(SettingsSearchEntry $entry): string => $entry->key,
            $this->liveIndex()->search($query),
        );

        self::assertContains($key, $keys, sprintf('"%s" does not find %s.', $query, $key));
    }

    /**
     * A Settings dropdown that describes its options in its menu has its case above, so a new one
     * is tested too, and the only option lines left under a Settings row are those of a choice
     * that is no dropdown.
     */
    public function testEveryDescribedDropdownIsListed(): void
    {
        $calls = 0;
        $unindexed = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::VIEWS_DIR, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            // A description may carry attributes before its option lines, each value its own PHP tag.
            $count = (int) preg_match_all('/settings-row-desc"(?:[^\n]*?")?><\?= OptionLines::html\(/', $source);
            // A dropdown whose options carry literal descriptions, which the search reads.
            $count += (int) preg_match_all('/data-combo="<\?= SettingsDropdown::attribute\(\[(?:(?!\?>").)*?["\']description["\']\s*=>\s*\'/s', $source);
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(self::VIEWS_DIR) + 1));
            foreach (self::UNINDEXED_OPTION_LINE_ROWS as $row) {
                if (str_ends_with($relative, $row) && $count > 0) {
                    $unindexed[] = $row;
                    $count--;
                }
            }
            $calls += $count;
        }

        // The walk meets files in the disk's listing order, which only Windows sorts.
        $expected = self::UNINDEXED_OPTION_LINE_ROWS;
        sort($expected);
        sort($unindexed);
        self::assertSame($expected, $unindexed);
        // The four rows of presets and libraries draw neither.
        self::assertSame(count(self::optionLineRows()) - 4, $calls);
    }

    public function testADropdownReadsAsItsDescriptionThenEachOptionAndWhatItsMenuSaysOfIt(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Wrap</strong>
                    <span class="settings-row-desc">The token is set off this way.</span>
                </div>
                <div class="settings-row-value">
                    <div data-combo="<?= SettingsDropdown::attribute([
                        "name" => "tasks.version_tag.wrap",
                        "options" => [
                            ["value" => "brackets", "label" => "Brackets", "description" => 'Writes [' . AppVersion::INITIALS . 'v1].'],
                            ["value" => "auto", "label" => "Automatic", "description" => 'Picks ' . $picked . '.'],
                            ["value" => "dotted", "label" => "Dotted", "description" => 'Writes it between the name\'s dots.'],
                        ],
                    ]) ?>"></div>
                </div>
            </div>
            PHP);

        self::assertSame(
            'The token is set off this way. Brackets writes [' . AppVersion::INITIALS . "v1]. Dotted writes it between the name's dots.",
            $index->entries()[0]->description,
        );
    }

    public function testAnOptionLinesCallReadsAsItsLeadThenEachNameAndEffect(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Wrap</strong>
                    <span class="settings-row-desc"><?= OptionLines::html('The token is set off this way.', [
                        'Brackets' => 'writes [' . AppVersion::INITIALS . 'v1] (for ' . AppVersion::NAME . ').',
                        'Dotted' => 'writes it between the name\'s dots.',
                    ]) ?></span>
                </div>
                <div class="settings-row-value"><input name="tasks.version_tag.wrap"></div>
            </div>
            PHP);

        self::assertSame(
            'The token is set off this way. Brackets writes [' . AppVersion::INITIALS . 'v1] (for ' . AppVersion::NAME
            . "). Dotted writes it between the name's dots.",
            $index->entries()[0]->description,
        );
    }

    /** A list in a description reads as its lead, its items, and the sentence after it, so the search finds a word of any item. */
    public function testAListCallReadsAsItsLeadItsItemsAndWhatFollows(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Wrap</strong>
                    <span class="settings-row-desc"><?= OptionLines::listHtml('Needed to:', [
                        'change the password',
                        'turn sign-in off',
                    ], 'It is never stored.') ?><span class="option-lines__after">This acts at once.</span></span>
                </div>
                <div class="settings-row-value"><input name="tasks.version_tag.wrap"></div>
            </div>
            PHP);

        self::assertSame('Needed to: change the password, turn sign-in off. It is never stored. This acts at once.', $index->entries()[0]->description);
    }

    /** A call with a value the source cannot show reads as nothing, which the sentence check refuses. */
    public function testAnOptionLinesCallWithAVariableReadsAsNothing(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Wrap</strong>
                    <span class="settings-row-desc"><?= OptionLines::html('', ['Pull' => 'reads from ' . $name . '.']) ?></span>
                </div>
                <div class="settings-row-value"><input name="tasks.version_tag.wrap"></div>
            </div>
            PHP);

        self::assertSame('', $index->entries()[0]->description);
    }

    /** A description that opens with an option name reads past that option's closing tag. */
    #[DataProvider('descriptionsThatOpenWithAnOption')]
    public function testADescriptionThatOpensWithAnOptionIsReadWhole(string $key, string $description): void
    {
        $entries = array_values(array_filter(
            $this->liveIndex()->entries(),
            static fn(SettingsSearchEntry $entry): bool => $entry->key === $key,
        ));

        self::assertCount(1, $entries);
        self::assertSame($description, $entries[0]->description);
    }

    /**
     * Every description is written as sentences, so one that stops short of a full stop was
     * cut, and a stop with a space before it lost the echo in front of it.
     */
    public function testEveryDescriptionEndsItsLastSentence(): void
    {
        foreach ($this->liveIndex()->entries() as $entry) {
            // A button has no description of its own, and is found by its text.
            if ($entry->description === '') {
                continue;
            }
            self::assertMatchesRegularExpression(
                '/\w[.?!]$/u',
                $entry->description,
                sprintf('The description of %s (%s) stops mid-sentence.', $entry->key, $entry->page),
            );
        }
    }

    /** A hit opens the page at the section holding it, which has to be a section that page renders. */
    public function testEverySectionAnEntryNamesIsASectionItsPageRenders(): void
    {
        foreach ($this->liveIndex()->entries() as $entry) {
            if ($entry->section === '') {
                continue;
            }
            self::assertContains(
                $entry->section,
                self::sectionIdsOf($entry->page),
                sprintf('"%s" points at #%s, which the %s page does not render.', $entry->key, $entry->section, $entry->page),
            );
        }
    }

    public function testATargetUrlCarriesTheKeyAndTheSection(): void
    {
        $entry = new SettingsSearchEntry(
            key: 'path_nav.recent_paths_max',
            page: 'media-table',
            pageTitle: 'Media Table',
            pageIcon: 'fa-solid fa-table-list',
            section: 'folder-navigation',
            sectionTitle: 'Navigation',
            label: 'Recent Paths limit',
            description: '',
            unit: 'paths',
        );

        self::assertSame('/settings/media-table', $entry->pageUrl());
        self::assertSame(
            '/settings/media-table?setting=path_nav.recent_paths_max#folder-navigation',
            $entry->targetUrl(),
        );
    }

    public function testASettingWithNoSectionOpensTheTopOfItsPage(): void
    {
        $entry = new SettingsSearchEntry(
            key: 'general.theme',
            page: 'general',
            pageTitle: 'General',
            pageIcon: 'fa-solid fa-gear',
            section: '',
            sectionTitle: '',
            label: 'Theme',
            description: '',
            unit: '',
        );

        self::assertSame('/settings/general?setting=general.theme', $entry->targetUrl());
    }

    public function testItReadsTheKeyTheLabelTheSectionAndTheUnitOffARow(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <?php $shellSections = [
                'memory' => ['title' => 'Memory', 'icon' => 'fa-microchip', 'description' => 'What the process keeps.'],
            ]; ?>
            <section class="settings-section" id="memory">
                <div class="settings-row">
                    <div class="settings-row-key">
                        <strong>Idle timeout</strong>
                        <span class="settings-row-desc">How long the app waits.</span>
                    </div>
                    <div class="settings-row-value">
                        <input type="number" name="memory.auto_release_idle_minutes">
                        <?= \App\Web\Presenters\SettingsUnitChip::html('minutes') ?>
                    </div>
                </div>
            </section>
            PHP);

        $entries = self::rowsOf($index);
        self::assertCount(1, $entries);
        self::assertSame('memory.auto_release_idle_minutes', $entries[0]->key);
        self::assertSame('general', $entries[0]->page);
        self::assertSame('General', $entries[0]->pageTitle);
        self::assertSame('memory', $entries[0]->section);
        self::assertSame('Memory', $entries[0]->sectionTitle);
        self::assertSame('Idle timeout', $entries[0]->label);
        self::assertSame('How long the app waits.', $entries[0]->description);
        self::assertSame('minutes', $entries[0]->unit);
    }

    public function testItReadsAToggleAndACombobox(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <?php $shellSections = ['memory' => ['title' => 'Memory', 'icon' => 'fa-microchip', 'description' => '']]; ?>
            <section class="settings-section" id="memory">
                <div class="settings-row">
                    <div class="settings-row-key"><strong>Idle memory release</strong></div>
                    <div class="settings-row-value"><?= $toggle('memory.auto_release_enabled', true) ?></div>
                </div>
                <div class="settings-row">
                    <div class="settings-row-key"><strong>Theme</strong></div>
                    <div class="settings-row-value">
                        <div data-combo='<?= json_encode(["name" => "general.theme", "options" => []]) ?>'></div>
                    </div>
                </div>
            </section>
            PHP);

        self::assertSame(
            ['memory.auto_release_enabled', 'general.theme'],
            array_map(static fn(SettingsSearchEntry $entry): string => $entry->key, self::rowsOf($index)),
        );
    }

    public function testADescriptionKeepsItsTextPastAnInnerSpan(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Library Access</strong>
                    <span class="settings-row-desc"><span class="option-name">Read Only</span> stops every task that writes a file. <span
                                class="option-name">Read and Write</span> lets them run.</span>
                </div>
                <div class="settings-row-value"><input name="library_read_only"></div>
            </div>
            PHP);

        self::assertSame(
            'Read Only stops every task that writes a file. Read and Write lets them run.',
            $index->entries()[0]->description,
        );
        self::assertCount(1, $index->search('stops'));
    }

    public function testAMarkedNameKeepsItsTextInTheDescription(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">Media Table</h1>
            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Row Checkboxes</strong>
                    <span class="settings-row-desc">Turn on <?= OptionName::html('Quick Select Mode') ?> in the <?= OptionName::html('Table options') ?> menu, or open <?= OptionName::html(SettingsPath::Libraries->value) ?>, and <?= OptionName::html('Plex\'s Edit') ?> waits.</span>
                </div>
                <div class="settings-row-value"><input name="ui.table_row_checkboxes"></div>
            </div>
            PHP);

        self::assertSame(
            "Turn on Quick Select Mode in the Table options menu, or open Settings → Libraries, and Plex's Edit waits.",
            $index->entries()[0]->description,
        );
        self::assertCount(1, $index->search('quick select'));
    }

    /** One worker answers people on both kinds of computer, so neither may read the other's key. */
    public function testADescriptionNamesTheKeyOfTheComputerThatSearches(): void
    {
        $index = $this->liveIndex();
        $described = static function (string $userAgent) use ($index): string {
            $before = $_SERVER['HTTP_USER_AGENT'] ?? null;
            $_SERVER['HTTP_USER_AGENT'] = $userAgent;
            try {
                foreach ($index->entries() as $entry) {
                    if ($entry->key === 'ui.table_row_checkboxes') {
                        return $entry->description;
                    }
                }

                return '';
            } finally {
                unset($_SERVER['HTTP_USER_AGENT']);
                if ($before !== null) {
                    $_SERVER['HTTP_USER_AGENT'] = $before;
                }
            }
        };

        self::assertStringContainsString('by clicking with Ctrl or Shift held', $described('Mozilla/5.0 (Windows NT 10.0)'));
        self::assertStringContainsString('by clicking with Cmd or Shift held', $described('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)'));
        self::assertStringContainsString('by clicking with Ctrl or Shift held', $described('Mozilla/5.0 (X11; Linux x86_64)'));
    }

    public function testASectionDescriptionReadsItsMarkedNamesAsWords(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">Connections</h1>
            <?php $shellSections = [
                'connections' => ['title' => 'Connections', 'icon' => 'fa-plug', 'description' => 'You choose the paths on the ' . OptionName::html('Libraries') . ' page and see them on ' . OptionName::html(SettingsPath::Status->value) . '.'],
            ]; ?>
            <section class="settings-section" id="connections">
                <div class="settings-row">
                    <div class="settings-row-key"><strong>Idle timeout</strong></div>
                    <div class="settings-row-value"><input type="number" name="memory.auto_release_idle_minutes"></div>
                </div>
            </section>
            PHP);

        $sectionEntries = array_values(array_filter($index->entries(), static fn(SettingsSearchEntry $entry): bool => $entry->key === 'connections'));

        self::assertCount(1, $sectionEntries);
        self::assertSame('You choose the paths on the Libraries page and see them on ' . SettingsPath::Status->value . '.', $sectionEntries[0]->description);
    }

    public function testAppNameConstantsKeepTheirTextInSearchDescriptions(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Wrap</strong>
                    <span class="settings-row-desc"><span class="option-name">Brackets</span> writes [<?= ViewEscape::escape(AppVersion::INITIALS) ?>v1] for <?= ViewEscape::escape(AppVersion::NAME); ?>.</span>
                </div>
                <div class="settings-row-value"><input name="tasks.version_tag.wrap"></div>
            </div>
            PHP);

        self::assertSame(
            'Brackets writes [' . AppVersion::INITIALS . 'v1] for ' . AppVersion::NAME . '.',
            $index->entries()[0]->description,
        );
    }

    /**
     * A number a description takes from a SettingsRegistry constant reads as the number, because
     * the index can read a constant without executing the template, and the description would
     * otherwise say "about minutes after startup" on the website and in the settings search.
     */
    public function testASettingsRegistryConstantKeepsItsValueInTheDescription(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Catch Up</strong>
                    <span class="settings-row-desc">It runs about <?= SettingsRegistry::SCHEDULE_MISSED_CATCHUP_DELAY_MINUTES ?>&nbsp;minutes after startup, past <?= ViewEscape::escape(SettingsRegistry::BULK_DELETE_GUARD_SUM_MIN_FILES) ?> files.</span>
                </div>
                <div class="settings-row-value"><input name="general.theme"></div>
            </div>
            PHP);

        self::assertSame(
            'It runs about ' . SettingsRegistry::SCHEDULE_MISSED_CATCHUP_DELAY_MINUTES . ' minutes after startup, past '
                . SettingsRegistry::BULK_DELETE_GUARD_SUM_MIN_FILES . ' files.',
            $index->entries()[0]->description,
        );
    }

    /** The two real descriptions that take a number from a constant say the number. */
    public function testTheMissedScheduleDelayAndTheGuardsFileCountAreInTheirDescriptions(): void
    {
        $descriptions = [];
        foreach ((new SettingsSearchIndex(dirname(__DIR__, 4) . '/src/Web/Views'))->entries() as $entry) {
            $descriptions[$entry->key] ??= $entry->description;
        }

        self::assertStringContainsString(
            'about ' . intdiv(SettingsRegistry::SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS, 60) . ' minutes after startup',
            $descriptions['schedules.run_missed_on_startup'] ?? '',
        );
        self::assertStringContainsString(
            'more than ' . SettingsRegistry::BULK_DELETE_GUARD_SUM_MIN_FILES . ' files in all',
            $descriptions['library.bulk_delete_guard_percent'] ?? '',
        );
    }

    public function testATernaryEchoReadsAsItsFallbackAndAnyOtherEchoAsNothing(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Theme</strong>
                    <span class="settings-row-desc">Pulls from <?= ViewEscape::escape($name !== '' ? $name : 'the first \'usable\' connection') ?> as <?= ViewEscape::escape($sample) ?>.</span>
                </div>
                <div class="settings-row-value"><input name="general.theme"></div>
            </div>
            PHP);

        self::assertSame("Pulls from the first 'usable' connection as .", $index->entries()[0]->description);
    }

    public function testHelperReferencesKeepTheirNavigationTextInSearchDescriptions(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Theme</strong>
                    <span class="settings-row-desc">Reports appear on <?= AppLink::html(SettingsDestination::Status, setting: 'status.health', section: 'health') ?>.</span>
                </div>
                <div class="settings-row-value"><input name="general.theme"></div>
            </div>
            PHP);

        self::assertSame('Reports appear on Settings → Status.', $index->entries()[0]->description);
        self::assertCount(1, $index->search('Status'));
    }

    public function testHelperReferencesKeepMainPageAndActionLabelsWithoutExecutingPhp(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <div class="settings-row">
                <div class="settings-row-key">
                    <strong>Theme</strong>
                    <span class="settings-row-desc">Open <?= AppLink::html(AppDestination::Staged, query: $unavailable) ?> or <?= AppLink::html(SettingsDestination::Security, label: 'Add integration') ?>.</span>
                </div>
                <div class="settings-row-value"><input name="general.theme"></div>
            </div>
            PHP);

        self::assertSame('Open Staged Files or Add integration.', $index->entries()[0]->description);
    }

    /** A row that draws its switch through the presenter directly is found by the same key. */
    public function testItReadsASwitchTheRowDrawsThroughThePresenter(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">Media Table</h1>
            <?php $shellSections = ['file-operations' => ['title' => 'File Operations', 'icon' => 'fa-file', 'description' => '']]; ?>
            <section class="settings-section" id="file-operations">
                <div class="settings-row">
                    <div class="settings-row-key"><strong>Check files on disk</strong></div>
                    <div class="settings-row-value"><?= ToggleSwitch::setting('ui.check_file', true, ['data-action-change' => 'settings.check-file']) ?></div>
                </div>
            </section>
            PHP);

        self::assertSame(
            ['ui.check_file'],
            array_map(static fn(SettingsSearchEntry $entry): string => $entry->key, self::rowsOf($index)),
        );
    }

    /** A row whose control posts something else says which setting it is, and that wins. */
    public function testADeclaredKeyBeatsTheNameTheRowPosts(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <?php $shellSections = ['memory' => ['title' => 'Memory', 'icon' => 'fa-microchip', 'description' => '']]; ?>
            <section class="settings-section" id="memory">
                <form class="settings-row" data-setting-key="general.timezone" hx-post="/settings/save">
                    <input type="hidden" name="key" value="general.timezone">
                    <div class="settings-row-key"><strong>Time zone</strong></div>
                    <div class="settings-row-value"><input type="text" name="value"></div>
                </form>
            </section>
            PHP);

        $entries = self::rowsOf($index);
        self::assertCount(1, $entries);
        self::assertSame('general.timezone', $entries[0]->key);
        self::assertSame('Time zone', $entries[0]->label);
    }

    /** A section that is one control is indexed under the section's own title and description. */
    public function testASectionCanDeclareTheSettingItIs(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <?php $shellSections = [
                'memory' => ['title' => 'Memory', 'icon' => 'fa-microchip', 'description' => 'What the process keeps.'],
            ]; ?>
            <section class="settings-section" id="memory" data-setting-key="general.memory_breakdown">
                <p>The list is the control.</p>
            </section>
            PHP);

        $entries = $index->entries();
        self::assertCount(1, $entries);
        self::assertSame('general.memory_breakdown', $entries[0]->key);
        self::assertSame('Memory', $entries[0]->label);
        self::assertSame('What the process keeps.', $entries[0]->description);
    }

    /** A partial the controller renders into a section of its page says where it lands. */
    public function testADeclaredSectionOverridesTheMarkupAroundTheRow(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <?php $shellSections = ['memory' => ['title' => 'Memory', 'icon' => 'fa-microchip', 'description' => '']]; ?>
            <div class="settings-row" data-setting-key="general.theme" data-setting-section="memory">
                <div class="settings-row-key"><strong>Theme</strong></div>
            </div>
            PHP);

        $entries = $index->entries();
        self::assertCount(1, $entries);
        self::assertSame('memory', $entries[0]->section);
        self::assertSame('Memory', $entries[0]->sectionTitle);
    }

    /** A key a row only consults is never mistaken for the key that row posts. */
    public function testARowIsIndexedUnderWhatItPostsRatherThanWhatItReads(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <?php $shellSections = ['memory' => ['title' => 'Memory', 'icon' => 'fa-microchip', 'description' => '']]; ?>
            <section class="settings-section" id="memory">
                <div class="settings-row"<?= $adv('general.memory_breakdown') ?>>
                    <div class="settings-row-key"><strong>Idle timeout</strong></div>
                    <div class="settings-row-value">
                        <input type="number" name="memory.auto_release_idle_minutes"
                               value="<?= $esc($val('memory.auto_release_enabled')) ?>">
                    </div>
                </div>
            </section>
            PHP);

        self::assertSame(
            ['memory.auto_release_idle_minutes'],
            array_map(static fn(SettingsSearchEntry $entry): string => $entry->key, self::rowsOf($index)),
        );
    }

    /** A row that names no key in its own tag falls back to the registry keys it refers to. */
    public function testARowWhoseControlIsBuiltAboveItFallsBackToItsReferences(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <?php $shellSections = ['memory' => ['title' => 'Memory', 'icon' => 'fa-microchip', 'description' => '']]; ?>
            <section class="settings-section" id="memory">
                <div class="settings-row"<?= $adv('memory.auto_release_idle_minutes') ?>>
                    <div class="settings-row-key"><strong>Idle timeout</strong></div>
                    <div class="settings-row-value"><?php include __DIR__ . '/field.php'; ?></div>
                </div>
            </section>
            PHP);

        self::assertSame(
            ['memory.auto_release_idle_minutes'],
            array_map(static fn(SettingsSearchEntry $entry): string => $entry->key, self::rowsOf($index)),
        );
    }

    public function testAQueryBelowTheMinimumLengthMatchesNothing(): void
    {
        self::assertSame([], SettingsSearchIndex::terms('a'));
        self::assertSame([], SettingsSearchIndex::terms('  '));
        self::assertSame([], $this->liveIndex()->search('a'));
    }

    /** A short word inside a longer query is dropped rather than failing the whole query. */
    public function testAShortTermIsDroppedAndTheRestStillSearches(): void
    {
        self::assertSame(['level'], SettingsSearchIndex::terms('a LEVEL'));
    }

    public function testAHitHasToAnswerEveryTerm(): void
    {
        $index = $this->liveIndex();

        self::assertNotSame([], $index->search('retention'));
        self::assertSame(
            [],
            $index->search('retention zzzzz'),
            'A term nothing answers has to empty the result, or a second word widens the search.',
        );
    }

    public function testALabelMatchOutranksADescriptionMatch(): void
    {
        $hits = $this->liveIndex()->search('timeout');

        self::assertNotSame([], $hits);
        self::assertStringContainsStringIgnoringCase(
            'timeout',
            $hits[0]->label,
            'The best hit for a word is the setting called that, not one that mentions it.',
        );
    }

    public function testItSearchesTheRegistryKeyToo(): void
    {
        $hits = $this->liveIndex()->search('path_nav.favorites_max');

        self::assertNotSame([], $hits);
        self::assertSame('path_nav.favorites_max', $hits[0]->key);
    }

    public function testItReturnsNoMoreThanTheLimit(): void
    {
        $hits = $this->liveIndex()->search('the', 3);

        self::assertLessThanOrEqual(3, count($hits));
        self::assertSame([], $this->liveIndex()->search('the', 0));
    }

    private function liveIndex(): SettingsSearchIndex
    {
        return new SettingsSearchIndex(self::VIEWS_DIR);
    }

    /** An index over one page view holding `$source`, written into a directory of its own. */
    private function fixtureIndex(string $source): SettingsSearchIndex
    {
        $views = $this->createTemporaryDirectory('settings-search');
        mkdir($views . '/pages/settings', 0o777, true);
        file_put_contents($views . '/pages/settings/general.php', $source);

        return new SettingsSearchIndex($views);
    }

    public function testUnicodeTermsAndSingleResultLimitAreAccepted(): void
    {
        self::assertSame(['été', 'ok'], SettingsSearchIndex::terms(' ÉTÉ ok a '));
        $index = $this->fixtureIndex('<div class="settings-row"><div class="settings-row-key"><strong>Été</strong></div><input name="general.theme"></div>');

        self::assertCount(1, $index->search('ÉTÉ', 1));
        self::assertSame([], $index->search('été', 0));
        self::assertSame([], $index->search('été', -1));
        self::assertSame([], $index->search(' '));
        self::assertSame([], $index->search('missing'));
    }

    public function testSearchAccumulatesTermScoresAndKeepsCatalogOrderForTies(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <div class="settings-row"><div class="settings-row-key"><strong>Beta</strong><span class="settings-row-desc">Alpha</span></div><input name="general.theme"></div>
            <div class="settings-row"><div class="settings-row-key"><strong>Alpha</strong><span class="settings-row-desc">Beta</span></div><input name="general.timezone"></div>
            <div class="settings-row"><div class="settings-row-key"><strong>Alpha Beta</strong></div><input name="memory.auto_release_enabled"></div>
            PHP);

        self::assertSame(['memory.auto_release_enabled', 'general.theme', 'general.timezone'], array_column($index->search('alpha beta'), 'key'));
        self::assertSame(['general.timezone', 'memory.auto_release_enabled', 'general.theme'], array_column($index->search('alpha'), 'key'));
    }

    public function testSectionDeclarationsKeepEveryKeyAndIgnoreAnInvalidSiblingSection(): void
    {
        $index = $this->fixtureIndex(<<<'PHP'
            <?php $shellSections = ['empty' => ['icon' => 'unused'], 'first' => ['title' => 'First'], 'second' => ['title' => 'Second']]; ?>
            <section class="settings-section" id="first" data-setting-key="general.theme general.timezone"></section>
            <section class="settings-section" id="second"><div class="settings-row"><div class="settings-row-key"><strong>Release</strong></div><input name="memory.auto_release_enabled"></div></section>
            PHP);

        $entries = $index->entries();
        self::assertSame(['general.theme', 'general.timezone', 'second', 'memory.auto_release_enabled'], array_column($entries, 'key'));
        self::assertSame(['First', 'First', 'Second', 'Second'], array_column($entries, 'sectionTitle'));
    }

    /**
     * The entries a fixture reads off its rows, without the entry each section is of its own.
     *
     * @return list<SettingsSearchEntry>
     */
    private static function rowsOf(SettingsSearchIndex $index): array
    {
        return array_values(array_filter(
            $index->entries(),
            static fn(SettingsSearchEntry $entry): bool => $entry->key !== $entry->section,
        ));
    }

    /**
     * The ids of the sections a settings page renders, its partials included.
     *
     * @return list<string>
     */
    private static function sectionIdsOf(string $slug): array
    {
        $files = [self::VIEWS_DIR . '/pages/settings/' . $slug . '.php'];
        foreach (glob(self::VIEWS_DIR . '/partials/settings/' . $slug . '/*.php') ?: [] as $partial) {
            $files[] = $partial;
        }
        foreach (SettingsSearchIndex::SHARED_PARTIALS[$slug] ?? [] as $partial) {
            $files[] = self::VIEWS_DIR . '/' . $partial;
        }

        $ids = [];
        foreach ($files as $file) {
            preg_match_all(
                '/<section class="settings-section[^"]*"[^>]*\sid="([a-z0-9-]+)"/',
                (string) file_get_contents($file),
                $matches,
            );
            foreach ($matches[1] as $id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
