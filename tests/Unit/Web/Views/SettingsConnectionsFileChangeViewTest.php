<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Web\Presenters\ConnectionChangeHelp;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The connection dialog and cards share the catalog's scan request choices. */
final class SettingsConnectionsFileChangeViewTest extends TestCase
{
    public function testMediaServerSelectUsesAllThreeChoiceNames(): void
    {
        $html = $this->renderPage();
        if (preg_match("/id=\"connection-scan-requests\" data-combo=\"(.*?)\"/s", $html, $matches) !== 1) {
            self::fail('The Scan Requests combobox must carry its declared options.');
        }
        $combo = json_decode(html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8'), true);
        self::assertIsArray($combo);
        self::assertSame([
            ['value' => 'off', 'label' => 'Off'],
            ['value' => 'app', 'label' => "Tabularr's Changes"],
            ['value' => 'all', 'label' => 'All Changes'],
        ], $combo['options']);
        self::assertSame(['plex', 'jellyfin', 'emby'], $this->dialogData($html)['mediaServerTypes'] ?? null);
        self::assertStringNotContainsString('follow_up_reads', $html, 'Follow-up reads have no control in the dialog.');
        self::assertSame(['unmanic'], $this->dialogData($html)['keylessTypes'] ?? null);
        self::assertStringContainsString('id="connection-api-key-row"', $html);
        self::assertSame('off', $this->emittedDefaults($html)['plex']);
    }

    public function testThePageHandsTheBrowserTheCatalogsScanRequestDefaults(): void
    {
        $html = $this->renderPage();

        self::assertSame(
            ConnectionTypeCatalog::scanRequestDefaults(),
            $this->emittedDefaults($html),
        );
    }

    /**
     * The dialog names the service in the Scan Requests label and help, says what a request
     * does before the choices, and has no Follow-Up Reads row, which offered no choice.
     */
    public function testScanRequestsNameTheServiceAndLeadWithTheEffect(): void
    {
        $html = $this->renderPage();

        self::assertStringContainsString('<label class="modal-form-label" for="connection-scan-requests-input"><span data-connection-type-label></span> Scan Requests</label>', $html);
        self::assertMatchesRegularExpression('/data-scan-requests-help="media_server">Asks <span data-connection-type-label><\/span> to scan a folder when its files change/', $html);
        self::assertMatchesRegularExpression('/data-scan-requests-help="media_manager" hidden>Asks <span data-connection-type-label><\/span> to rescan a title/', $html);
        self::assertStringContainsString('reads each changed title again until', $html);
        self::assertStringNotContainsString('Follow-Up Reads', $html);
        self::assertStringNotContainsString('connection-follow-up-reads', $html);
        self::assertStringNotContainsString('when the scan changes videos, audio, or subtitles in 25 of its folders or fewer.</span>', $html);
    }

    /**
     * Each choice of Scan Requests says what it does in the open menu, in the words of the
     * chosen service: a media server is asked to scan a folder and a media manager to rescan a title.
     */
    public function testScanRequestsDescribeEveryChoiceForEachService(): void
    {
        $data = $this->dialogData($this->renderPage())['scanRequestOptions'] ?? null;
        self::assertIsArray($data);

        self::assertSame([
            ['value' => 'off', 'label' => 'Off', 'description' => 'Asks for no scan, so Plex shows a change only after a scan of its own.'],
            ['value' => 'app', 'label' => "Tabularr's Changes", 'description' => 'Covers moves, renames, deletes, and task output.'],
            ['value' => 'all', 'label' => 'All Changes', 'description' => 'Also covers the changes from outside Tabularr that a library scan finds, when the scan changes videos, audio, or subtitles in 25 of its folders or fewer.'],
        ], $data['plex'] ?? null);
        self::assertSame([
            ['value' => 'off', 'label' => 'Off', 'description' => 'Asks for no rescan, so Sonarr finds a change only when it rescans the title itself.'],
            ['value' => 'app', 'label' => "Tabularr's Changes", 'description' => 'Covers moves, renames, deletes, task output, folder path updates, and trashed files.'],
            ['value' => 'all', 'label' => 'All Changes', 'description' => 'Also covers changed files a library scan finds that Sonarr has not listed.'],
        ], $data['sonarr'] ?? null);
        self::assertSame(array_keys(ConnectionTypeCatalog::scanRequestDefaults()), array_keys($data));
    }

    /** Base URL Path's help names the service and an example the script fills per type. */
    public function testBaseUrlPathHelpCarriesThePerServiceExample(): void
    {
        $html = $this->renderPage();

        self::assertStringContainsString('data-network-field data-base-path-field', $html);
        self::assertStringContainsString('Fill this in only when you open <span data-connection-type-label></span> at an address like <code data-connection-base-path-example></code>. Most setups leave it blank.', $html);
        self::assertSame(ConnectionTypeCatalog::basePathExamples(), $this->dialogData($html)['basePathExamples'] ?? null);
        self::assertStringNotContainsString('leading slash', $html);
    }

    /** The library paths step asks a question and says what checking a folder does. */
    public function testTheLibraryPathsStepSaysWhatCheckingAFolderDoes(): void
    {
        $html = $this->renderPage();

        self::assertStringContainsString("For the folders you check, Tabularr shows <span data-connection-type-label></span>'s posters and metadata", $html);
        self::assertStringNotContainsString('watch status', $html);
        self::assertStringNotContainsString('watch state', $html);
        self::assertStringContainsString('<span data-library-paths-scans hidden>', $html);
        self::assertStringContainsString('already has are checked.', $html);
    }

    /** Each change is a row of its own with one switch, off and left out of the form until its service is chosen. */
    public function testTheDialogHasABoxForEveryChangeAConnectionPermits(): void
    {
        $html = $this->renderPage();

        self::assertStringContainsString('<span><span data-connection-type-label></span> Permissions</span>', $html, 'The heading names permissions, not changes.');
        self::assertStringContainsString('Tabularr changes nothing in <span data-connection-type-label></span> until you allow it here.', $html);

        self::assertSame(['emby' => ['watch_history', 'episode_orders', 'metadata_locks'], 'jellyfin' => ['watch_history', 'episode_orders', 'metadata_locks'], 'plex' => ['watch_history', 'episode_orders', 'library_agents', 'metadata_locks'], 'radarr' => ['file_qualities', 'release_profiles'], 'sonarr' => ['file_qualities', 'release_profiles']], $this->dialogData($html)['changes'] ?? null);
        foreach (ConnectionChange::cases() as $change) {
            $id = 'connection-change-' . $change->value;
            self::assertStringContainsString('<div class="field modal-form-row modal-form-row--check modal-form-row--switch" data-connection-change="' . $change->value . '" hidden>', $html);
            self::assertStringContainsString('<span class="modal-form-label" id="' . $id . '-label">' . $change->label() . '</span>', $html);
            self::assertStringContainsString('<p class="modal-form-desc" id="' . $id . '-help">' . ConnectionChangeHelp::sentenceHtml($change) . '</p>', $html);
            self::assertStringContainsString('<input type="hidden" name="' . $change->field() . '" value="0" disabled>', $html);
            self::assertStringContainsString('<input type="checkbox" role="switch" name="' . $change->field() . '" value="1" disabled aria-labelledby="' . $id . '-label" aria-describedby="' . $id . '-help">', $html);
        }
        self::assertStringContainsString('data-conn-allowed-changes="watch_history"', $this->renderCard(['type' => 'plex', 'allowed_changes' => ['watch_history']]));
        self::assertStringNotContainsString('data-conn-allowed-changes', $this->renderCard(['type' => 'plex']));
        self::assertStringNotContainsString('data-conn-allowed-changes', $this->renderCard(['type' => 'sonarr', 'allowed_changes' => ['watch_history']]));
    }

    /** Tdarr honors no such flag, so it is absent from the map rather than present as false. */
    public function testTheEmittedMapOffersNoAnswerForTdarr(): void
    {
        self::assertArrayNotHasKey('tdarr', $this->emittedDefaults($this->renderPage()));
    }

    public function testEveryServarrCardStatesItsScanRequestChoice(): void
    {
        foreach (['sonarr', 'radarr', 'lidarr'] as $type) {
            foreach (\App\Connections\Registry\ScanRequests::cases() as $choice) {
                $html = $this->renderCard(['type' => $type, 'scan_requests' => $choice->value]);
                self::assertStringContainsString('data-tooltip="Scan requests">' . htmlspecialchars($choice->label(), ENT_QUOTES, 'UTF-8'), $html);
                self::assertStringContainsString('data-conn-scan-requests="' . $choice->value . '"', $html);
                self::assertStringNotContainsString('notify-on-changes', $html);
                self::assertStringNotContainsString('data-conn-follow-up-reads', $html);
            }
        }
    }

    public function testACardWithNoStoredAnswerShowsTheTypeDefault(): void
    {
        self::assertStringContainsString('data-tooltip="Scan requests">All Changes', $this->renderCard(['type' => 'sonarr']));
        self::assertStringContainsString('data-tooltip="Scan requests">Off', $this->renderCard(['type' => 'plex']));
    }

    public function testATdarrCardCarriesNoScanChoice(): void
    {
        self::assertStringNotContainsString('data-conn-scan-requests', $this->renderCard(['type' => 'tdarr']));
    }

    /** An unchosen type renders as empty without a PHP warning or another app's identity. */
    public function testARowWithAnEmptyOrMissingTypeRendersWithoutWarnings(): void
    {
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_WARNING | E_NOTICE);
        try {
            foreach ([[], ['type' => '']] as $connection) {
                $html = $this->renderCard($connection);

                self::assertStringContainsString('data-conn-type=""', $html);
                self::assertStringContainsString('Main', $html);
                self::assertStringNotContainsString('Sonarr', $html);
            }
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $warnings);
    }

    /**
     * The emitted map, decoded back out of the page.
     *
     * @return array<string, string>
     */
    private function emittedDefaults(string $html): array
    {
        $defaults = $this->dialogData($html)['scanRequestDefaults'] ?? null;
        self::assertIsArray($defaults);

        /** @var array<string, string> $defaults */
        return $defaults;
    }

    /**
     * The dialog's JSON block, decoded back out of the page.
     *
     * @return array<string, mixed>
     */
    private function dialogData(string $html): array
    {
        if (preg_match('#<script[^>]*id="connection-dialog-data">(.*?)</script>#s', $html, $matches) !== 1) {
            self::fail('The page must carry the dialog data block.');
        }
        $decoded = json_decode($matches[1], true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** Tabularr asks Plex for no metadata refresh of a library, so the permission names none. */
    public function testTheLibraryAgentPermissionSaysOnlyThatTheAgentChanges(): void
    {
        self::assertSame(
            'Lets Add to Plex, in Settings → Metadata, give the libraries you check another agent.',
            str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags(ConnectionChangeHelp::sentenceHtml(ConnectionChange::LibraryAgents)), ENT_QUOTES, 'UTF-8')),
        );
    }

    private function renderPage(): string
    {
        return $this->renderer()->render('pages/settings/connections.php', [
            'libraries'   => [],
            'connections' => [],
            'sync_status' => [],
        ]);
    }

    /** @param array<string, mixed> $connection */
    private function renderCard(array $connection): string
    {
        return $this->renderer()->render('partials/settings/connections/table.php', [
            'connections' => [[
                'id'      => 'conn',
                'name'    => 'Main',
                'address' => 'localhost',
                ...$connection,
            ]],
            'metadata_precedence' => [],
        ]);
    }

    private function renderer(): ViewRenderer
    {
        return new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
    }
}
