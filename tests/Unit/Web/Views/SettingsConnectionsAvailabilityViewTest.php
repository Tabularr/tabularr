<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClear;
use App\Connections\Registry\ConnectionDataClearReason;
use App\Connections\Registry\ConnectionDataCount;
use App\Connections\Registry\ConnectionDataKind;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\MissingConnection;
use App\Core\Utils\DateFormatter;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Status column of a connection row when the connection monitor holds it unavailable:
 * the badge, its title naming the latest failure, and the time it stopped answering, from the
 * same ledger Settings → Status reads. A connection whose data is being deleted, or that answers as
 * another server, says so in the same column.
 */
final class SettingsConnectionsAvailabilityViewTest extends TestCase
{
    public function testAnUnavailableConnectionShowsTheBadgeAndSinceWhen(): void
    {
        $html = $this->renderRow(true, ['conn' => new ConnectionOutage('2026-10-11 14:32:05', '')]);

        self::assertStringContainsString('data-connection-unavailable><span class="badge badge--warning"><span class="state-dot state-dot--warning" aria-hidden="true"></span>Unavailable</span>', $html);
        self::assertStringContainsString('Since <time datetime="2026-10-11T14:32:05Z"', $html);
        self::assertStringContainsString('>2026-10-11 14:32:05</time>', $html);
        self::assertStringNotContainsString('>Enabled<', $html);
    }

    public function testTheBadgeTitleIsTheLatestFailure(): void
    {
        $html = $this->renderRow(true, ['conn' => new ConnectionOutage('2026-10-11 14:32:05', 'Sonarr no longer serves API v3, the version this app uses.')]);

        self::assertStringContainsString('data-connection-unavailable data-tooltip="Sonarr no longer serves API v3, the version this app uses."><span', $html);
    }

    public function testAConnectionTheMonitorHoldsAvailableShowsEnabled(): void
    {
        $html = $this->renderRow(true, ['other' => new ConnectionOutage('2026-10-11 14:32:05', '')]);

        self::assertStringNotContainsString('data-connection-unavailable', $html);
        self::assertStringContainsString('Enabled', $html);
    }

    /** A disabled connection says so, whatever state the ledger still holds for it. */
    public function testADisabledConnectionShowsDisabled(): void
    {
        $html = $this->renderRow(false, ['conn' => new ConnectionOutage('2026-10-11 14:32:05', '')]);

        self::assertStringNotContainsString('data-connection-unavailable', $html);
        self::assertStringContainsString('Disabled', $html);
    }

    /** A connection whose data still goes is not usable: it takes no edit and no action, and shows how far it is. */
    public function testAClearingConnectionTakesNoAction(): void
    {
        $html = $this->renderRow(true, [], ['clearing' => ['conn' => $this->clear('conn', ConnectionDataClearReason::Cleared)], 'server_changed' => ['conn']]);

        self::assertStringContainsString('class="connection-row is-disabled"', $html);
        self::assertStringContainsString('data-connection-clearing="">Clearing 25%</span>', $html);
        self::assertStringNotContainsString('data-connection-edit', $html);
        self::assertStringNotContainsString('data-connection-actions', $html);
        self::assertStringNotContainsString('data-connection-server-changed', $html);
        self::assertStringNotContainsString('>Enabled<', $html);
    }

    public function testADeletedConnectionStaysListedUntilItsDataIsGone(): void
    {
        $html = $this->renderRow(true, [], ['deleting' => [$this->clear('gone', ConnectionDataClearReason::Deleted)]]);

        self::assertStringContainsString('data-connection-clearing="">Deleting 25%</span>', $html);
        self::assertStringContainsString('<span>Gone Sonarr</span>', $html);
        self::assertStringNotContainsString('data-connection-id="gone"', $html);
    }

    /** Clear Data is a danger row of the menu, on a disabled connection too, and not on one that supplies no data. */
    public function testTheMenuOffersClearData(): void
    {
        foreach ([true, false] as $enabled) {
            self::assertMatchesRegularExpression('/Clear Data[^}]*menu-item--danger/', html_entity_decode($this->renderRow($enabled, [])));
        }
        self::assertStringNotContainsString('Clear Data', $this->renderRow(true, [], type: 'tdarr'));
    }

    public function testAnotherServersAnswerIsMarked(): void
    {
        $html = $this->renderRow(true, [], ['server_changed' => ['conn']]);

        self::assertStringContainsString(' data-conn-server-changed ', $html);
        self::assertMatchesRegularExpression('/<button[^>]*data-connection-server-changed[^>]*><span class="badge badge--warning">Paused<\/span>/', $html);
        self::assertStringContainsString('data-connection-paused', $html);
        self::assertStringNotContainsString('data-connection-paused', $this->renderRow(true, [], ['server_changed' => ['other']]));
    }

    /** It is listed with what it holds, takes Add Again and Clear Data, and opens no edit. */
    public function testAMissingConnectionIsListedWithWhatItHolds(): void
    {
        $lost = new Connection('old@plex', 'Old <Plex>', 'plex', true, '10.0.0.5', 32400, true, '', '', 'https://plex.test');
        $html = $this->renderRow(true, [], ['missing' => [new MissingConnection(9, 'old@plex', $lost, [
            new ConnectionDataCount(ConnectionDataKind::Titles, 1234), new ConnectionDataCount(ConnectionDataKind::Labels, 2), new ConnectionDataCount(ConnectionDataKind::Credits, 7),
        ])]]);
        $row = substr($html, (int) strpos($html, 'data-connection-missing'));

        self::assertStringContainsString('data-connection-id="old@plex"', $row);
        self::assertStringContainsString('data-conn-id="old"', $row);
        self::assertStringContainsString('data-conn-port="32400"', $row);
        self::assertStringContainsString('Old &lt;Plex&gt;', $row);
        self::assertStringContainsString('Missing from config.json, so it is not used. Tabularr keeps what it supplied: 1,234 titles, 2 labels, and 7 cast and crew credits.', $row);
        self::assertStringContainsString('<span class="badge badge--warning">Missing</span>', $row);
        self::assertStringNotContainsString('connection-row-name', $row);
        self::assertStringNotContainsString('data-connection-edit', $row);
        $menu = html_entity_decode($row);
        self::assertStringContainsString('"label":"Add Again"', $menu);
        self::assertMatchesRegularExpression('/Clear Data[^}]*menu-item--danger/', $menu);
        self::assertStringNotContainsString('Delete Connection', $menu);
    }

    /** A page with nothing but a missing connection lists it rather than saying there is none. */
    public function testAPageWithOnlyAMissingConnectionListsIt(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/connections/table.php', [
            'connections' => [],
            'connection_data_states' => ['missing' => [new MissingConnection(9, 'old', new Connection('old', 'Old', 'sonarr', true, '', 0, false, '', '', ''), [])]],
        ]);

        self::assertStringNotContainsString('No connection yet', $html);
        self::assertStringContainsString('Missing from config.json, so it is not used.</td>', $html);
    }

    private function clear(string $key, ConnectionDataClearReason $reason): ConnectionDataClear
    {
        return new ConnectionDataClear(7, $key, 'Gone Sonarr', 'sonarr', $reason, 100, 25, '', $reason === ConnectionDataClearReason::Deleted);
    }

    /**
     * @param array<string, ConnectionOutage> $outages
     * @param array<string, mixed> $dataStates
     */
    private function renderRow(bool $enabled, array $outages, array $dataStates = [], string $type = 'sonarr'): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('dateFormatter', new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC'));

        return $renderer->render('partials/settings/connections/table.php', [
            'connections' => [[
                'id'      => 'conn',
                'name'    => 'Lab Sonarr',
                'type'    => $type,
                'enabled' => $enabled,
                'address' => 'localhost',
            ]],
            'connection_outages'  => $outages,
            'metadata_precedence' => [],
            'connection_data_states' => $dataStates + ['deleting' => [], 'clearing' => [], 'server_changed' => []],
        ]);
    }
}
