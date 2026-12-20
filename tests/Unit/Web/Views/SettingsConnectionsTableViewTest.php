<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Model\MetadataSource;
use App\Core\Utils\Cast;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Connections page's table, as the settings shell contract draws it: a wide page
 * with two sections and no rail, one settings table with a group row per role, what each
 * connection is bound to counted from the library paths, and the metadata rank and the
 * status pill per row.
 */
final class SettingsConnectionsTableViewTest extends TestCase
{
    public function testMediaServerCardShowsItsChoiceAndMonitoringWarning(): void
    {
        foreach (\App\Connections\Registry\ScanRequests::cases() as $choice) {
            $payload = $this->payload();
            self::assertIsArray($payload['connections']);
            self::assertIsArray($payload['connections'][0]);
            $payload['connections'][0]['scan_requests'] = $choice->value;
            $payload['folder_watch_statuses'] = ['plex_main' => \App\Connections\Registry\FolderWatchStatus::Some];
            $html = $this->renderer->render('partials/settings/connections/table.php', $payload);
            self::assertStringContainsString('data-tooltip="Scan requests">' . htmlspecialchars($choice->label(), ENT_QUOTES, 'UTF-8'), $html);
            $xpath = $this->xpath($html);
            $notes = $this->nodeCount($xpath, '//tr[@data-connection-id="plex_main"]//span[./span[@class="connection-update-note"] and contains(@class, "data-table__line") and @tabindex="0" and contains(@data-tooltip, "watches only some of its folders")]');
            self::assertSame($choice !== \App\Connections\Registry\ScanRequests::All ? 1 : 0, $notes);
            // The clipping line itself takes the focus, because a focus stop inside it loses its outline.
            self::assertSame(0, $this->nodeCount($xpath, '//*[contains(@class, "data-table__line")]//*[@role="note"]'));
            // The note lives in the Update cell, with no row of its own under the connection.
            self::assertSame(0, $this->nodeCount($xpath, '//tr[@data-connection-warning]'));
            self::assertSame(0, $this->nodeCount($this->xpath($html), '//tr[@data-connection-id="plex_main"]//*[@data-conn-notify-on-changes]'));
        }
    }

    /**
     * The table carries the connection dialog's folder watching warnings, whose example of a
     * change from outside Tabularr names the media managers it lists. Every connection
     * endpoint answers with the table, so the dialog names the apps that are connected now.
     */
    public function testTheTableGivesTheDialogTheConnectedImporters(): void
    {
        $payload = $this->payload();
        $html = $this->renderer->render('partials/settings/connections/table.php', $payload);
        $block = $this->scanExample($html);
        self::assertStringStartsWith('Files added or moved outside Tabularr, such as files that Sonarr or Radarr imports, stay unknown to this server', $block['warnings']['app']['no'] ?? '');

        self::assertIsArray($payload['connections']);
        $payload['connections'] = [$payload['connections'][0]];
        $block = $this->scanExample($this->renderer->render('partials/settings/connections/table.php', $payload));
        self::assertStringStartsWith('Files added or moved outside Tabularr, such as files that you copy into a library yourself, stay unknown', $block['warnings']['app']['some'] ?? '');
        self::assertStringNotContainsString('Sonarr', (string) json_encode($block['warnings']));
    }

    /** @return array{warnings: array<string, array<string, string>>} */
    private function scanExample(string $html): array
    {
        $nodes = $this->xpath($html)->query('//script[@type="application/json" and @data-connection-scan-example]');
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length);
        $node = $nodes->item(0);
        self::assertInstanceOf(\DOMElement::class, $node);
        $block = json_decode($node->textContent, true);
        self::assertIsArray($block);
        $warnings = [];
        foreach (Cast::toStringKeyedArray($block['warnings'] ?? null) as $choice => $byStatus) {
            foreach (Cast::toStringKeyedArray($byStatus) as $status => $text) {
                $warnings[$choice][$status] = Cast::toString($text);
            }
        }

        return ['warnings' => $warnings];
    }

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

    public function testThePageIsAWideShellPageWithOneSectionAndNoSetting(): void
    {
        $html = $this->renderer->render('pages/settings/connections.php', $this->payload());
        $xpath = $this->xpath($html);

        self::assertSame(1, $this->nodeCount($xpath, '//div[@class="settings-page settings-page--wide" and not(@data-hide-advanced)]'));
        self::assertSame(0, $this->nodeCount($xpath, '//*[@id="show-advanced-toggle"]'), 'No section here is advanced.');
        self::assertSame(1, $this->nodeCount($xpath, '//section[contains(@class, "settings-section")]'));
        self::assertSame(0, $this->nodeCount($xpath, '//*[@id="wrong-episodes"] | //*[@hx-post="/settings/save"]'), 'Media Server Matching is on the Metadata page, and the page holds no setting.');
        self::assertSame(0, $this->nodeCount($xpath, '//nav[@data-settings-rail]'));
        self::assertSame(1, $this->nodeCount($xpath, '//section[@id="connections"]//h2[normalize-space()="Connections"]'));
        self::assertSame(0, $this->nodeCount($xpath, '//section[contains(@class, "settings-section")][count(div[contains(@class, "card")]) > 1]'), 'every section holds one card');
        self::assertSame(1, $this->nodeCount($xpath, '//header[contains(@class, "settings-action-bar")]//button[@id="add-connection-btn"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//*[@id="connection-list"][contains(@class, "card--flush")]/table[contains(@class, "data-table")]'));
        self::assertSame(1, $this->nodeCount($xpath, '//*[@id="connection-modal"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//*[@id="connection-modal"]//input[@id="connection-id"][@type="hidden"]'));
        self::assertSame(0, $this->nodeCount($xpath, '//*[@id="connection-modal"]//label[@for="connection-id"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//*[@id="connection-path-mapping-modal"]'));
        self::assertStringContainsString('4 connections: 2 media managers, 1 media server, and 1 encoder', $html);
    }

    /**
     * The line under the title counts a subtitle manager as one, in the order of the families,
     * so a Bazarr connection is not counted as an encoder.
     */
    public function testTheCountLineCountsASubtitleManager(): void
    {
        $payload = $this->withConnections([
            ['id' => 'bazarr', 'name' => 'Bazarr', 'type' => 'bazarr', 'enabled' => true, 'address' => 'localhost', 'port' => 6767],
        ]);

        $html = $this->renderer->render('pages/settings/connections.php', $payload);

        self::assertStringContainsString('5 connections: 2 media managers, 1 media server, 1 subtitle manager, and 1 encoder', $html);
    }

    /**
     * A subtitle manager binds to no library path, so its Bound To cell names each media manager
     * connection it follows on a line of its own, and says in its tooltip that it follows them.
     * One that follows none shows a dash, and one that leaves both to its own settings says so.
     */
    public function testASubtitleManagersBoundToNamesTheConnectionsItFollows(): void
    {
        $payload = $this->withConnections([
            ['id' => 'bazarr', 'name' => 'Bazarr', 'type' => 'bazarr', 'enabled' => true, 'address' => 'localhost', 'port' => 6767, 'follows' => ['series' => 'sonarr_main', 'movie' => 'radarr_main']],
            ['id' => 'bazarr_4k', 'name' => 'Bazarr 4K', 'type' => 'bazarr', 'enabled' => true, 'address' => 'localhost', 'port' => 6768, 'follows' => ['series' => '', 'movie' => '']],
            ['id' => 'bazarr_set', 'name' => 'Bazarr Set', 'type' => 'bazarr', 'enabled' => true, 'address' => 'localhost', 'port' => 6769],
        ]);

        $xpath = $this->xpath($this->renderer->render('pages/settings/connections.php', $payload));

        $cell = '//tr[.//span[@data-conn-id="%s"]]/td[contains(@class, "connections-list-bound")]';
        $names = $xpath->query(sprintf($cell, 'bazarr') . '//span[contains(@class, "connections-list-follows__name")]');
        self::assertNotFalse($names);
        self::assertSame(['Sonarr Main', 'Radarr Main'], array_map(static fn(\DOMNode|\DOMNameSpaceNode $node): string => trim((string) $node->nodeValue), iterator_to_array($names)));
        self::assertSame(1, $this->nodeCount($xpath, sprintf($cell, 'bazarr') . '/span[@data-tooltip="Follows Sonarr Main and Radarr Main"]'));
        self::assertSame(1, $this->nodeCount($xpath, sprintf($cell, 'bazarr_4k') . '/span[@class="data-table__none"]'));
        self::assertSame(1, $this->nodeCount($xpath, sprintf($cell, 'bazarr_set') . '[normalize-space(.)="As set in Bazarr"]'));
    }

    /**
     * Details to Keep says what Detailed adds for each provider, because TMDB keeps no official
     * lists, trailers, or awards, in a closed section after the two choices.
     */
    public function testDetailsToKeepSaysWhatEachProviderKeeps(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/connections.php', $this->payload()));
        $text = function (string $type) use ($xpath): string {
            $nodes = $xpath->query('//*[@id="connection-details-kept-row"]//div[@data-details-help="' . $type . '"][@hidden]//details/p');
            self::assertNotFalse($nodes);
            self::assertSame(1, $nodes->length, $type);
            $node = $nodes->item(0);
            self::assertInstanceOf(\DOMElement::class, $node);
            return preg_replace('/\s+/', ' ', $node->textContent) ?? '';
        };

        self::assertSame(
            'Detailed also stores the lists that TMDB gives beyond what most users need: Keywords, Companies, Ratings, Releases, Creators, Facebook, Instagram, and X (Twitter).',
            $text('themoviedb'),
        );
        self::assertStringContainsString('the lists that TVDB gives beyond what most users need: Keywords, Companies, Ratings, Official Lists, Releases,', $text('thetvdb'));
        self::assertStringContainsString('Trailers, Awards, Based On, Official Site,', $text('thetvdb'));
        self::assertSame(0, $this->nodeCount($xpath, '//*[@id="connection-details-kept-help"][contains(., "official lists")]'));
    }

    /**
     * The choices are described in the open menu, so the row draws no list of them and says what
     * the setting decides. The connection a subtitle manager follows is chosen from the person's
     * own connections, which have no description, so its two fixed choices stay under the field as
     * sentences.
     */
    public function testTheDialogDescribesItsChoicesInTheirMenus(): void
    {
        $html = $this->renderer->render('pages/settings/connections.php', $this->payload());
        $xpath = $this->xpath($html);
        foreach (['connection-scan-requests-row', 'connection-details-kept-row'] as $row) {
            self::assertSame(0, $this->nodeCount($xpath, '//*[@id="' . $row . '"]//*[contains(@class, "option-lines")]'), $row);
        }
        self::assertSame(0, $this->nodeCount($xpath, '//*[@data-follows-kind]//*[contains(@class, "option-lines")]'));
        $row = $xpath->query('//*[@data-follows-kind="series"]//p[contains(@class, "modal-form-desc")][2]');
        self::assertNotFalse($row);
        self::assertSame(
            'As Set in Bazarr uses the Sonarr that the settings of Bazarr name, when it is one of your connections. None finds each subtitle in the history of Bazarr by its file path alone.',
            trim(preg_replace('/\s+/', ' ', (string) $row->item(0)?->nodeValue) ?? ''),
        );
        $kept = $xpath->query('//*[@id="connection-details-kept-row"]//p[contains(@class, "modal-form-desc")][1]');
        self::assertNotFalse($kept);
        self::assertStringStartsWith('The connection keeps this much of what', trim(preg_replace('/\s+/', ' ', (string) $kept->item(0)?->nodeValue) ?? ''));

        self::assertSame(1, preg_match('~id="connection-dialog-data">(.*?)</script>~s', $html, $block));
        $data = json_decode($block[1] ?? '', true);
        self::assertIsArray($data);
        foreach (['scanRequestOptions' => ['radarr', 'sonarr', 'lidarr', 'plex', 'jellyfin', 'emby'], 'detailsKeptOptions' => ['themoviedb', 'thetvdb']] as $name => $types) {
            self::assertIsArray($data[$name] ?? null, $name);
            self::assertEqualsCanonicalizing($types, array_keys($data[$name]), $name);
            foreach ($data[$name] as $type => $options) {
                self::assertIsArray($options);
                foreach ($options as $option) {
                    self::assertIsArray($option);
                    self::assertNotSame('', $option['description'] ?? '', $name . ' of ' . $type);
                }
            }
        }
    }

    /**
     * Turning Detailed on marks every title for a new fetch within the refresh's spread and leaves the
     * day it was fetched as it is, so the setting's description names the days the new fetches take
     * and says nothing of a moved date.
     */
    public function testDetailsToKeepSaysTurningDetailedOnFillsInTheDetailsInTheBackground(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/connections.php', $this->payload()));
        $text = '';
        foreach ($xpath->query('//*[@id="connection-details-kept-row"]//p[contains(@class, "modal-form-desc")]') ?: [] as $line) {
            $text .= ' ' . preg_replace('/\s+/', ' ', $line instanceof \DOMElement ? $line->textContent : '');
        }

        self::assertStringContainsString(
            'Choosing Detailed later fills in the details in the background, and choosing Standard again deletes them.',
            $text,
        );
        self::assertStringNotContainsString('Last Fetched', $text);
    }

    /**
     * A metadata provider sits in its own group after the media servers, shows its fixed API URL as
     * its address, binds to no path and offers no path mapping.
     */
    public function testAMetadataProviderRowShowsItsFixedUrlAndNoMappings(): void
    {
        $payload = $this->payload();
        self::assertIsArray($payload['connections']);
        $payload['connections'][] = ['id' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb', 'enabled' => true, 'address' => '', 'port' => 443];
        $html = $this->renderer->render('pages/settings/connections.php', $payload);
        $xpath = $this->xpath($html);

        $groups = [];
        foreach ($xpath->query('//tr[@class="data-table__group"]/th') ?: [] as $th) {
            $groups[] = $th instanceof \DOMElement ? trim($th->textContent) : '';
        }
        self::assertSame(['Media Managers', 'Media Servers', 'Metadata Providers', 'Encoders'], $groups);
        $row = '//tr[@data-connection-id="tmdb"]';
        self::assertSame(1, $this->nodeCount($xpath, $row . '//span[contains(@class, "connection-address")][normalize-space()="https://api.themoviedb.org/3"]'));
        self::assertSame(0, $this->nodeCount($xpath, $row . '//*[@data-manage-path-mappings]'));
        self::assertSame(0, $this->nodeCount($xpath, $row . '//*[contains(@data-connection-actions, "path-mappings")]'));
        self::assertSame(0, $this->nodeCount($xpath, $row . '//*[normalize-space()="Not bound"]'));
        self::assertStringContainsString('1 metadata provider', $html);
        self::assertStringContainsString('"themoviedb":{"label":"TMDB","needs_own_key":', $html);
    }

    public function testTheTableGroupsTheRowsByRoleInOrder(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/connections.php', $this->payload()));

        $groups = [];
        foreach ($xpath->query('//tr[@class="data-table__group"]/th') ?: [] as $th) {
            $groups[] = $th instanceof \DOMElement ? trim($th->textContent) : '';
        }
        self::assertSame(['Media Managers', 'Media Servers', 'Encoders'], $groups);
        self::assertSame(0, $this->nodeCount($xpath, '//*[contains(@class, "connections-group-caption")]'));

        $ids = [];
        foreach ($xpath->query('//tr[contains(@class, "connection-row")]') ?: [] as $row) {
            $ids[] = $row instanceof \DOMElement ? $row->getAttribute('data-connection-id') : '';
        }
        self::assertSame(['sonarr_main', 'radarr_main', 'plex_main', 'tdarr_main'], $ids);
        self::assertSame(1, $this->nodeCount($xpath, '//tr[@class="data-table__group"]/th[@colspan="8"][@scope="colgroup"][contains(normalize-space(), "Media Managers")]'));
    }

    public function testARowStatesItsIdentityBindingRankAndStatus(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/connections.php', $this->payload()));

        $sonarr = '//tr[@data-connection-id="sonarr_main"]';
        self::assertSame(1, $this->nodeCount($xpath, $sonarr . '//span[contains(@class, "connection-row-name")][@data-conn-id="sonarr_main"][@data-conn-type="sonarr"][@data-conn-has-api-key="1"][@data-conn-scan-requests="all"]'));
        self::assertSame(0, $this->nodeCount($xpath, $sonarr . '//*[@data-conn-api-key]'));
        self::assertSame(1, $this->nodeCount($xpath, $sonarr . '//span[contains(@class, "settings-mark")]/span[@data-logo="sonarr"]'));
        self::assertSame(1, $this->nodeCount($xpath, $sonarr . '//span[contains(@class, "connection-identity-type") and normalize-space()="Sonarr"]'));
        self::assertSame(0, $this->nodeCount($xpath, $sonarr . '//span[contains(@class, "connection-identity-id")]'));
        self::assertSame(1, $this->nodeCount($xpath, $sonarr . '//span[contains(@class, "connection-address") and normalize-space()="http://media-server.example.com:8989"]'));
        self::assertSame(1, $this->nodeCount($xpath, $sonarr . '//td[contains(@class, "connections-list-bound") and normalize-space()="2 paths"]'));
        self::assertSame(1, $this->nodeCount($xpath, $sonarr . '//button[@data-manage-path-mappings]/span[@data-path-mapping-summary and normalize-space()="1 rule"]'));
        self::assertSame(1, $this->nodeCount($xpath, $sonarr . '//span[@data-tooltip="Scan requests" and normalize-space()="All Changes"]'));
        self::assertSame(1, $this->nodeCount($xpath, $sonarr . '//a[contains(@class, "connection-rank")][normalize-space()="#1"][@href="/settings/metadata?setting=metadata.source_precedence#metadata-priority"]'));
        self::assertSame(1, $this->nodeCount($xpath, $sonarr . '//a[contains(@class, "connection-rank")][starts-with(@data-tooltip, "Sonarr is #1 in Metadata Priority")]'));
        self::assertSame(1, $this->nodeCount($xpath, $sonarr . '//span[contains(@class, "badge--accent") and contains(normalize-space(), "Enabled")]'));
        self::assertSame(1, $this->nodeCount($xpath, $sonarr . '//td[contains(@class, "data-table__actions")]/button[@data-connection-edit]'));
        self::assertSame(1, $this->nodeCount($xpath, $sonarr . '//td[contains(@class, "data-table__actions")]/div[contains(@class, "connection-actions-combo")][@data-connection-actions]'));

        // A media server counts only the paths that name it, and a disabled one reads
        // as Disabled. Tdarr contributes nothing to metadata.
        $plex = '//tr[@data-connection-id="plex_main"]';
        self::assertSame(1, $this->nodeCount($xpath, $plex . '[contains(@class, "is-disabled")]'));
        self::assertSame(1, $this->nodeCount($xpath, $plex . '//span[contains(@class, "badge--muted") and normalize-space()="Disabled"]'));
        self::assertSame(1, $this->nodeCount($xpath, $plex . '//td[contains(@class, "connections-list-bound") and normalize-space()="1 path"]'));
        self::assertSame(1, $this->nodeCount($xpath, $plex . '//span[@data-path-mapping-summary and normalize-space()="None"]'));

        $tdarr = '//tr[@data-connection-id="tdarr_main"]';
        self::assertSame(1, $this->nodeCount(
            $xpath,
            $tdarr . '//span[contains(@class, "settings-mark")]/span[@data-logo="tdarr"]',
        ));
        self::assertSame(0, $this->nodeCount($xpath, $tdarr . '//*[contains(@class, "connection-rank")]'));
        self::assertSame(0, $this->nodeCount($xpath, $tdarr . '//span[contains(@class, "connection-update")]'));
        self::assertSame(1, $this->nodeCount($xpath, '//tr[@data-connection-id="radarr_main"]//td[contains(@class, "connections-list-bound")]/span[normalize-space()="Not bound"]'));
    }

    /**
     * When the library paths could not be read, the Bound To cell of a media manager and a media
     * server says so, as a Not checked row on the Status page does, rather than Not bound, which
     * reads as a finding. A row that binds to no path keeps its dash.
     */
    public function testBoundToSaysItCouldNotReadTheLibraryPathsWhenTheyWereNot(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/connections.php', ['libraries' => [], 'libraries_unread' => true] + $this->payload()));

        foreach (['sonarr_main', 'plex_main', 'radarr_main'] as $id) {
            $cell = '//tr[@data-connection-id="' . $id . '"]//td[contains(@class, "connections-list-bound")]';
            self::assertSame('Could not read', Cast::toString($xpath->evaluate('normalize-space(' . $cell . ')')), $id);
            self::assertSame(1, $this->nodeCount($xpath, $cell . '//*[starts-with(@data-tooltip, "Tabularr could not read the library paths. The Settings")][contains(@data-tooltip, "Events page shows why.")]'), $id);
        }
        self::assertSame(0, $this->nodeCount($xpath, '//td[contains(@class, "connections-list-bound")]//*[normalize-space()="Not bound"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//tr[@data-connection-id="tdarr_main"]//td[contains(@class, "connections-list-bound")]/span[contains(@class, "data-table__none")]'), 'Tdarr binds to no path, so it keeps its dash.');
    }

    /**
     * The column is named Priority, and the section says what it counts, because the list it
     * counts in holds sources that are not connections and gives several connections one place.
     */
    public function testThePriorityColumnSaysWhatItCounts(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/connections.php', $this->payload()));

        self::assertSame(1, $this->nodeCount($xpath, '//table//th[normalize-space()="Priority"]'));
        self::assertSame(0, $this->nodeCount($xpath, '//table//th[normalize-space()="Rank"]'));
        self::assertStringContainsString(
            "Priority is the connection's place in Metadata Priority on the Metadata page, which also lists sources that are not connections, such as NFO files.",
            Cast::toString($xpath->evaluate('normalize-space(//section[@id="connections"])')),
        );
    }

    /** A row's rank is its place in the Metadata Priority list, which skips a source with no usable connection. */
    public function testARowsRankIsItsPlaceInThePriorityList(): void
    {
        $payload = $this->payload();
        $payload['metadata_precedence'] = MetadataSource::fromValues(['plex', 'servarr', 'mediainfo']);
        $payload['metadata_source_counts'] = ['servarr' => 2];
        $xpath = $this->xpath($this->renderer->render('pages/settings/connections.php', $payload));

        $metadata = $this->xpath($this->renderer->render('pages/settings/metadata.php', $payload));

        self::assertSame('#1', $xpath->evaluate('normalize-space(//tr[@data-connection-id="sonarr_main"]//a[contains(@class, "connection-rank")])'));
        self::assertSame('1', $metadata->evaluate('string(//ol[@id="metadata-priority-list"]/li[@data-metadata-source="servarr"]//span[@data-metadata-rank])'));
        self::assertSame(0, $this->nodeCount($xpath, '//tr[@data-connection-id="plex_main"]//*[contains(@class, "connection-rank")]'), 'A disabled server is not listed.');
    }

    /**
     * The kind picker of Add Connection fills the dialog with each kind's tiles, and a tile's note
     * follows one rule across the pickers: it names what a media manager holds, and no other tile
     * has one, because the form after it says whether a key is needed.
     */
    public function testTheKindPickerFillsTheDialogAndOnlyManagersCarryANote(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/connections.php', $this->payload()));
        $picker = '//div[@id="connection-kind-picker"]';

        self::assertSame(1, $this->nodeCount($xpath, $picker . '[contains(concat(" ", @class, " "), " kind-picker--fill ")]'));
        $note = static fn(string $service): string => $picker . '//button[contains(@class, "service-tile")][@data-service="' . $service . '"]/span[@class="service-tile__note"]';
        self::assertSame('Movies', $xpath->evaluate('string(' . $note('radarr') . ')'));
        self::assertSame('Series', $xpath->evaluate('string(' . $note('sonarr') . ')'));
        foreach (['tdarr', 'unmanic', 'fileflows', 'plex', 'jellyfin', 'emby', 'tmdb', 'tvdb'] as $service) {
            self::assertSame(0, $this->nodeCount($xpath, $note($service)), $service);
        }
    }

    public function testAnEmptyTableIsACaption(): void
    {
        $html = $this->renderer->render('pages/settings/connections.php', ['libraries' => [], 'connections' => [], 'metadata_precedence' => MetadataSource::cases(), 'metadata_source_counts' => []]);
        $xpath = $this->xpath($html);

        self::assertSame(0, $this->nodeCount($xpath, '//table'));
        self::assertSame(1, $this->nodeCount($xpath, '//*[@id="connection-list"]/p[@class="data-table-caption"]'));
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'libraries'              => [
                ['id' => 1, 'config_key' => 'tv', 'name' => 'TV', 'paths' => [
                    ['path' => '/media/tv', 'media_type' => 'series', 'connection_config_key' => 'sonarr_main', 'media_servers' => ['plex_main']],
                ]],
                ['id' => 2, 'config_key' => 'anime', 'name' => 'Anime', 'paths' => [
                    ['path' => '/media/anime', 'media_type' => 'series', 'connection_config_key' => 'sonarr_main', 'media_servers' => []],
                    ['path' => '/media/anime-dub', 'media_type' => 'series'],
                ]],
            ],
            'connections'            => [
                ['id' => 'plex_main', 'name' => 'Plex Main', 'type' => 'plex', 'enabled' => false, 'address' => 'media-server.example.com', 'port' => 32400, 'path_mappings' => []],
                ['id' => 'sonarr_main', 'name' => 'Sonarr Main', 'type' => 'sonarr', 'enabled' => true, 'address' => 'media-server.example.com', 'port' => 8989, 'has_api_key' => true, 'scan_requests' => 'all', 'path_mappings' => [['local' => '/media', 'remote' => '/data']]],
                ['id' => 'tdarr_main', 'name' => 'Tdarr', 'type' => 'tdarr', 'enabled' => true, 'address' => 'localhost', 'port' => 8265],
                ['id' => 'radarr_main', 'name' => 'Radarr Main', 'type' => 'radarr', 'enabled' => true, 'address' => 'media-server.example.com', 'port' => 7878],
            ],
            'metadata_precedence'    => [MetadataSource::from('servarr'), MetadataSource::from('plex'), MetadataSource::from('jellyfin'), MetadataSource::from('emby'), MetadataSource::from('mediainfo')],
            'metadata_source_counts' => ['servarr' => 2, 'plex' => 1],
        ];
    }

    /**
     * The payload with these connections after the ones it holds.
     *
     * @param list<array<string, mixed>> $extra
     * @return array<string, mixed>
     */
    private function withConnections(array $extra): array
    {
        $payload = $this->payload();
        $connections = $payload['connections'];
        self::assertIsArray($connections);
        $payload['connections'] = [...$connections, ...$extra];

        return $payload;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<!DOCTYPE html><html><body>' . $html . '</body></html>');
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    private function nodeCount(DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);

        return $nodes === false ? 0 : $nodes->length;
    }
}
