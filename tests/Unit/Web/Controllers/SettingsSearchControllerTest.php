<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Controllers\SettingsSearchController;
use App\Web\Http\Request;
use App\Web\Models\SettingsSearchEntry;
use App\Web\Services\SettingsSearchIndex;
use App\Web\Services\SettingsSearchScope;
use App\Web\Services\SettingsValueLabels;
use App\Web\Services\ThemeDiscovery;
use App\Web\ValueCatalogs\CountryCatalog;
use App\Web\ValueCatalogs\LanguageCatalog;
use App\Web\ValueCatalogs\ProviderLocaleCatalog;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The `/settings/search` endpoint: the markup the header popover swaps in.
 *
 * It renders through the real view and the real index, because what the endpoint is for is a
 * list of links that reach the right page, and a stubbed index would only prove the
 * controller calls one. The stores are doubled, since a stored value is per install and the
 * question here is what the endpoint does with it rather than what it is.
 */
final class SettingsSearchControllerTest extends TestCase
{
    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';

    /**
     * Every key the store was asked for while the last request was answered.
     *
     * @var list<string>
     */
    private array $asked = [];

    /** What every database-backed key the search reads holds. */
    private string $stored = '25';

    /**
     * The keys of the entries this install does not draw.
     *
     * @var list<string>
     */
    private array $notDrawn = [];

    protected function setUp(): void
    {
        $this->asked = [];
        $this->notDrawn = [];
    }

    public function testItAnswersWithTheHitsGroupedUnderTheirPage(): void
    {
        $html = $this->search('recent paths');

        self::assertStringContainsString('class="settings-search-group"', $html);
        self::assertStringContainsString('Media Table', $html);
        self::assertStringContainsString('Recent Paths Limit', $html);
        self::assertStringContainsString(
            'href="/settings/media-table?setting=path_nav.recent_paths_max#folder-navigation"',
            $html,
        );
    }

    /** Every row is a link carrying the key, which is what the opened page highlights by. */
    public function testEachRowCarriesTheKeyItOpens(): void
    {
        self::assertStringContainsString(
            'data-setting-key="path_nav.recent_paths_max"',
            $this->search('recent paths'),
        );
    }

    /** The reader sees what a setting is on, so a hit answers the question without being opened. */
    public function testARowShowsTheStoredValueWithItsUnit(): void
    {
        self::assertStringContainsString(
            '<span class="settings-search-value">25 paths</span>',
            $this->search('recent paths'),
        );
    }

    /** A value is read for the hits alone, rather than for the whole catalog. */
    public function testItReadsTheMatchedKeysAndNoOthers(): void
    {
        $this->search('recent paths');

        self::assertNotSame([], $this->asked);
        self::assertLessThanOrEqual(SettingsRegistry::SETTINGS_SEARCH_RESULT_LIMIT, count($this->asked));
        self::assertContains('path_nav.recent_paths_max', $this->asked);
    }

    public function testAQueryThatMatchesNothingSaysSo(): void
    {
        $html = $this->search('zzzznotasetting');

        self::assertStringContainsString('empty-state empty-state--sm', $html);
        self::assertStringContainsString('No setting matches', $html);
        self::assertStringNotContainsString('settings-search-group', $html);
    }

    /** A query too short to narrow anything asks for more rather than listing the catalog. */
    public function testATooShortQueryAsksForMoreCharacters(): void
    {
        $html = $this->search('a');

        self::assertStringContainsString('Type at least 2 characters', $html);
        self::assertStringNotContainsString('settings-search-group', $html);
        self::assertSame([], $this->asked, 'Nothing matched, so no store is read.');
    }

    public function testAnEmptyQueryListsNothing(): void
    {
        self::assertStringNotContainsString('settings-search-group', $this->search(''));
    }

    /** The query is echoed back into the empty state, so it goes through the escaper. */
    public function testItEscapesTheQueryItShowsBack(): void
    {
        $html = $this->search('<script>alert(1)</script>');

        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testItNeverAnswersWithMoreThanThePopoverShows(): void
    {
        self::assertLessThanOrEqual(
            SettingsRegistry::SETTINGS_SEARCH_RESULT_LIMIT,
            substr_count($this->search('a e the'), 'class="settings-search-row"'),
        );
    }

    /** A result opens a page, so an entry the page does not draw on this install is no result. */
    public function testAnEntryThisInstallDoesNotDrawIsLeftOut(): void
    {
        self::assertStringContainsString('data-setting-key="path_nav.recent_paths_max"', $this->search('recent paths'));

        $this->notDrawn = ['path_nav.recent_paths_max'];

        self::assertStringNotContainsString('data-setting-key="path_nav.recent_paths_max"', $this->search('recent paths'));
    }

    /** Update Channel left on Automatic stores nothing, and the search names it as the General page does. */
    public function testUpdateChannelOnAutomaticReadsAsTheGeneralPageNamesIt(): void
    {
        $this->stored = '';

        self::assertMatchesRegularExpression('/data-setting-key="updates.channel".*?Automatic/s', $this->search('update channel'));
    }

    private function search(string $query): string
    {
        $response = $this->controller()->search(new Request('GET', '/settings/search', ['q' => $query]));

        self::assertSame(200, $response->getStatusCode());

        return $response->getBody();
    }

    private function controller(): SettingsSearchController
    {
        $scope = self::createStub(SettingsSearchScope::class);
        $scope->method('draws')->willReturnCallback(fn(SettingsSearchEntry $entry): bool => !in_array($entry->key, $this->notDrawn, true));

        // SettingsStoreReader is final, so the real one runs over a stubbed table. Every
        // database-backed key answers 25, and a file-backed one falls back to its registry
        // default, because the config path below names no document.
        $appSettings = self::createStub(AppSettingsRepository::class);
        $appSettings->method('getByKey')->willReturnCallback(function (string $key): Result {
            $this->asked[] = $key;

            return Result::successWithArray(['value' => $this->stored]);
        });

        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn(self::VIEWS_DIR . '/no-such-config.json');

        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listLibraries')->willReturn(Result::successWithArray([]));

        return new SettingsSearchController(
            new SettingsSearchIndex(self::VIEWS_DIR),
            new SettingsStoreReader(
                $appSettings,
                new ConfigDocumentLoader(),
                $config,
                self::createStub(ResultHandler::class),
            ),
            new SettingsValueLabels(
                new ThemeDiscovery(),
                new ProviderLocaleCatalog(new LanguageCatalog(new LanguageUtils()), new CountryCatalog()),
                self::createStub(UiPresetRepository::class),
                $libraries,
                self::createStub(ResultHandler::class),
                new \App\MetadataProvider\RequiredProviderChoices(new \App\MetadataProvider\MetadataProviderTitlesRegistry([])),
                new \App\Updates\UpdateSettings($config),
            ),
            new CheckedViewRenderer(self::VIEWS_DIR),
            $scope,
        );
    }
}
