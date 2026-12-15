<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Library\TitleTags\Sync\TagNameSmartCaseConverter;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Library\TitleTags\Sync\TagSyncPlan;
use App\Library\TitleTags\Sync\TagSyncSettings;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\TagSyncDialogPresenter;
use App\Web\Query\TagConnectionSummary;
use App\Web\Query\TagPageSummary;
use App\Web\Query\TagViewPage;
use App\Web\Query\TagViewRemoteRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Web\CheckedViewRenderer;

/** The connection's tag noun reaches its cards, panes and sync dialog without changing today's text. */
final class TagConnectionWordingViewTest extends TestCase
{
    #[DataProvider('shippedTypes')]
    public function testTodaysRenderedWording(string $type, string $app, string $noun, string $plural, bool $librarySync): void
    {
        $this->assertWording($type, $app, $noun, $plural, $librarySync);
    }

    /** @return iterable<string, array{string, string, string, string, bool}> */
    public static function shippedTypes(): iterable
    {
        yield 'Plex' => ['plex', 'Plex', 'label', 'labels', true];
        yield 'Sonarr' => ['sonarr', 'Sonarr', 'tag', 'tags', false];
        yield 'Radarr' => ['radarr', 'Radarr', 'tag', 'tags', false];
        yield 'Lidarr' => ['lidarr', 'Lidarr', 'tag', 'tags', false];
    }

    public function testAFakeTypeSuppliesItsOwnNounEverywhere(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakewording', ConnectionRole::MediaServer, 'Fake Wording', 9100, null, ScanRequests::Off, tagNoun: 'keyword'),
        ];
        try {
            ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeConnectionModule::class]);
            self::assertSame('keyword', ConnectionTypeCatalog::tagNoun('fakewording'));
            foreach ([0, 2, -1] as $count) {
                self::assertSame('keywords', ConnectionTypeCatalog::tagNoun('fakewording', $count));
            }
            $this->assertWording('fakewording', 'Fake Wording', 'keyword', 'keywords', true);
        } finally {
            FakeConnectionModule::$descriptors = [];
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testAnUnknownTypeUsesTag(): void
    {
        self::assertSame('tag', ConnectionTypeCatalog::tagNoun(''));
        self::assertSame('tags', ConnectionTypeCatalog::tagNoun('unknown', 0));
    }

    /** The linked tags of an Off connection keep syncing, so its card names a failed sync as any other card does. */
    public function testAnOffCardShowsTheFailedSyncOfItsLinkedTags(): void
    {
        $card = fn(int $links, ?string $error): string => (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/tags/apps.php', [
            'summary' => new TagPageSummary(0, 0, 0, 0, 0, [], [], 0, [new TagConnectionSummary(1, 'Sonarr', 'sonarr', TagSyncMode::Off, '2026-11-23 00:00:00', $error, 5, $links, null, null)], 0, 0, 0),
        ]);

        self::assertStringContainsString('Sonarr refused the API key.</p>', $card(2, 'Sonarr refused the API key.'));
        self::assertStringContainsString('ttag-sync-app--error', $card(2, 'Sonarr refused the API key.'));
        self::assertStringContainsString('Last sync failed', $card(2, 'Sonarr refused the API key.'));
        self::assertStringNotContainsString('ttag-sync-app-error', $card(0, 'Sonarr refused the API key.'));
        self::assertStringNotContainsString('ttag-sync-app-error', $card(2, null));
    }

    /** A card counts the app's own tags that are linked, not the links whose tag the app lacks. */
    public function testACardCountsOnlyTheLinkedTagsTheAppHas(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/tags/apps.php', [
            'summary' => new TagPageSummary(0, 0, 0, 0, 0, [], [], 0, [new TagConnectionSummary(1, 'Radarr', 'radarr', TagSyncMode::Automatic, null, null, 2, 3, null, null, 1)], 0, 0, 0),
        ]);

        self::assertStringContainsString('<span class="ttag-sync-app-count">1 of 2 tags</span>', $html);
    }

    /**
     * Deleted in says, for an app that keys its tags by number, that it applies to a name made
     * again under a new number and that a number gone outright stops its link instead. A media
     * server keys its labels by name, so its text says neither.
     */
    public function testDeletedInSaysWhenAnAppThatNumbersItsTagsCountsATagAsDeleted(): void
    {
        $dialog = fn(string $type, string $name): string => (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/tags/sync-dialog.php', [
            'connection' => new TagSyncConnection(1, $name, $type, TagSyncSettings::defaults(1)), 'linkCount' => 1,
            'membershipComesFromLibrarySync' => false, 'live' => [], 'intervals' => [360], 'csrfToken' => 'token',
        ]);
        $numbered = 'made a tag of the same name again under a new number';
        $gone = 'A tag number that Radarr no longer has at all stops its link instead';

        self::assertStringContainsString($numbered, $dialog('radarr', 'Radarr'));
        self::assertStringContainsString($gone, $dialog('radarr', 'Radarr'));
        self::assertStringNotContainsString($numbered, $dialog('plex', 'Plex'));
        // A link that goes leaves every title with the tag (decision 4), unless Delete the Tag deletes it.
        foreach (['radarr' => 'Radarr', 'plex' => 'Plex'] as $type => $name) {
            self::assertStringContainsString('The link is removed, and the titles keep the tag unless', $dialog($type, $name));
            self::assertStringNotContainsString('titles lose the tag', $dialog($type, $name));
        }
    }

    /** The sync settings a card opens show the state the card shows. */
    public function testTheSyncDialogShowsTheStateOfItsCard(): void
    {
        $settings = TagSyncSettings::fromRow([
            'connection_id' => 1, 'sync_kind' => 'off', 'direction_kind' => 'pull', 'schedule_kind' => 'with_app',
            'scope_kind' => 'all', 'remote_delete_kind' => 'archive', 'last_error' => 'Sonarr refused the API key.',
        ], TagSyncSettings::defaults(1)->filters);
        $dialog = fn(int $links): string => (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/tags/sync-dialog.php', [
            'connection' => new TagSyncConnection(1, 'Sonarr', 'sonarr', $settings), 'linkCount' => $links,
            'membershipComesFromLibrarySync' => false, 'live' => [], 'intervals' => [360], 'csrfToken' => 'token',
        ]);
        $failed = StateDot::html(StateDotTone::forTagSync('error'));

        self::assertStringContainsString($failed, $dialog(1));
        self::assertStringNotContainsString($failed, $dialog(0));
    }

    /** Every string that chooses a remote tag noun is rendered with singular and plural counts. */
    private function assertWording(string $type, string $app, string $noun, string $plural, bool $librarySync): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $settings = TagSyncSettings::defaults(1);
        $connection = new TagSyncConnection(1, $app, $type, $settings);
        $presenter = new TagSyncDialogPresenter(new TagNameSmartCaseConverter());

        foreach ([1 => $noun, 2 => $plural] as $count => $word) {
            $card = new TagConnectionSummary(1, $app, $type, TagSyncMode::Off, null, null, $count, 0, null, null);
            self::assertSame($word, $card->tagNoun($count));
            $summary = new TagPageSummary(0, 0, 0, 0, 0, [], [], 0, [$card], 0, 0, 0);
            $html = $renderer->render('partials/settings/tags/apps.php', ['summary' => $summary]);
            self::assertStringContainsString('<span class="ttag-sync-app-count">' . $count . ' ' . $word . '</span>', $html);

            $plan = TagSyncPlan::of($connection, $settings, true, []);
            $live = ['summary' => $presenter->summary($plan, $count, $count), 'connection' => $connection];
            $html = $renderer->render('partials/settings/tags/sync-live.php', ['live' => $live, 'part' => 'summary']);
            self::assertStringContainsString('Off imports nothing new, and the ' . $count . ' ' . $word . ' linked keep syncing.', $html);

            $html = $renderer->render('partials/settings/tags/pane-app.php', [
                'connection' => $connection,
                'rows' => new TagViewPage([], 0, 1, 50, ['all' => $count, 'imported' => 0]),
                'state' => 'all',
                'query' => ['view' => 'app:1'],
                'activeSort' => 'remote', 'activeDir' => 'asc', 'sortChanged' => false,
            ]);
            self::assertStringContainsString($count . '&nbsp;' . $word . ' in ' . $app . ', none linked here.', $html);
            self::assertStringContainsString('<p class="data-table-caption">' . $app . ' has no ' . $plural . '.</p>', $html);
        }

        $settings = TagSyncSettings::fromRow([
            'connection_id' => 1, 'sync_kind' => 'automatic', 'direction_kind' => 'pull',
            'schedule_kind' => 'with_app', 'scope_kind' => 'all', 'remote_delete_kind' => 'archive',
        ], $settings->filters);
        $connection = new TagSyncConnection(1, $app, $type, $settings);
        foreach ([TagSyncMode::Automatic, TagSyncMode::Review] as $mode) {
            $modeSettings = TagSyncSettings::fromRow([
                'connection_id' => 1, 'sync_kind' => $mode->value, 'direction_kind' => 'pull',
                'schedule_kind' => 'with_app', 'scope_kind' => 'all', 'remote_delete_kind' => 'archive',
            ], $settings->filters);
            $modeConnection = new TagSyncConnection(1, $app, $type, $modeSettings);
            $plan = TagSyncPlan::of($modeConnection, $modeSettings, true, []);
            $summary = $presenter->summary($plan, 2, 1);
            $html = $renderer->render('partials/settings/tags/sync-live.php', ['live' => ['summary' => $summary], 'part' => 'summary']);
            $expected = $mode === TagSyncMode::Automatic
                ? 'Imports 0 new ' . $plural . ', and 1 of 2 ' . $plural . ' is linked already.'
                : 'Lists 0 new ' . $plural . ' for review, and 1 of 2 ' . $plural . ' is linked already.';
            self::assertStringContainsString($expected, $html);

            $card = new TagConnectionSummary(1, $app, $type, $mode, null, null, 2, 1, 0, null);
            $pageSummary = new TagPageSummary(0, 0, 0, 0, 0, [], [], 0, [$card], 0, 0, 0);
            $html = $renderer->render('partials/settings/tags/apps.php', ['summary' => $pageSummary]);
            self::assertStringContainsString('<span class="ttag-sync-app-count">1 of 2 ' . $plural . '</span>', $html);
        }
        $data = [
            'connection' => $connection, 'rows' => new TagViewPage([], 0, 1, 50),
            'view' => 'app:1', 'kind' => 'app', 'query' => ['view' => 'app:1'],
            'activeSort' => 'remote', 'activeDir' => 'asc', 'sortChanged' => false,
        ];
        foreach ([
            ['imported', '', 'No ' . $app . ' ' . $noun . ' is linked here yet.'],
            ['skipped', '', 'The sync leaves no ' . $app . ' ' . $noun . ' out.'],
            ['all', '', $app . ' has no ' . $plural . '.'],
            ['all', 'missing', 'No ' . $app . ' ' . $noun . ' matches the search.'],
        ] as [$state, $q, $expected]) {
            $html = $renderer->render('partials/settings/tags/pane.php', ['state' => $state, 'q' => $q] + $data);
            self::assertStringContainsString('placeholder="Find a ' . $app . ' ' . $noun . '"', $html);
            self::assertStringContainsString('<p class="data-table-caption">' . $expected . '</p>', $html);
        }

        $row = TagViewRemoteRow::imported(['connection_id' => 1, 'remote_key' => '7', 'remote_name' => 'Kids', 'tag_label' => 'Kids']);
        $html = $renderer->render('partials/settings/tags/pane-app.php', [
            'rows' => new TagViewPage([$row], 1, 1, 50), 'state' => 'imported',
        ] + $data);
        self::assertStringContainsString('>' . $app . ' ' . $noun . '<', $html);

        $html = $renderer->render('partials/settings/tags/sync-dialog.php', [
            'connection' => $connection, 'membershipComesFromLibrarySync' => $librarySync,
            'live' => [], 'intervals' => [360], 'csrfToken' => 'token',
        ]);
        $expected = $librarySync
            ? '<span class="option-name">With the ' . $app . ' Sync</span> <span class="option-lines__effect">is fresher, because only that sync reads which titles carry each ' . $noun . '.</span>'
            : '<span class="option-name">With the ' . $app . ' Sync</span> <span class="option-lines__effect">runs after a scan that refreshes titles from ' . $app . '.</span>';
        self::assertStringContainsString($expected, $html);
    }
}
