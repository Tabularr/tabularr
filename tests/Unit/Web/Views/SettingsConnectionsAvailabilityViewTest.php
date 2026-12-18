<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionDataClear;
use App\Connections\Registry\ConnectionDataClearReason;
use App\Connections\Registry\ConnectionOutage;
use App\Core\Utils\DateFormatter;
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
        self::assertStringContainsString('<span><bdi>Gone Sonarr</bdi></span>', $html);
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
