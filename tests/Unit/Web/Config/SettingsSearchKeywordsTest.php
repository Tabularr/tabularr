<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Web\Config\SettingsSearchKeywords;
use App\Web\Models\SettingsSearchEntry;
use App\Web\Services\SettingsSearchIndex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The other words the settings search answers to, held against the index they point into.
 *
 * A keyword list names an entry by its page and its key, so a setting that is renamed, moved,
 * or removed leaves a list naming nothing, and this test names it.
 */
final class SettingsSearchKeywordsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';

    public function testEveryKeywordListNamesAnEntryTheIndexHas(): void
    {
        $indexed = [];
        foreach ((new SettingsSearchIndex(self::VIEWS_DIR))->entries() as $entry) {
            $indexed[$entry->page . ':' . $entry->key] = true;
        }

        $stale = [];
        foreach (SettingsSearchKeywords::KEYWORDS as $page => $lists) {
            foreach (array_keys($lists) as $key) {
                if (!isset($indexed[$page . ':' . $key])) {
                    $stale[] = $page . ':' . $key;
                }
            }
        }

        self::assertSame([], $stale, 'Keyword lists that name no entry the index has: ' . implode(', ', $stale));
    }

    public function testAKeywordIsTrimmedAndNotRepeatedInItsList(): void
    {
        foreach (SettingsSearchKeywords::KEYWORDS as $page => $lists) {
            foreach ($lists as $key => $keywords) {
                self::assertNotSame([], $keywords, $page . ':' . $key);
                $folded = array_map(mb_strtolower(...), $keywords);
                self::assertSame(array_values(array_unique($folded)), $folded, $page . ':' . $key . ' repeats a keyword.');
                foreach ($keywords as $keyword) {
                    self::assertSame(trim($keyword), $keyword, $page . ':' . $key);
                    self::assertGreaterThanOrEqual(SettingsSearchIndex::MIN_QUERY_LENGTH, mb_strlen($keyword));
                }
            }
        }
    }

    /** A keyword that only repeats the label or the description adds nothing and hides a gap. */
    public function testNoKeywordIsAlreadyInItsLabel(): void
    {
        foreach ((new SettingsSearchIndex(self::VIEWS_DIR))->entries() as $entry) {
            foreach ($entry->keywords as $keyword) {
                self::assertStringNotContainsString(
                    mb_strtolower($keyword),
                    mb_strtolower($entry->label),
                    sprintf('"%s" is already in the label of %s:%s.', $keyword, $entry->page, $entry->key),
                );
            }
        }
    }

    /** @return array<string, array{string, string, string}> */
    public static function wordsOnlyAKeywordKnows(): array
    {
        return [
            'dot files' => ['dot files', 'scanning', 'skip_hidden'],
            'dark mode' => ['dark mode', 'general', 'general.theme'],
            'api key' => ['api key', 'security', 'api-tokens'],
            'reverse proxy' => ['reverse proxy', 'security', 'security_trusted_proxies'],
            'recycling bin' => ['recycling bin', 'trash', 'trash_dir'],
            'real time monitoring' => ['real time monitoring', 'scanning', 'watcher'],
            'the button in a row' => ['recalculate', 'media-table', 'ui.library_stats_ttl_minutes'],
            'a misspelling' => ['sonnar', 'connections', 'connections'],
            'an earlier name' => ['app address', 'general', 'server.app_address'],
            'earlier words of a description' => ['app log', 'logs', 'logs.support_logs'],
            'the earlier name of a renamed switch' => ['search all libraries', 'media-table', 'ui.top_search_all_libraries'],
        ];
    }

    #[DataProvider('wordsOnlyAKeywordKnows')]
    public function testAKeywordFindsItsSettingFirst(string $query, string $page, string $key): void
    {
        $hits = (new SettingsSearchIndex(self::VIEWS_DIR))->search($query);

        self::assertNotSame([], $hits, $query);
        self::assertSame($page . ':' . $key, $hits[0]->page . ':' . $hits[0]->key, $query);
    }

    /**
     * The switch once called Search All Libraries is found by those words, though its label is now
     * Search Only Current Library and Folder. The words have to be a keyword, because its key
     * `ui.top_search_all_libraries` is a name of the code that a later rename can change, so the
     * test hides the key before it searches. Open Tags in All Libraries holds the words in its own
     * label, so it ranks first, and the search switch follows it.
     */
    public function testTheRenamedSearchSwitchIsFoundByAllLibrariesWithoutItsKey(): void
    {
        $index = new SettingsSearchIndex(self::VIEWS_DIR);
        $entries = array_map(
            static fn(SettingsSearchEntry $entry): SettingsSearchEntry => $entry->key !== 'ui.top_search_all_libraries' ? $entry : new SettingsSearchEntry(
                key: 'renamed.key',
                page: $entry->page,
                pageTitle: $entry->pageTitle,
                pageIcon: $entry->pageIcon,
                section: $entry->section,
                sectionTitle: $entry->sectionTitle,
                label: $entry->label,
                description: $entry->description,
                unit: $entry->unit,
                keywords: $entry->keywords,
            ),
            $index->entries(),
        );
        (new \ReflectionProperty(SettingsSearchIndex::class, 'entries'))->setValue($index, ['Ctrl' => $entries]);

        foreach (['all libraries', 'search all libraries'] as $query) {
            $keys = array_map(static fn(SettingsSearchEntry $hit): string => $hit->key, $index->search($query));
            self::assertContains('renamed.key', $keys, $query);
        }
        self::assertSame('renamed.key', $index->search('search all libraries')[0]->key);
    }

    /** Tabularr Address is found by its own name, and its label says it. */
    public function testTabularrAddressIsFoundByItsName(): void
    {
        $hits = (new SettingsSearchIndex(self::VIEWS_DIR))->search('tabularr address');

        self::assertNotSame([], $hits);
        self::assertSame('general:server.app_address', $hits[0]->page . ':' . $hits[0]->key);
        self::assertSame('Tabularr Address', $hits[0]->label);
    }

    public function testAKeywordHitRanksBelowALabelHit(): void
    {
        $index = $this->fixture(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <div class="settings-row"><div class="settings-row-key"><strong>Theme</strong></div><input name="general.theme"></div>
            <div class="settings-row"><div class="settings-row-key"><strong>Dark Corners</strong></div><input name="general.timezone"></div>
            PHP, ['general.theme' => ['dark mode']]);

        self::assertSame(['general.timezone', 'general.theme'], array_column($index->search('dark'), 'key'));
    }

    public function testATermInsideAWordRanksBelowOneThatStartsAWord(): void
    {
        $index = $this->fixture(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <div class="settings-row"><div class="settings-row-key"><strong>Import Folder</strong></div><input name="general.timezone"></div>
            <div class="settings-row"><div class="settings-row-key"><strong>Address</strong><span class="settings-row-desc">The port it answers on.</span></div><input name="general.theme"></div>
            PHP);

        self::assertSame(['general.theme', 'general.timezone'], array_column($index->search('port'), 'key'));
    }

    /** A section's description is its own entry's, so a button in it is not found by that text. */
    public function testAButtonIsNotFoundByItsSectionsDescription(): void
    {
        $index = $this->fixture(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <?php $shellSections = ['history' => ['title' => 'Backup History', 'description' => 'Each backup and the key it was made with.']]; ?>
            <section class="settings-section" id="history">
                <button type="button" class="btn" data-setting-key="backups.create">Create Backup</button>
            </section>
            PHP);

        self::assertSame(['history'], array_column($index->search('key'), 'key'));
        self::assertSame(['backups.create'], array_column($index->search('create'), 'key'));
    }

    public function testAPluralFindsWhatItsSingularNames(): void
    {
        $index = $this->fixture(<<<'PHP'
            <h1 class="settings-action-bar-title">General</h1>
            <div class="settings-row"><div class="settings-row-key"><strong>Backup Folder</strong></div><input name="general.theme"></div>
            PHP);

        self::assertSame(['general.theme'], array_column($index->search('backups'), 'key'));
        self::assertSame([], $index->search('backupss'));
    }

    /**
     * An index over one fixture page, with keywords handed in the way the catalog hands them.
     *
     * @param array<string, list<string>> $keywords
     */
    private function fixture(string $source, array $keywords = []): SettingsSearchIndex
    {
        $views = $this->createTemporaryDirectory('settings-search-keywords');
        mkdir($views . '/pages/settings', 0o777, true);
        file_put_contents($views . '/pages/settings/general.php', $source);
        $index = new SettingsSearchIndex($views);
        if ($keywords === []) {
            return $index;
        }

        $entries = array_map(
            static fn(SettingsSearchEntry $entry): SettingsSearchEntry => new SettingsSearchEntry(
                key: $entry->key,
                page: $entry->page,
                pageTitle: $entry->pageTitle,
                pageIcon: $entry->pageIcon,
                section: $entry->section,
                sectionTitle: $entry->sectionTitle,
                label: $entry->label,
                description: $entry->description,
                unit: $entry->unit,
                keywords: $keywords[$entry->key] ?? [],
            ),
            $index->entries(),
        );
        (new \ReflectionProperty(SettingsSearchIndex::class, 'entries'))->setValue($index, ['Ctrl' => $entries]);

        return $index;
    }
}
