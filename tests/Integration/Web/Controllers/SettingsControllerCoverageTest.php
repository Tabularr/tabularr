<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Deployment\StartedWebServerSize;
use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Web\Controllers\MetadataSettingsController;
use App\Web\Controllers\SettingsController;
use App\Web\Controllers\SettingsSaveController;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsResults;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * Pins settings page contracts and failed reads using disposable stores.
 */
final class SettingsControllerCoverageTest extends SettingsControllerFixture
{
    use AssertsResults;

    /** @return array<string, array{string, string}> */
    public static function appearanceValues(): array
    {
        return ['colorful and full width' => ['colorful', '0'], 'simple and slim' => ['simple', '1']];
    }

    /** Existing database keys retain their store and form values. */
    #[DataProvider('appearanceValues')]
    public function testAppearanceStorageKeepsExistingKeysAndValues(string $style, string $scrollbars): void
    {
        $repository = $this->service(AppSettingsRepository::class);
        $values = ['ui.title_tag_style' => $style, 'ui.thin_scrollbars' => $scrollbars];
        foreach ($values as $key => $value) {
            self::assertSame(SettingsRegistry::STORE_DB, SettingsRegistry::definitions()[$key]['store']);
            self::assertSucceeded($repository->upsertRaw($key, $value));
        }
        $expected = ['ui.title_tag_style' => $style, 'ui.thin_scrollbars' => $scrollbars === '1' ? '1' : ''];
        self::assertSame($expected, $this->service(SettingsStoreReader::class)->loadForPage(array_keys($values)));
    }

    /**
     * The Web Server section says what a restart changes, from the number the running server was
     * started with and the number config.json holds now. config.json here is edited by hand, as a
     * person on the server may do, so this worker's Config still holds the old number while the
     * field shows the new one, and the sentence follows the field.
     */
    public function testTheWebServerSectionSaysWhatARestartChangesFromTheRunningServerAndTheFile(): void
    {
        $path = $this->root . '/config.json';
        $document = Json::decodeObjectOrEmpty((string) file_get_contents($path));
        $global = $this->arrayValue($document['global_config'] ?? []);
        $global['server.worker_count'] = 16;
        $global['server.php_threads'] = 4;
        $document['global_config'] = $global;
        file_put_contents($path, json_encode($document, JSON_THROW_ON_ERROR));
        $_SERVER[StartedWebServerSize::WORKERS_VARIABLE] = '2';
        $_SERVER[StartedWebServerSize::THREADS_VARIABLE] = '4';

        $this->service(SettingsController::class)->generalSettings(new Request('GET', '/settings/general'));
        /** @var array<string, mixed> $data */
        $data = $this->rendered['pages/settings/general.php'];
        $html = str_replace('&nbsp;', ' ', $this->realRenderer->render('pages/settings/general.php', $data));

        self::assertStringContainsString('Tabularr is running 2 web workers now, and runs 16 after it restarts.', $html);
        self::assertMatchesRegularExpression('~<div id="web-server-threads-running" class="settings-row-extra" hidden>~', $html, 'The threads agree, so their sentence is hidden.');
        self::assertStringContainsString('name="server.worker_count" step="1" required', $html);
    }

    /** A server started from no rendered Caddyfile, such as `php -S`, names no number, so the section says nothing. */
    public function testTheWebServerSectionSaysNothingWhenTheRunningServerNamesNoSize(): void
    {
        unset($_SERVER[StartedWebServerSize::WORKERS_VARIABLE], $_SERVER[StartedWebServerSize::THREADS_VARIABLE]);

        $this->service(SettingsController::class)->generalSettings(new Request('GET', '/settings/general'));
        /** @var array<string, mixed> $data */
        $data = $this->rendered['pages/settings/general.php'];
        $html = $this->realRenderer->render('pages/settings/general.php', $data);

        self::assertStringNotContainsString('Tabularr is running', $html);
        self::assertStringContainsString('<div id="web-server-workers-running" class="settings-row-extra" hidden>', $html);
    }

    /** General loads existing values and leaves their stored rows unchanged. */
    #[DataProvider('appearanceValues')]
    public function testGeneralLoadsExistingAppearanceValuesWithoutRewritingThem(string $style, string $scrollbars): void
    {
        $repository = $this->service(AppSettingsRepository::class);
        self::assertSucceeded($repository->upsertRaw('ui.title_tag_style', $style));
        self::assertSucceeded($repository->upsertRaw('ui.thin_scrollbars', $scrollbars));
        $before = self::assertSucceeded($repository->getAll());
        $controller = $this->service(SettingsController::class);
        $controller->generalSettings(new Request('GET', '/settings/general'));
        /** @var array<string, mixed> $data */
        $data = $this->rendered['pages/settings/general.php'];
        $values = $this->arrayValue($data['values']);
        self::assertSame($style, $values['ui.title_tag_style'] ?? null);
        self::assertSame($scrollbars === '1' ? '1' : '', $values['ui.thin_scrollbars'] ?? null);
        $html = $this->realRenderer->render('pages/settings/general.php', $data);
        self::assertStringContainsString('&quot;name&quot;:&quot;ui.title_tag_style&quot;', $html);
        self::assertStringContainsString('&quot;value&quot;:&quot;' . $style . '&quot;,&quot;defaultValues&quot;', $html);
        self::assertStringContainsString('name="ui.thin_scrollbars" value="' . $scrollbars . '"', $html);
        $controller->mediaTableSettings(new Request('GET', '/settings/media-table'));
        $mediaValues = $this->arrayValue($this->rendered['pages/settings/media-table.php']['values']);
        self::assertArrayNotHasKey('ui.title_tag_style', $mediaValues);
        self::assertArrayNotHasKey('ui.thin_scrollbars', $mediaValues);
        self::assertSame($before, self::assertSucceeded($repository->getAll()));
    }

    /** General saves app-wide appearance while Media Table saves only its table preference. */
    #[DataProvider('appearanceValues')]
    public function testOnlyGeneralSavesAppWideAppearanceValues(string $style, string $scrollbars): void
    {
        $repository = $this->service(AppSettingsRepository::class);
        $oldStyle = $style === 'simple' ? 'colorful' : 'simple';
        $oldScrollbars = $scrollbars === '1' ? '0' : '1';
        self::assertSucceeded($repository->upsertRaw('ui.title_tag_style', $oldStyle));
        self::assertSucceeded($repository->upsertRaw('ui.thin_scrollbars', $oldScrollbars));
        $beforeConfig = file_get_contents($this->root . '/config.json');
        $controller = $this->service(SettingsSaveController::class);
        $body = ['ui.title_tag_style' => $style, 'ui.thin_scrollbars' => $scrollbars, 'ui.table_thin_scrollbars' => '0'];
        $response = $controller->saveMediaTablePage($this->post('/settings/media-table/save', $body));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame($oldStyle, self::assertSucceeded($repository->getByKey('ui.title_tag_style'))['value']);
        self::assertSame($oldScrollbars === '1', self::assertSucceeded($repository->getByKey('ui.thin_scrollbars'))['value']);
        self::assertFalse(self::assertSucceeded($repository->getByKey('ui.table_thin_scrollbars'))['value']);
        $response = $controller->saveGeneralPage($this->post('/settings/general/save', $body));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame($style, self::assertSucceeded($repository->getByKey('ui.title_tag_style'))['value']);
        self::assertSame($scrollbars === '1', self::assertSucceeded($repository->getByKey('ui.thin_scrollbars'))['value']);
        self::assertSame($beforeConfig, file_get_contents($this->root . '/config.json'));
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function pages(): array
    {
        return [
            'general' => ['generalSettings', 'general', 'General settings', 'general'],
            'scanning' => ['scanning', 'scanning', 'Scanning Settings', 'scanning'],
            'desktop' => ['desktopSettings', 'desktop', 'Desktop Settings', 'desktop'],
        ];
    }

    #[DataProvider('pages')]
    public function testPagesReturnTheirContentAndNavigation(string $action, string $page, string $title, string $nav): void
    {
        $controller = $this->service(SettingsController::class);
        $request = new Request('GET', '/settings/' . $page);
        $response = match ($action) {
            'generalSettings' => $controller->generalSettings($request),
            'scanning' => $controller->scanning($request),
            'desktopSettings' => $controller->desktopSettings($request),
            default => self::fail('Unknown page fixture.'),
        };
        $layout = $this->rendered['layout.php'];
        self::assertSame([200, 'rendered:layout.php', $title, $nav, 'rendered:pages/settings/' . $page . '.php'], [
            $response->getStatusCode(), $response->getBody(), $layout['pageTitle'], $layout['activeNav'], $layout['contentHtml'],
        ]);
    }

    public function testGeneralNamesTheIsolatedDataRootAndScanningReadsFileSettings(): void
    {
        $controller = $this->service(SettingsController::class);
        $controller->generalSettings(new Request('GET', '/settings/general'));
        $controller->scanning(new Request('GET', '/settings/scanning'));
        self::assertSame([PathNormalizer::forDisplay($this->root), '1', false], [
            $this->rendered['pages/settings/general.php']['dataDir'],
            $this->arrayValue($this->rendered['pages/settings/scanning.php']['values'])['skip_hidden'],
            $this->rendered['pages/settings/scanning.php']['showAdvancedSettings'],
        ]);
    }

    public function testMetadataIsAPageAndItsOrderIsJson(): void
    {
        $controller = $this->service(MetadataSettingsController::class);
        $controller->index(new Request('GET', '/settings/metadata'));
        $page = $this->rendered['pages/settings/metadata.php'];
        self::assertSame(
            [['movie' => 'tmdb', 'series' => 'tvdb'], false],
            [['movie' => $this->arrayValue($page['required_providers'])['metadata.required_movie_providers'], 'series' => $this->arrayValue($page['required_providers'])['metadata.required_series_providers']], $page['plexProviderOn']],
        );
        self::assertSame('Both', $this->arrayValue($page['required_provider_options'])['both']);
        $json = $controller->index(new Request('GET', '/settings/metadata', [], ['Accept' => 'application/json']));
        $sources = MetadataSource::toValues(MetadataSourcePrecedence::defaults($jsonProblem));
        self::assertSame([200, ['ok' => true, 'data' => ['precedence' => $sources, 'sources' => $sources]]], $this->jsonResponse($json));
    }

    public function testDeveloperReadFailureReturnsJsonForBothRequestShapes(): void
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingBool')->willReturn(true);
        $this->replace(Config::class, $config);
        $this->db->exec('DROP TABLE app_settings');
        $controller = $this->service(SettingsController::class);
        foreach ([[], ['Accept' => 'application/json']] as $headers) {
            $response = $controller->developerSettings(new Request('GET', '/settings/developer', [], $headers));
            $payload = Json::decodeObjectOrEmpty($response->getBody());
            self::assertSame([500, false, ReaderMessage::DATABASE_ERROR, true, true], [
                $response->getStatusCode(), $payload['ok'], $payload['error'],
                str_contains($this->logs(), 'no such table: app_settings'),
                str_contains($this->logs(), 'developerSettings failed to list settings'),
            ]);
        }
    }

    public function testDeveloperInventoryReadsStoredValuesWithoutSeedingRows(): void
    {
        // A person edits this key by hand, because the config store keeps it as the file has it.
        $document = $this->arrayValue(json_decode((string) file_get_contents($this->root . '/config.json'), true, flags: JSON_THROW_ON_ERROR));
        $global = $this->arrayValue($document['global_config']);
        $global['development_mode'] = true;
        $document['global_config'] = $global;
        file_put_contents($this->root . '/config.json', json_encode($document, JSON_THROW_ON_ERROR));
        self::assertTrue($this->service(\App\Core\Cache\VersionedCache::class)->bump(\App\Core\Cache\CacheNamespace::CONFIG_GLOBAL)->isSuccess());
        self::assertTrue($this->service(\App\Config\Loading\ConfigSettingsHydrator::class)->hydrate($this->service(\App\Config\Config::class))->isSuccess());
        $this->db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('security.session_idle_minutes', '45')");
        $before = $this->db->querySingle('SELECT COUNT(*) FROM app_settings');
        $this->service(SettingsController::class)->developerSettings(new Request('GET', '/settings/developer', ['saved' => '1']));
        $groups = $this->rendered['pages/settings/developer.php'];
        $inventory = $this->arrayValue($groups['settingGroups']);
        $rows = array_column($this->arrayValue($inventory['Security']), null, 'key');
        $idle = $this->arrayValue($rows['security.session_idle_minutes']);
        self::assertSame(['45', 'int', 'app_settings', '0…43200', true, $before], [
            $idle['value'], $idle['type'], $idle['store'], $idle['bounds'],
            $groups['saved'], $this->db->querySingle('SELECT COUNT(*) FROM app_settings'),
        ]);
    }
}
