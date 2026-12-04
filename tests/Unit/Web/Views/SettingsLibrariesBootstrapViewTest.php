<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Web\Presenters\NewPathNfoChoice;
use App\Web\Setup\SetupStep;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeServer\FakeServerModule;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Pins the shape of `/settings/libraries`' inline bootstrap object.
 *
 * The page hands the JavaScript two connection lists: `connections`, the ones a path may
 * be bound TO, and `allConnections`, every connection there is. The lookup that lets a
 * binding the app can no longer reach still be named and still be posted back. They are
 * separate on purpose ({@see \App\Web\Controllers\LibraryController::index()}), and the
 * bug this suite exists for is that "separate" quietly became "different in ways nobody
 * meant".
 */
final class SettingsLibrariesBootstrapViewTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $_SESSION['_csrf_token'] = 'view-test-token';
    }

    protected function tearDown(): void
    {
        unset($_SESSION['_csrf_token']);
    }

    /**
     * Both lists carry `expected_media_type`, the field the manager combo filters on.
     *
     * Only `connections` used to get it. `allConnections` is what the media-type change
     * resolves the CURRENT binding through, and a missing expected type reads there as
     * "this manager no longer suits the path". So touching the type dropdown cleared a
     * binding the dialog had just drawn as ". Unavailable", for a Sonarr that was still
     * perfectly well suited to a series path. Silent, and only on the connections the user
     * could least afford to lose track of.
     */
    public function testBothConnectionListsCarryTheExpectedMediaType(): void
    {
        $bootstrap = $this->bootstrap([
            'libraries'        => [],
            'library_settings' => [],
            'connections'      => [
                ['id' => 'sonarr_ok', 'name' => 'Sonarr OK', 'type' => 'sonarr', 'enabled' => true],
            ],
            'all_connections'  => [
                ['id' => 'sonarr_ok', 'name' => 'Sonarr OK', 'type' => 'sonarr', 'enabled' => true],
                ['id' => 'sonarr_off', 'name' => 'Sonarr Off', 'type' => 'sonarr', 'enabled' => false],
                ['id' => 'plex_off', 'name' => 'Plex Off', 'type' => 'plex', 'enabled' => false],
            ],
        ]);

        $offered = $this->connections($bootstrap, 'connections');
        self::assertSame('series', $offered['sonarr_ok']['expected_media_type'] ?? null);

        $all = $this->connections($bootstrap, 'allConnections');
        self::assertArrayHasKey('expected_media_type', $all['sonarr_off']);
        self::assertSame('series', $all['sonarr_off']['expected_media_type']);
        // A media server has no expected type, and null is the answer. Not an absent key,
        // which is what "unknown" would look like to the client.
        self::assertArrayHasKey('expected_media_type', $all['plex_off']);
        self::assertNull($all['plex_off']['expected_media_type']);
    }

    /** The path dialog starts a new path reading its NFO files only while Setup's choice for new paths says so. */
    public function testTheDialogCarriesTheNfoReadingOfANewPath(): void
    {
        $page = fn(bool $reads): string => $this->renderer->render('pages/settings/libraries.php', [
            'libraries' => [], 'library_settings' => [], 'connections' => [], 'all_connections' => [], 'new_path_reads_nfo' => $reads,
        ]);

        self::assertStringContainsString('data-new-path-metadata="{&quot;read_nfo&quot;:&quot;1&quot;}"', $page(true));
        self::assertStringContainsString('data-new-path-summary="Reads NFO files"', $page(true));
        self::assertStringNotContainsString('data-new-path-metadata', $page(false));
    }

    /**
     * The page offers Read NFO Files for new paths, which Setup's Connections step also sets, by
     * the same name and description, and the switch saves itself as it changes.
     */
    public function testTheScanningPageOffersTheNfoReadingOfNewPathsAsSetupDoes(): void
    {
        $page = fn(bool $reads): string => $this->renderer->render('pages/settings/scanning.php', [
            'values' => ['library.new_paths_read_nfo' => $reads ? '1' : '0'], 'defaults' => \App\Config\SettingsRegistry::SETTING_DEFAULTS,
        ]);
        $libraries = $this->renderer->render('pages/settings/libraries.php', [
            'libraries' => [], 'library_settings' => [], 'connections' => [], 'all_connections' => [], 'new_path_reads_nfo' => true,
        ]);
        $setup = $this->renderer->render('partials/setup/connections.php', [
            'step' => SetupStep::Connections, 'firstRun' => false, 'providers' => [], 'languageChoice' => ['options' => [], 'value' => ''],
            'metadataChoices' => ['required' => [], 'options' => [], 'readNfo' => false], 'connection_sign_ins' => [], 'connectedTypes' => [],
        ]);

        foreach ([$page(true), $setup] as $html) {
            self::assertStringContainsString('>' . NewPathNfoChoice::LABEL . '<', $html);
            self::assertStringContainsString(NewPathNfoChoice::descriptionHtml(), $html);
        }
        self::assertMatchesRegularExpression('/<form id="settings-scanning-form".*<section class="settings-section" id="new-paths">.*data-setting-key="library.new_paths_read_nfo"/s', $page(true));
        self::assertStringContainsString('name="library.new_paths_read_nfo" value="1"', $page(true));
        self::assertStringContainsString('name="library.new_paths_read_nfo" value="0"', $page(false));
        self::assertStringNotContainsString('id="new-paths"', $libraries, 'The setting left the Libraries page.');
        self::assertStringContainsString('data-new-path-metadata', $libraries, 'Add Library Path still starts from the setting.');
    }

    /**
     * Every connection carries `media_server`, read from its type's role, and it is the only
     * thing the path dialog asks when it offers the media servers a path may list.
     *
     * The catalog here holds a media server no shipped module declares, so a new type is
     * offered without an edit to the script, which kept its own list of the types before.
     */
    public function testEveryConnectionCarriesWhetherItsTypeIsAMediaServer(): void
    {
        ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeServerModule::class]);
        try {
            $rows = array_map(
                static fn(ConnectionTypeDescriptor $descriptor): array => ['id' => $descriptor->type . '_main', 'name' => $descriptor->label, 'type' => $descriptor->type, 'enabled' => true],
                ConnectionTypes::all(),
            );
            $bootstrap = $this->bootstrap([
                'libraries'        => [],
                'library_settings' => [],
                'connections'      => $rows,
                'all_connections'  => [...$rows, ['id' => 'retired', 'name' => 'Retired', 'type' => 'retired', 'enabled' => false]],
            ]);
            $expected = [];
            foreach (ConnectionTypes::all() as $descriptor) {
                $expected[$descriptor->type . '_main'] = $descriptor->role === ConnectionRole::MediaServer;
            }
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }

        self::assertTrue($expected['fakeserver_main']);
        self::assertTrue($expected['plex_main']);
        self::assertFalse($expected['sonarr_main']);
        self::assertFalse($expected['tdarr_main']);
        foreach (['connections', 'allConnections'] as $list) {
            $marked = array_map(static fn(array $connection): mixed => $connection['media_server'] ?? null, $this->connections($bootstrap, $list));
            self::assertSame($expected, array_intersect_key($marked, $expected), $list);
        }
        self::assertFalse($this->connections($bootstrap, 'allConnections')['retired']['media_server'], 'A type no module declares is no media server.');
    }

    /** A page rendered without the newer key still parses; the lookup is simply empty. */
    public function testAllConnectionsDefaultsToAnEmptyList(): void
    {
        $bootstrap = $this->bootstrap([
            'libraries'        => [],
            'library_settings' => [],
            'connections'      => [],
        ]);

        self::assertSame([], $bootstrap['allConnections'] ?? null);
    }

    /**
     * One bootstrap connection list, keyed by connection id.
     *
     * @param array<string, mixed> $bootstrap
     * @return array<string, array<string, mixed>>
     */
    private function connections(array $bootstrap, string $key): array
    {
        $rows = $bootstrap[$key] ?? null;
        self::assertIsArray($rows, 'window.__settingsBootstrap has no ' . $key . ' list.');

        $byId = [];
        foreach ($rows as $row) {
            self::assertIsArray($row);
            $id = $row['id'] ?? null;
            self::assertIsString($id);

            // Rebuilt key by key rather than assigned wholesale: `assertIsArray` narrows to
            // `array`, and the shape this returns is `array<string, mixed>`.
            $connection = [];
            foreach ($row as $field => $value) {
                self::assertIsString($field);
                $connection[$field] = $value;
            }
            $byId[$id] = $connection;
        }

        return $byId;
    }

    /**
     * @param array<string, mixed> $vars
     * @return array<string, mixed>
     */
    private function bootstrap(array $vars): array
    {
        $html = $this->renderer->render('pages/settings/libraries.php', $vars);

        $matched = preg_match('/window\.__settingsBootstrap = (\{.*?\n    \});/s', $html, $m);
        self::assertSame(1, $matched, 'The libraries page no longer declares window.__settingsBootstrap.');

        // The literal is hand-written PHP-interpolated JS, not JSON: comments between the
        // entries and bare identifiers for the keys. Each VALUE is a json_encode() call and
        // lands on one line, so a line-anchored key is always a top-level key.
        $json = preg_replace('#^\s*//.*$#m', '', $m[1]);
        $json = preg_replace('/^(\s*)([A-Za-z_][A-Za-z0-9_]*):/m', '$1"$2":', (string) $json);
        // ...and the trailing comma JS tolerates on the last entry, which JSON does not.
        $json = preg_replace('/,(\s*)\}$/', '$1}', (string) $json);
        $decoded = json_decode((string) $json, true);
        self::assertIsArray($decoded, 'The bootstrap object is not valid JSON: ' . (string) $json);

        $bootstrap = [];
        foreach ($decoded as $key => $value) {
            self::assertIsString($key);
            $bootstrap[$key] = $value;
        }

        return $bootstrap;
    }
}
