<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\MediaServer\EpisodeOrders\KeptOrderRead;
use App\MediaServer\EpisodeOrders\KeptOrderRepository;
use App\MediaServer\EpisodeOrders\MediaServerShowOrdersRegistry;
use App\MediaServer\EpisodeOrders\OrderServerFactory;
use App\MediaServer\EpisodeOrders\OrderTarget;
use App\MediaServer\Plexmatch\PlexmatchDisk;
use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchReaders;
use App\MediaServer\Plexmatch\PlexmatchRecord;
use App\MediaServer\Plexmatch\PlexmatchSeriesRepository;
use App\MediaServer\Plexmatch\PlexmatchSharedFolder;
use App\MediaServer\Plexmatch\PlexmatchState;
use App\MediaServer\Plexmatch\PlexmatchText;
use App\MediaServer\WatchHistory\WatchState;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\SetEpisodeOrderSystemTask;
use App\Web\Controllers\SetEpisodeOrderController;
use App\Web\Http\Request;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\EpisodeServerShows;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\TitleModalArt;
use Tests\Support\EpisodeOrderDatabaseTest;
use Tests\Support\FakePlexmatchReader;
use Tests\Support\FakeShowOrders;
use Tests\Support\FileTransferFactory;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;
use Tests\Support\Web\ComboHosts;

/** The Set Episode Order in Plex, Pin to TheTVDB, and Undo Episode Order dialogs, and the run they start. */
final class SetEpisodeOrderControllerTest extends EpisodeOrderDatabaseTest
{
    use CreatesTemporaryDirectories;

    /** @var list<array<string, mixed>> */
    private array $launched = [];

    /** @var list<int> the series whose orders were fetched from TMDB again */
    private array $fetched = [];

    /** The date format of Settings the dialog's days follow. */
    private string $dateFormat = DateFormatter::FORMAT_ISO;

    /** A Jellyfin server that holds the series too, or null for Plex alone. */
    private ?FakeShowOrders $jellyfin = null;

    /** The Plex reader of the .plexmatch hints a test writes, or null where none reads them. */
    private ?FakePlexmatchReader $sharedReader = null;

    /** The series' Episode Matching row, which the dialog of the files a server shows wrong reads its sentence from. */
    private ?EpisodeOrderReviewRow $row = null;

    /** When Tabularr reads series 1 again while every server is still applying a new order, '' while none is. */
    private string $applying = '';

    /** When Tabularr reads series 1 again after files of it were renamed, '' while no read waits. */
    private string $renamed = '';

    /** When Tabularr tries again to read a server that gave no answer after a rename, '' while each answers, for a read from before that rename. */
    private ?string $silent = null;

    /** @var list<EpisodeOrderLine> The series' orders as its card's season table lists them. */
    private array $lines = [];

    public function testOneSeriesOpensWithOneBoxAndReadsItselfFromPlex(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders, ConnectionChange::WatchHistory];
        $html = $this->dialog(['titles' => '1']);

        self::assertStringContainsString('Some Show, in Plex.', $html);
        self::assertStringContainsString('data-set-order-series="1" data-set-order-wish=""', $html);
        self::assertStringContainsString('data-set-order-allowed', $html);
        self::assertStringContainsString('id="set-episode-order-preserve" checked data-set-order-writes="1"', $html);
        self::assertStringContainsString('Preserve Watch History for This Series', $html);
        self::assertStringContainsString('Watch history stays as it is, because each file keeps its own watch marks.', $html);
        self::assertStringNotContainsString('set-episode-order-put-back', $html);
        // One series has Dry Run beside Set Order, as several series do, and neither is ready
        // before the series is read.
        self::assertMatchesRegularExpression('~<button class="btn btn--ghost" type="button" data-action="set-episode-order\.dry-run" data-set-order-dry-run disabled>Dry Run</button>\s*<button class="btn btn--primary" type="button" data-action="set-episode-order\.start" data-set-order-commit data-set-order-label="Set Order" disabled>Set Order</button>~', $html);
    }

    /**
     * OWNER-COMPARE-THEN-SET item 2: one series opened without an order, as from the Order tab or a
     * card's panel, starts on its Closest order rather than on Choose, where Tabularr counted one.
     */
    public function testOneSeriesWithACountedOrderOpensOnItsClosestOrder(): void
    {
        $counted = new OrderTarget(1, 'Some Show', ['900'], 'aired');
        $uncounted = new OrderTarget(2, 'Other Show', ['901']);

        self::assertSame('best', SetEpisodeOrderController::defaultWish(SetEpisodeOrderController::SET, [$counted]));
        self::assertSame('', SetEpisodeOrderController::defaultWish(SetEpisodeOrderController::SET, [$uncounted]), 'With no counted order there is none to name.');
        self::assertSame('best', SetEpisodeOrderController::defaultWish(SetEpisodeOrderController::SET, [$uncounted, $counted]));
        self::assertSame('pin', SetEpisodeOrderController::defaultWish(SetEpisodeOrderController::PIN, [$counted]));
        self::assertStringContainsString('data-set-order-wish="order:tvdbDvd"', $this->dialog(['titles' => '1', 'wish' => 'order:tvdbDvd']), 'An order asked for is kept.');
    }

    /**
     * Edit Options on a dry run opens the dialog on the run's media server by its row id, each
     * series in the order it was to follow, and Preserve Watch History as the run had it, and it
     * starts nothing.
     */
    public function testEditOptionsOpensTheDialogOnTheDryRunsServerOrdersAndPreserve(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders, ConnectionChange::WatchHistory];
        $this->jellyfin = new FakeShowOrders();
        $this->jellyfin->shown = $this->orders->shown;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'jellyfin-1', 'Den', 'jellyfin')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (1, 3, 'jellyfin', '900', 'j900', '" . self::NOW . "', '" . self::NOW . "')");

        $html = $this->dialog(['titles' => '1', 'checked' => '1', 'connection_row' => '3', 'wishes' => '1=order:tvdbDvd', 'preserve' => '0']);

        self::assertStringContainsString('Some Show, in Den.', $html);
        self::assertStringContainsString('data-set-order-series="1" data-set-order-wish="order:tvdbDvd"', $html);
        self::assertStringContainsString('id="set-episode-order-preserve" data-set-order-writes="1"', $html);
        self::assertSame([], $this->launched);
        self::assertSame([1 => 'order:tvdbDvd', 2 => 'best'], SetEpisodeOrderController::wishesOf('1=order:tvdbDvd, 2=best,3=now,0=best,4=,x'));
    }

    /** F331 item 6: the line that says one series is being read is a loading line, with the busy spinner beside its words. */
    public function testOneSeriesIsReadBesideTheBusySpinner(): void
    {
        $html = $this->dialog(['titles' => '1']);

        self::assertMatchesRegularExpression('#<div class="empty-state empty-state--sm" role="status" data-set-order-waiting="Reading the series from Plex…"><i class="[^"]*fa-spin spinner"[^>]*></i><span>Reading the series from Plex…</span></div>#', $html);
    }

    /** F331 item 6: the list of several series sits in one box, which a cover with the busy spinner lays over while the dialog is drawn again in another order. */
    public function testTheListOfSeveralSeriesSitsInTheBoxTheCoverLiesOver(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Zebra', '/tv/Zebra', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (2, 2, 'plex', '777', 'plex://show/ffff', '" . self::NOW . "', '" . self::NOW . "')");

        self::assertMatchesRegularExpression('#<div class="so-table" data-set-order-table>\s*<table class="data-table data-table--sm so-list so-series">#', $this->dialog(['titles' => '1,2']));
    }

    /**
     * The list of series shares its width in fixed parts, so each column keeps its width from page to
     * page, and a long name or order is cut with the whole of it on hover rather than squeezing the
     * other columns. The order list above it is Tabularr's own combobox, as wide as the order it shows.
     */
    public function testTheListOfSeriesKeepsItsColumnsAndTheMenuFitsItsOrder(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Zebra', '/tv/Zebra', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (2, 2, 'plex', '777', 'plex://show/ffff', '" . self::NOW . "', '" . self::NOW . "')");
        $html = $this->dialog(['titles' => '1,2']);

        self::assertStringContainsString('<colgroup><col class="so-series__check"><col class="so-series__name"><col class="so-series__now"><col class="so-series__new"><col class="so-series__episodes"><col class="so-series__review"></colgroup>', $html);
        self::assertMatchesRegularExpression('#<th class="data-table__fit so-check"><input type="checkbox" id="set-episode-order-select-all" aria-label="Check every series the filter shows"[^>]* data-set-order-check-all data-action-change="set-episode-order.check-all"></th>#', $html);
        self::assertStringContainsString('<th>New Order</th><th>Result</th><th><span class="sr-only">Review</span></th></tr></thead>', $html);
        self::assertStringNotContainsString('<input type="checkbox" checked', $html, 'Every series starts unchecked.');
        self::assertStringContainsString('<td class="so-name"><span class="so-name__text" title="Zebra" data-title-value><bdi>Zebra</bdi></span></td>', $html);
        $every = array_values(array_filter(ComboHosts::all($html), static fn(array $host): bool => ($host['ariaLabel'] ?? null) === 'Order for every series'));
        self::assertCount(1, $every);
        self::assertStringContainsString('combobox--fit', Cast::toString($every[0]['className'] ?? ''));
        self::assertStringNotContainsString('<select', $html);

        $read = $this->drawRows('1=order:tvdbDvd', kept: false);
        self::assertMatchesRegularExpression('#<span class="so-name__text" title="([^"]+)" data-title-value><bdi>\1</bdi></span>#', $read);
        self::assertStringContainsString('<td class="so-now" title="The Movie Database (Aired), the library&#039;s default" data-title-value data-so-label="Order Now"><span class="so-now__text">The Movie Database (Aired), the library&#039;s default</span></td>', $read, 'Order Now gives the name of the order first.');
        self::assertMatchesRegularExpression('#<td class="so-episodes" data-so-label="Result">\s*<span class="badge badge--sm">4 of 4 not known</span>\s*</td>#', $read);
    }

    /**
     * The order list above the list of series keeps the width of the order it shows in the toolbar,
     * which neither stretches nor squeezes it, and a small combobox keeps its text a gap clear of its
     * arrow, worked out from the arrow's cell, so Closest Order of Each Series never runs into the
     * arrow. tests/js/combobox-content-width.test.js works the gap out for each size.
     */
    public function testTheOrderMenuLeavesRoomBeforeItsArrow(): void
    {
        $root = dirname(__DIR__, 4) . '/web/assets/css/app/';
        $css = (string) file_get_contents($root . 'set-episode-order.css');
        $combobox = (string) file_get_contents($root . 'combobox.css');

        self::assertMatchesRegularExpression('/\.list-toolbar \.so-wish \{\s*flex: none;\s*max-width: 100%;\s*\}/', $css);
        self::assertMatchesRegularExpression('/\.combobox--sm \{\s*--combobox-toggle-width: 24px;/', $combobox);
        self::assertMatchesRegularExpression('/\.combobox \.combobox-input \{\s*padding-right: calc\(var\(--combobox-toggle-width\) \+ var\(--combobox-toggle-inset\) - 1px \+ var\(--ctl-padding-x\)\);/', $combobox);
        self::assertMatchesRegularExpression('/\.combobox--fit \.combobox-input \{[^}]*field-sizing: content;/', $combobox);
    }

    /**
     * One series puts its settings in a strip over the list, each over the column it changes, and
     * its list in a box that scrolls on its own, where a row lights under the pointer and holds one
     * line.
     */
    public function testOneSeriesStandsItsSettingsOverTheColumnsTheyChange(): void
    {
        $html = $this->series(['wish' => 'order:tvdbDvd']);

        self::assertMatchesRegularExpression('#<div class="so-plan">.*class="so-plan__cell so-plan__now">.*class="so-plan__cell so-plan__new">\s*<label class="so-plan__label" for="set-episode-order-new-1-input">New Order</label>#s', $html);
        self::assertSame('set-episode-order-new-1', ComboHosts::withId($html, 'set-episode-order-new-1')['hostId'] ?? null, 'The label names the text box of the list the combobox builds on that host.');
        self::assertMatchesRegularExpression('#<div class="list-toolbar so-toolbar">.*<div class="so-scroll">\s*<div data-set-order-of=#s', $html);
        self::assertStringContainsString('data-table--hover data-table--sticky so-list so-episodes', $html);
        self::assertStringNotContainsString('Watch History</th>', $html, 'The dialog reads no account, so it has no Watch History column.');
    }

    /**
     * The strip says where the series is as the server's library, names the order it shows the
     * series in now by its name alone, with the library's default on the line under it rather than
     * cut from its end, and points from Order Now to New Order.
     */
    public function testTheStripNamesTheOrderNowAloneAndPointsToNewOrder(): void
    {
        $html = $this->series(['wish' => 'order:tvdbDvd']);

        self::assertMatchesRegularExpression('#class="so-plan__cell so-plan__series">\s*<span class="so-plan__label">Plex Library</span>#', $html);
        self::assertMatchesRegularExpression('#class="so-plan__cell so-plan__now">\s*<span class="so-plan__label">Order Now</span>\s*<span class="so-plan__value"[^>]*>The Movie Database \(Aired\)</span>\s*<span class="so-plan__help parts"><span>The library&\#039;s default</span></span>#', $html);
        self::assertStringNotContainsString(', the library&#039;s default', $html, 'The value holds the name alone.');
        self::assertMatchesRegularExpression('#</div>\s*<span class="so-plan__to" aria-hidden="true"><i class="[^"]*fa-arrow-right[^"]*"[^>]*></i></span>\s*<div class="so-plan__cell so-plan__new">#', $html);
    }

    /** A dialog for one series keeps its body still, so only the list scrolls under the strip. */
    public function testTheBodyOfOneSeriesLetsOnlyItsListScroll(): void
    {
        self::assertStringContainsString('modal-body--scrollable so-body--one', $this->dialog(['titles' => '1']));
    }

    public function testSeveralSeriesShareOneBox(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders, ConnectionChange::WatchHistory];
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Zebra', '/tv/Zebra', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (2, 2, 'plex', '777', 'plex://show/ffff', '" . self::NOW . "', '" . self::NOW . "')");
        $html = $this->dialog(['titles' => '1,2']);

        self::assertStringContainsString('Preserve Watch History for These Series', $html);
        self::assertStringContainsString('Watch history stays as it is, because each file of the chosen series keeps its own watch marks.', $html);
    }

    public function testWithoutThePermissionTheDialogSaysWhereItIs(): void
    {
        $html = $this->dialog(['titles' => '1']);

        self::assertStringContainsString('<span class="option-name">Allow Setting Episode Orders</span> is off in Tabularr&#039;s <span class="option-name">Plex</span> connection.', $html);
        self::assertStringContainsString('data-tooltip="Opens Plex in ' . SettingsPath::Connections->value . '."', $html, 'Where to turn it on is the button\'s tooltip.');
        self::assertStringNotContainsString('data-set-order-allowed', $html);
        self::assertStringNotContainsString('set-episode-order-preserve', $html);
        self::assertLessThan(strpos($html, 'data-set-order-waiting'), strpos($html, 'is off in Tabularr'), 'For one series the refusal stands in the strip over the list while the series reads.');
        self::assertStringContainsString('<div class="so-plan__row">', $html);

        $series = $this->series(['wish' => 'order:tvdbDvd']);
        self::assertStringContainsString('<div class="so-plan__row"><div class="callout callout--warning callout--sm">', $series, 'The series drawn keeps the refusal in its strip.');
        self::assertGreaterThan(strpos($series, 'so-plan__new'), strpos($series, 'is off in Tabularr'));
    }

    public function testWithoutWritingTheBoxStillSavesAndSaysWhereThePermissionIs(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $html = str_replace(['&nbsp;', "\u{a0}"], ' ', $this->dialog(['titles' => '1']));

        self::assertStringContainsString('id="set-episode-order-preserve" checked data-set-order-writes="0"', $html);
        self::assertStringContainsString('Allow Writing Watch History is off in Tabularr&#039;s Plex connection, so Tabularr puts nothing back.', strip_tags($html));
        self::assertStringContainsString('on the Connections page of Settings, and turn on Allow Writing Watch History under Plex Permissions before you set the order', strip_tags($html));
    }

    public function testPinAndUndoUseTheSameBox(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders, ConnectionChange::WatchHistory];
        $pin = $this->dialog(['titles' => '1', 'mode' => 'pin']);
        $undo = $this->dialog(['titles' => '1', 'mode' => 'undo']);

        self::assertStringContainsString('Pin to TVDB', $pin);
        self::assertStringContainsString('data-set-order-wish="pin"', $pin);
        self::assertStringContainsString('do not reach a series pinned to TVDB', $pin);
        self::assertStringContainsString('id="set-episode-order-preserve" checked', $pin);
        self::assertStringContainsString('id="set-episode-order-preserve" checked', $undo);
    }

    /** The day Plex got its last data from TVDB follows the date format of Settings, as the Order tab's does. */
    public function testPinNamesTheDayInTheDateFormatOfSettings(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $this->dateFormat = DateFormatter::FORMAT_ISO;
        $html = $this->dialog(['titles' => '1', 'mode' => 'pin']);

        self::assertStringContainsString('Plex has gotten no new data from TVDB since 2026-12-03.', $html);
        self::assertStringNotContainsString('December 3', $html);
    }

    public function testAGroupOpensWithItsSeries(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $html = $this->dialog(['group' => 'switch']);

        self::assertStringContainsString('Some Show, in Plex.', $html);
    }

    public function testWithoutThePermissionTheDialogLinksToItsConnection(): void
    {
        self::assertStringContainsString('href="/settings/connections?edit_connection=plex-1"', $this->dialog(['titles' => '1']));
    }

    public function testUndoAllWithNothingLeftToUndoSaysSo(): void
    {
        $html = $this->dialog(['mode' => 'undo', 'group' => 'changed']);

        self::assertStringContainsString('so none can be undone.', $html);
        self::assertStringNotContainsString('No Plex connection holds', $html);
    }

    public function testUndoOfAChangeMadeOnAnotherServerAtTheAddressSaysWhyAndCannotBeSent(): void
    {
        $this->exec("INSERT INTO mediaserver_order_changes (connection_id, server_id, guid, title, order_before, order_before_name, order_after, order_after_name, changed_at)
            VALUES (2, 'server-old', '" . $this->orders->guid . "', 'Some Show', 'tvdbDvd', 'TheTVDB (DVD)', '', 'Library', '" . self::NOW . "')");

        $other = $this->series(['wish' => 'undo', 'mode' => 'undo', 'row' => '1']);
        $this->exec("UPDATE mediaserver_order_changes SET server_id = 'server-a'");
        $same = $this->series(['wish' => 'undo', 'mode' => 'undo', 'row' => '1']);

        self::assertStringContainsString('another media server than the one at this address now', $other);
        self::assertStringContainsString('data-set-order-blocked', $other);
        self::assertStringNotContainsString('data-set-order-blocked', $same);
    }

    public function testASeriesNoMediaServerHoldsSaysSo(): void
    {
        self::assertStringContainsString('None of the media servers whose episode orders Tabularr sets holds this series.', $this->dialog(['titles' => '77']));
    }

    /** The files whose marks would mix if an account had watched them come from the plan, and no account is read. */
    public function testASeriesListsEachFileBeforeAndAfterAndWhoseMarksWouldMixWithoutReadingAnAccount(): void
    {
        $this->server->mark('1', '5102', new WatchState(true, 1));
        $html = $this->series(['wish' => 'order:tvdbDvd']);

        self::assertStringContainsString('>The Movie Database (Aired)</span>', $html);
        self::assertMatchesRegularExpression('#<span class="so-plan__help parts"><span>The library&\#039;s default</span></span>#', $html);
        $order = ComboHosts::withId($html, 'set-episode-order-new-1');
        self::assertSame('order:tvdbDvd', $order['value'] ?? null);
        self::assertSame('TheTVDB (DVD)', ComboHosts::pickedLabel($order));
        self::assertStringContainsString('2 files would mix their watch marks if an account watched them', str_replace(['&nbsp;', "\u{a0}"], ' ', $html));
        self::assertSame(2, substr_count($html, 'data-set-order-mix="1"'));
        self::assertStringNotContainsString('Robin', $html, 'No account is named, because none is read.');
        self::assertSame([], $this->server->reads, 'The preview lists no account and reads no history.');
        self::assertStringContainsString('data-set-order-order="order:tvdbDvd" data-set-order-preserve', $html);
        self::assertStringNotContainsString('data-set-order-blocked', $html);
    }

    /**
     * The series drawn on the order the server shows it in now has nothing for Set Order to do, so
     * it lists no episode and says nothing of the files the server shows wrong, and its New Order
     * menu carries no tag for another order, because Set Episode Order changes an order and does
     * nothing else.
     */
    public function testASeriesOnTheOrderTheServerShowsItInNowListsNothingToSet(): void
    {
        $dvd = new EpisodeOrderLine('themoviedb', 'TMDB', 'DVD', 'dvd:5eb730', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, best: true);
        $plex = (new EpisodeOrderUser('plex', 'Plex', 'Plex shows this series.', null))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', [0], true, connectionKey: 'plex-1');
        $this->row = new EpisodeOrderReviewRow(1, 'Some Show', 2019, '/tv/Some Show', 'ended', EpisodeOrderGroup::Switch, [1 => 2], [$dvd], 'tmdbAiring', '', '', true, tmdbService: 'themoviedb', usedBy: [$plex]);

        $html = $this->series(['wish' => 'now']);
        self::assertStringContainsString('data-set-order-blocked', $html, 'Set Order has nothing to do on the order shown now.');
        self::assertStringNotContainsString('Shown As', $html);
        self::assertStringNotContainsString('<table', $html);
        self::assertStringNotContainsString('&quot;badge&quot;', $html);
    }

    /**
     * The dialog of the files a server shows wrong, which a card's server cell and the server's line in its warning open, lists
     * each file the server shows wrong in the order it shows the series in now, with what the server
     * shows for it and what puts the files right, and it changes nothing: it has only Close, no
     * button that sets an order or starts a task, and it reads this one series on this one server.
     * The file of season three is on disk and Plex holds no episode of it, so it is listed as
     * Missing beside the file Plex has not matched, as the cell counts both, and the sentence of
     * what puts the files right names only the file Plex has not matched.
     */
    public function testTheDialogOfTheFilesAServerShowsWrongListsThemAndChangesNothing(): void
    {
        $dvd = new EpisodeOrderLine('themoviedb', 'TMDB', 'DVD', 'dvd:5eb730', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, best: true);
        $plex = (new EpisodeOrderUser('plex', 'Plex', 'Plex shows this series.', null))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', [0], true, connectionKey: 'plex-1');
        $this->row = new EpisodeOrderReviewRow(1, 'Some Show', 2019, '/tv/Some Show', 'ended', EpisodeOrderGroup::Switch, [1 => 2], [$dvd], 'tmdbAiring', '', '', true, tmdbService: 'themoviedb', usedBy: [$plex]);

        $html = $this->controller()->serverShowsWrong(self::routed('GET', ['connection' => 'plex-1']))->getBody();

        self::assertStringContainsString('>Files Plex Shows Wrong or Tabularr Cannot Check<', $html, 'The list holds three files that are not known, which Plex is not known to show wrong.');
        self::assertStringContainsString('<th>File</th><th>Title in Filename</th><th>Sonarr</th><th>Plex</th><th>Shown in Plex as</th>', $html);
        self::assertSame(3, substr_count($html, '>Not known</span>'));
        self::assertStringContainsString('<td title="Not matched" data-title-value><bdi>Not matched</bdi></td>', $html);
        self::assertSame([1, 1], [substr_count($html, '>Not matched</span>'), substr_count($html, '>Missing</span>')], 'The file Plex lists with no episode is not matched, and only the file Plex does not hold is missing.');
        self::assertStringContainsString('<td class="data-table__muted">No episode</td>', $html);
        self::assertStringContainsString('Plex holds no episode of 1&nbsp;file on disk. Scan&nbsp;the library in Plex.', $html);
        self::assertStringContainsString('Setting TMDB DVD in Plex shows the files marked Not matched as the right episode.', $html, 'The sentence speaks only of the file it was worked out for, never of the three that are not known or the file Plex holds no episode of.');
        self::assertStringNotContainsString('shows these files as the right episode', $html);
        self::assertStringNotContainsString('Set Order', $html);
        self::assertStringNotContainsString('hx-post', $html);
        self::assertStringNotContainsString('data-action="set-episode-order', $html);
        self::assertSame(0, preg_match('~hx-get="(?!/partials/title/1/(choose-episodes|rename-in-sonarr)[?"])~', $html), 'A button only opens Choose Episodes or Rename in Sonarr.');
        self::assertSame([], $this->launched, 'Nothing is queued.');
        self::assertSame([], $this->server->reads, 'No account is read.');
    }

    /**
     * Lab guest 1725, 2026-12-23: a cell that said Updating after Rename in Sonarr opened a dialog that told the person to
     * scan the library, while Tabularr had asked for that scan itself and was about to read the
     * series. While that read waits, the dialog lists what its own read found and says when Tabularr
     * reads the series again, as the cell does, and the cell keeps Updating. Once no read waits, it
     * says to scan the library again.
     */
    public function testTheDialogOfAnUpdatingCellSaysWhenTabularrReadsTheSeriesAgainInPlaceOfAScan(): void
    {
        $this->renamed = 'at 6:01 AM';

        $html = str_replace('&nbsp;', ' ', $this->controller()->serverShowsWrong(self::routed('GET', ['connection' => 'plex-1']))->getBody());

        self::assertStringContainsString('Plex holds no episode of 1 file on disk. Files of this series were renamed, and Tabularr reads this series again at 6:01 AM.', $html);
        self::assertStringNotContainsString('Scan the library', $html);
        self::assertStringContainsString('>Missing</span>', $html, 'The list still says what the read found.');
        $cell = fn(): string => str_replace(["\u{a0}", '&nbsp;'], ' ', $this->controller()->showsNow(self::routed('GET', ['connection' => 'plex-1', 'opens' => '1']))->getBody());
        self::assertStringContainsString('Updating', $cell());

        $this->renamed = '';
        $this->silent = 'at 6:11 AM';
        $unread = $cell();
        self::assertStringContainsString('data-tooltip="Files of this series were renamed, and Tabularr could not read Plex after that. Tabularr tries again at 6:11 AM."', $unread);
        self::assertStringContainsString('server-shows-wrong?connection=plex-1', $unread, 'The cell opens the dialog it opened before.');
        self::assertStringContainsString('<span data-reads-waiting hidden></span>Not read yet</button>', $unread, 'It has no busy icon, and is drawn again when the server answers.');
        self::assertStringNotContainsString('missing', $unread);
        $this->silent = null;
        self::assertStringContainsString('1 missing', $cell());

        $this->renamed = NameMark::fromStars('when *Finish Media Server Reads* runs');
        $late = $this->controller()->serverShowsWrong(self::routed('GET', ['connection' => 'plex-1']))->getBody();
        self::assertStringContainsString('reads this series again when <span class="option-name">Finish Media Server Reads</span> runs.', $late);

        $this->renamed = '';
        self::assertStringContainsString('Plex holds no episode of 1 file on disk. Scan the library in Plex.', str_replace('&nbsp;', ' ', $this->controller()->serverShowsWrong(self::routed('GET', ['connection' => 'plex-1']))->getBody()));
    }

    /**
     * A server that is off after a rename: the dialog reads the server when it opens, so it says that
     * the server could not be read, lists no file as missing, and asks for no scan of a library
     * nobody can reach. The page is not told of a read, so the cell keeps what it says.
     */
    public function testTheDialogOfAServerThatIsOffSaysItCouldNotBeReadAndCountsNothing(): void
    {
        $this->orders->away = true;

        foreach (['at 6:01 AM', ''] as $renamed) {
            $this->renamed = $renamed;
            $response = $this->controller()->serverShowsWrong(self::routed('GET', ['connection' => 'plex-1']));
            $html = $response->getBody();

            self::assertStringContainsString('>What Plex Shows<', $html);
            self::assertMatchesRegularExpression('~<div class="callout callout--warning callout--sm">.*Plex~s', $html);
            foreach (['Scan the library', 'reads this series again', '>Missing</span>', '<table', 'holds no episode'] as $claim) {
                self::assertStringNotContainsString($claim, str_replace('&nbsp;', ' ', $html));
            }
            self::assertArrayNotHasKey('HX-Trigger', $response->getHeaders());
        }
    }

    /**
     * Round 2 item 6 (owner, 2026-12-12): while the server is still applying a new order, the dialog
     * reads nothing, says so and when Tabularr reads the series again, and lists no file and no count,
     * as the card's cell says. Once it reads the server, it tells the page, so the cell of that series
     * and server shows the count of the same read.
     */
    public function testTheDialogOfAServerStillApplyingANewOrderSaysSoAndTheCellFollowsItsRead(): void
    {
        $dvd = new EpisodeOrderLine('themoviedb', 'TMDB', 'DVD', 'dvd:5eb730', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, best: true);
        $plex = (new EpisodeOrderUser('plex', 'Plex', 'Plex shows this series.', null))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', [0], true, connectionKey: 'plex-1');
        $this->row = new EpisodeOrderReviewRow(1, 'Some Show', 2019, '/tv/Some Show', 'ended', EpisodeOrderGroup::Switch, [1 => 2], [$dvd], 'tmdbAiring', '', '', true, tmdbService: 'themoviedb', usedBy: [$plex]);
        $this->applying = 'at 5:45 PM';

        $applying = $this->controller()->serverShowsWrong(self::routed('GET', ['connection' => 'plex-1']));
        $html = $applying->getBody();

        self::assertStringContainsString('is still applying the new order. Tabularr reads this series again at 5:45 PM.', $html);
        self::assertStringContainsString('data-server-shows-applying', $html);
        self::assertStringNotContainsString('<th>File</th>', $html, 'No file is listed, because the server is still moving them.');
        self::assertStringNotContainsString('Not known', $html);
        self::assertStringNotContainsString('Missing', $html);
        self::assertSame([], $this->server->reads, 'Plex is asked nothing.');
        self::assertArrayNotHasKey('HX-Trigger', $applying->getHeaders(), 'Nothing was read, so the cell keeps what it says.');

        $this->applying = '';
        $read = $this->controller()->serverShowsWrong(self::routed('GET', ['connection' => 'plex-1']));
        self::assertStringContainsString('<th>File</th>', $read->getBody());
        self::assertSame('server-shows-read-1-plex-1', $read->getHeaders()['HX-Trigger'] ?? '', 'The cell of this series and server asks for the count of the read the dialog kept.');
    }

    /**
     * Claims audit 2026-12-12, findings 1 and 10: a file whose episode no match proves is Not known
     * in the dialog, as the server's cell counts it, and a sentence under the list says why, in plain
     * words, and ends in Choose Episodes, which opens on those files: Tabularr is not sure which
     * episode it holds, or Tabularr knows it only by the episode number in its file name, which the
     * server read too. No text says a file waits for a person. A file a name proves gets neither.
     */
    public function testTheDialogSaysWhyItCannotTellTheEpisodeOfAFile(): void
    {
        // Sonarr manages none of these files, so only a match proves which episode each holds.
        $this->exec('DELETE FROM mediamanager_files');
        $dvd = new EpisodeOrderLine('themoviedb', 'TMDB', 'DVD', 'dvd:5eb730', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, best: true);
        $plex = (new EpisodeOrderUser('plex', 'Plex', 'Plex shows this series.', null))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', [0], true, connectionKey: 'plex-1');
        $this->row = new EpisodeOrderReviewRow(1, 'Some Show', 2019, '/tv/Some Show', 'ended', EpisodeOrderGroup::Switch, [1 => 2], [$dvd], 'tmdbAiring', '', '', true, tmdbService: 'themoviedb', usedBy: [$plex]);
        $dialog = fn(): string => $this->controller()->serverShowsWrong(self::routed('GET', ['connection' => 'plex-1']))->getBody();

        $html = $dialog();
        self::assertStringContainsString('data-server-shows-to-check', $html, 'No file has a match, so each waits for a person.');
        self::assertStringContainsString('Tabularr is not sure which episode some of these files hold, so it cannot check which episode Plex shows for them.', $html);
        self::assertStringContainsString('hx-get="/partials/title/1/choose-episodes?service=&amp;order=&amp;entries=1010%2C1020%2C2010"', $html, 'Plex shows the series in an order with no row on the card, so Choose Episodes opens on no order, on the three files Tabularr is not sure of.');
        self::assertStringNotContainsString('wait for a person', $html);
        self::assertStringNotContainsString('Compare Episodes', $html);
        self::assertStringNotContainsString('data-server-shows-by-number', $html);

        foreach ([1010, 1020, 2010, 2020] as $entry) {
            $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, proofs_json, created_at, updated_at)
                VALUES ({$entry}, 'themoviedb', 'sure', '{$entry}', 1, '[\"Server ID\",\"Number\"]', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $html = $dialog();
        self::assertStringContainsString('data-server-shows-by-number', $html, 'A server ID and the number prove nothing the server did not read itself.');
        self::assertStringContainsString('Tabularr knows some of these files only by the episode number in their file names, which Plex read too, so it cannot check which episode Plex shows for them.', $html);
        self::assertSame(1, substr_count($html, '>Choose Episodes…</button>'));
        self::assertStringNotContainsString('data-server-shows-to-check', $html);

        $this->exec("UPDATE metadataprovider_entry_matches SET proofs_json = '[\"Name\",\"Number\"]'");
        $html = $dialog();
        self::assertStringNotContainsString('data-server-shows-by-number', $html, 'A name proves the episode.');
        self::assertStringNotContainsString('data-server-shows-to-check', $html);
        self::assertStringNotContainsString('data-server-shows-uncompared', $html);
    }

    /**
     * The dialog says the server shows every file right only where the read found every file on
     * disk on the server, so a file on disk the server holds no episode of, which the cell counts as
     * missing, is listed as Missing and keeps that claim away, and a list whose other files are only
     * not known carries no sentence of what puts them right, because no order puts right a file the
     * server holds no episode of.
     */
    public function testTheDialogClaimsEveryFileRightOnlyWhereTheServerHoldsEveryFile(): void
    {
        $dvd = new EpisodeOrderLine('themoviedb', 'TMDB', 'DVD', 'dvd:5eb730', [1 => 2], new EpisodeOrderScore(2, 0, 0, 0, null), false, best: true);
        $plex = (new EpisodeOrderUser('plex', 'Plex', 'Plex shows this series.', null))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', [0], true, connectionKey: 'plex-1');
        $this->row = new EpisodeOrderReviewRow(1, 'Some Show', 2019, '/tv/Some Show', 'ended', EpisodeOrderGroup::Switch, [1 => 2], [$dvd], 'tmdbAiring', '', '', true, tmdbService: 'themoviedb', usedBy: [$plex]);
        $dialog = fn(): string => $this->controller()->serverShowsWrong(self::routed('GET', ['connection' => 'plex-1']))->getBody();
        $this->orders->shown['900'] = [$this->shows('5101', 1, 1, 'plex://a', 'S01E01.mkv')];
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, joined, proofs_json, created_at, updated_at)
            VALUES (1010, 'themoviedb', 'sure', '1010', 1, '[\"Name\",\"Number\"]', '" . self::NOW . "', '" . self::NOW . "')");

        $html = $dialog();
        self::assertStringContainsString('>Files Plex Shows Wrong or Tabularr Cannot Check<', $html, 'Plex shows its one file under a title Tabularr cannot match, and holds no episode of the four other files on disk.');
        self::assertSame(4, substr_count($html, '>Missing</span>'));
        self::assertStringNotContainsString('data-server-shows-right', $html, 'Nothing is known to be wrong, so nothing is said of what puts it right.');

        // The dialog asks Plex again, so it lists what Plex holds now and not the read it kept a moment ago.
        $this->orders->shown['900'] = [];
        $html = $dialog();
        self::assertStringContainsString('>Files Missing in Plex<', $html);
        self::assertStringNotContainsString('now shows every file of this series as the right episode', $html, 'Plex holds no episode of the four files on disk.');
    }

    /** A connection Tabularr no longer has says so in the dialog, which still closes. */
    public function testTheDialogOfTheFilesAServerShowsWrongOnAConnectionTabularrNoLongerHasSaysSo(): void
    {
        $html = $this->controller()->serverShowsWrong(self::routed('GET', ['connection' => 'gone']))->getBody();

        self::assertStringContainsString('That series is no longer on the media server.', $html);
        self::assertStringContainsString('class="modal-close" aria-label="Close" data-action="modal.remove"', $html, 'The header closes it.');
    }

    /** Set Episode Order opens only to change an order, so a dialog asked for the order shown now opens on the Closest order. */
    public function testTheDialogNeverOpensOnTheOrderTheServerShowsNow(): void
    {
        $html = $this->dialog(['titles' => '1', 'wish' => 'now', 'connection' => 'plex-1']);

        self::assertStringNotContainsString('wish=now', $html);
        self::assertStringNotContainsString('&quot;now&quot;', $html);
        self::assertStringNotContainsString('"now"', $html);
    }

    /**
     * Order Now names a TMDB episode group Plex no longer lists for the series by the name the card's
     * season table gives it, and never by Plex's id for it, `tmdbGroup-5eb730`.
     */
    public function testOrderNowNamesAGroupPlexNoLongerListsAsTheCardNamesIt(): void
    {
        $this->orders->order = 'tmdbGroup-5eb730';
        $this->lines = [new EpisodeOrderLine('themoviedb', 'TMDB', 'Story Order', 'dvd:5eb730', [1 => 2], null, false)];

        $html = $this->series(['wish' => 'order:tvdbDvd']);

        preg_match('~<div class="so-plan__cell so-plan__now">(.*?)</div>~s', $html, $now);
        self::assertSame('Order Now TMDB Story Order', trim((string) preg_replace('~\s+~', ' ', strip_tags($now[1] ?? ''))));
        self::assertStringNotContainsString('tmdbGroup-5eb730<', $html);
    }

    public function testASeriesWithNoOrderChosenReadsNoMarksAndIsNotSent(): void
    {
        $html = $this->series([]);

        self::assertStringContainsString('Choose…', $html);
        self::assertStringContainsString('data-set-order-order="" data-set-order-blocked', $html);
    }

    public function testARowOfSeveralSaysWhyItCannotBeSet(): void
    {
        $html = $this->series(['wish' => 'pin', 'mode' => 'pin', 'row' => '1']);

        self::assertStringContainsString('Follows TMDB today', $html);
        self::assertStringContainsString('data-set-order-blocked', $html);
    }

    public function testASeriesThatCannotBeReadCannotBeSet(): void
    {
        $html = $this->series(['connection' => 'gone', 'row' => '1', 'wish' => 'best']);

        self::assertStringContainsString('That series is no longer on the media server', $html);
        self::assertStringContainsString('data-set-order-blocked', $html);
    }

    /**
     * Each library of a series stands on a line of its own in the Libraries column, with its whole
     * name on hover, so a name with a hyphen, such as Series TV-4K, is cut at the column's
     * edge as Order Now is rather than broken at its hyphen into two pieces.
     */
    public function testEachLibraryOfASeriesStandsOnALineOfItsOwn(): void
    {
        $this->orders->items = ['900' => '1', '901' => '2'];
        $read = $this->drawRows('1=order:tvdbDvd', kept: false);

        self::assertStringContainsString('<td data-so-label="Libraries"><span class="so-library" title="Library 1" data-title-value><bdi>Library 1</bdi></span><span class="so-library" title="Library 2" data-title-value><bdi>Library 2</bdi></span></td>', $read);
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/set-episode-order.css');

        self::assertMatchesRegularExpression('/@container \(width >= 960px\) \{.*\.so-series \.so-library \{\s*display: block;\s*overflow: hidden;\s*text-overflow: ellipsis;\s*white-space: nowrap;\s*\}/s', $css);
        self::assertMatchesRegularExpression('/\.so-library \+ \.so-library::before \{\s*content: ", ";\s*\}/', $css, 'Where the columns do not fit, the libraries read as a list.');
    }

    /**
     * Review at the end of a row opens the series' page, with the arrow after the word, and the list
     * hides the boxes, their column, and Look for New Orders while it chooses one series at a time.
     */
    public function testReviewAtTheEndOfARowOpensTheSeriesPage(): void
    {
        $read = $this->drawRows('1=order:tvdbDvd', kept: false);

        self::assertMatchesRegularExpression('~<td class="so-review">\s*(<\?php[^>]*>\s*)?<button type="button" class="btn btn--sm so-review__btn" data-action="set-episode-order\.open-series" aria-label="Review [^"]*">Review <i class="fa-solid fa-arrow-right"~', $read);
        self::assertStringNotContainsString('so-expand', $read);
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/set-episode-order.css');
        self::assertMatchesRegularExpression('/\[data-set-order-pick="one"\] \.so-check,\s*\[data-set-order-pick="one"\] \.so-series__check,\s*\[data-set-order-pick="one"\] \[data-set-order-on-pick="several"\] \{\s*display: none;/', $css);
    }

    public function testASeriesInTwoLibrariesSaysWhatThatMeans(): void
    {
        $this->orders->items = ['900' => '1', '901' => '2'];
        $html = $this->series(['wish' => 'order:tvdbDvd']);

        self::assertStringContainsString('Set Order changes the order in both libraries,', strip_tags($html));
        self::assertStringContainsString('title="Library 1, Library 2" data-title-value>Library 1, Library 2</span>', $html);
        self::assertStringContainsString('data-set-order-library="901"', $html);
    }

    public function testARefreshNeedsThePermission(): void
    {
        $refused = $this->controller()->refresh(self::routed('POST', [], ['connection' => 'plex-1']))->getBody();
        self::assertStringContainsString('Allow Setting Episode Orders', $refused);
        self::assertSame([], $this->orders->asked);

        $this->allowed = [ConnectionChange::EpisodeOrders];
        self::assertStringContainsString('Plex refreshes the series.', $this->controller()->refresh(self::routed('POST', [], ['connection' => 'plex-1']))->getBody());
        self::assertSame(['refresh 900'], $this->orders->asked);
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG, from REVIEW-EVERY-ORDER-AND-JELLYFIN-EMBY: the Set panel of
     * an open card asks for its count as the card is drawn, and a card is a preview, which asks a
     * server nothing (owner, 2026-12-06). So the panel counts only from a read the dialog already
     * kept, says plainly when none is kept, and the read happens when the person opens the dialog.
     */
    public function testTheCardsSetCountComesOnlyFromAKeptReadAndAsksTheServerNothing(): void
    {
        $query = ['connection' => 'plex-1', 'wish' => 'order:tvdbDvd', 'server' => 'Plex'];

        $none = $this->controller()->wouldShow(self::routed('GET', $query))->getBody();
        self::assertSame([], $this->orders->reads, 'Opening a card on an order reads nothing from the server.');
        self::assertStringContainsString('Tabularr has not read Plex&#039;s own list of this order yet.', $none);

        $this->series(['wish' => 'order:tvdbDvd']);
        $reads = $this->orders->reads;
        self::assertNotSame([], $reads, 'The dialog reads the series and keeps what it read.');
        $kept = $this->controller()->wouldShow(self::routed('GET', $query))->getBody();
        self::assertSame($reads, $this->orders->reads, 'The kept read answers without asking the server again.');
        self::assertStringContainsString('Tabularr cannot tell whether Plex would show the 4 files as the right episode.', $kept, 'No match of the files proves an episode, so the kept read counts none right.');
    }

    /**
     * m519i: a card's cell for the server on the row of the order it shows the series in said Not
     * read yet after Set Episode Order had read the series, because it counted only what a sync
     * stored of the series' episodes. It counts from the dialog's kept read too, so it says Not read
     * yet only while Tabularr holds no read of the series on that server, and it asks the server
     * nothing.
     */
    public function testAServersCellCountsWhatTheDialogsReadFoundWithoutAskingTheServer(): void
    {
        $query = ['connection' => 'plex-1', 'opens' => '1'];

        self::assertSame([204, ''], [($none = $this->controller()->showsNow(self::routed('GET', $query)))->getStatusCode(), $none->getBody()], 'Without a kept count the answer is empty, so the cell keeps what it shows.');
        self::assertSame([], $this->orders->reads, 'The cell reads nothing from the server.');

        $this->series(['wish' => 'now']);
        $reads = $this->orders->reads;
        $cell = $this->controller()->showsNow(self::routed('GET', $query))->getBody();

        self::assertSame($reads, $this->orders->reads, 'The kept read answers without asking the server again.');
        self::assertStringNotContainsString("Not\u{a0}read\u{a0}yet", $cell);
        self::assertStringContainsString("1\u{a0}not\u{a0}matched<br>1\u{a0}missing<br>3\u{a0}not\u{a0}known", $cell, 'm519j item 2: Plex shows S02E02 as no episode and holds no episode of S03E01-E02, and the titles it shows name no episode Tabularr knows of the other files.');
        self::assertStringContainsString('hx-get="/partials/title/1/server-shows-wrong?connection=plex-1"', $cell, 'The count opens the dialog of the files the server shows wrong, as a card\'s count does.');

        $this->key = '';
        $this->address = '';
        self::assertStringContainsString("1\u{a0}not\u{a0}matched<br>1\u{a0}missing", $this->controller()->showsNow(self::routed('GET', $query))->getBody(), 'The count asks the server nothing, so a connection without a key or an address counts what was read, as a sync\'s count does.');
        $this->enabled = false;
        self::assertSame([204, ''], [($none = $this->controller()->showsNow(self::routed('GET', $query)))->getStatusCode(), $none->getBody()], 'A connection that is turned off counts nothing, as a sync\'s count does not.');
        $this->enabled = true;
        $this->address = '127.0.0.1';
    }

    /**
     * m519j item 2: on 19-2 and 24 a sync had stored what the server shows, all of it right, and
     * Set Episode Order read the series afterwards and found files it cannot tell, yet the cell and
     * the panel said All correct and Done from the sync. A kept read newer than the sync's last
     * stored rows of the series on that server is the count of both the cell and the panel, and a
     * kept read older than them leaves the sync's count.
     */
    public function testAKeptReadNewerThanTheSyncIsTheCountOfTheCellAndThePanel(): void
    {
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at)
            SELECT id, 2, 'plex', '8', 'sync' || id, '2020-01-01 00:00:00', '2020-01-01 00:00:00' FROM media_entries WHERE media_title_id = 1");
        $line = new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 2, 2 => 2, 3 => 2], new EpisodeOrderScore(6, 0, 0, 0, null), false, EpisodeOrderLine::OFFERED, true);
        $plex = (new EpisodeOrderUser('plex', 'Plex', 'Plex shows this series.', 0))->asServer(EpisodeOrderUser::SHOW_ORDER, 2, 'Plex', [0], true, connectionKey: 'plex-1');
        $synced = new EpisodeOrderReviewRow(1, 'Some Show', 2019, '/tv/Some Show', 'ended', EpisodeOrderGroup::Switch, [1 => 2, 2 => 2, 3 => 2], [$line], 'tmdbAiring', '', '', true, tmdbService: 'themoviedb', servers: [new EpisodeServerShows(2, 'Plex', 'plex', 6, 0, 0, true, 'Plex')], usedBy: [$plex], keptReads: [2]);
        $query = ['connection' => 'plex-1', 'opens' => '1'];
        $this->series(['wish' => 'now']);
        $preview = $this->preview(self::createStub(EpisodeOrderReview::class));
        $words = static fn(EpisodeOrderReviewRow $row): array => [array_values(array_filter(array_column($row->seasonTable()['rows'], 'plexShows')))[0]['values'] ?? [], $row->reaches(0, new DateFormatter())[1]->stateWords()];

        $cell = $this->controller()->showsNow(self::routed('GET', $query))->getBody();
        self::assertStringContainsString("1\u{a0}not\u{a0}matched<br>1\u{a0}missing<br>3\u{a0}not\u{a0}known", $cell, 'The kept read is newer than the sync, so the cell counts from it.');
        self::assertSame([["1\u{a0}not\u{a0}matched", "1\u{a0}missing", "3\u{a0}not\u{a0}known"], 'Set'], $words($preview->withKeptReads($synced)), 'The panel reads the same count as the cell, so it says Set and not Done beside it, and repeats no count the table shows.');

        $this->exec("UPDATE mediaserver_entries SET updated_at = '2099-01-01 00:00:00' WHERE connection_id = 2");
        self::assertSame(204, $this->controller()->showsNow(self::routed('GET', $query))->getStatusCode(), 'A sync stored rows after the kept read, so the cell keeps the sync\'s count.');
        self::assertSame([["All\u{a0}correct"], 'Done'], $words($preview->withKeptReads($synced)));
    }

    /**
     * m519i: a Jellyfin server's cell counts from the dialog's kept read as Plex's does, once that
     * read holds the server's episodes of the series. A read that stopped before it read them, as
     * one in an order Tabularr holds no list of does, still says Not read yet, because Tabularr
     * never read what the server shows of the files.
     */
    public function testAJellyfinServersCellCountsWhatTheDialogsReadFound(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $this->jellyfin = new FakeShowOrders();
        $this->jellyfin->numbersByFile = true;
        $this->jellyfin->shown = $this->orders->shown;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'jellyfin-1', 'Den', 'jellyfin')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (1, 3, 'jellyfin', '900', 'j900', '" . self::NOW . "', '" . self::NOW . "')");
        $query = ['connection' => 'jellyfin-1', 'opens' => '1'];
        self::assertSame([204, ''], [($none = $this->controller()->showsNow(self::routed('GET', $query)))->getStatusCode(), $none->getBody()], 'Without a kept count the answer is empty, so the cell keeps what it shows.');

        $this->controller()->series(self::routed('GET', ['connection' => 'jellyfin-1', 'mode' => 'set', 'wish' => 'now']));
        self::assertSame([204, ''], [($none = $this->controller()->showsNow(self::routed('GET', $query)))->getStatusCode(), $none->getBody()], 'The read holds no episode of the series yet.');

        $kept = new KeptOrderRepository($this->main, $this->logger, $this->factory);
        $read = $kept->find(3, 1)->getValue();
        self::assertInstanceOf(KeptOrderRead::class, $read);
        self::assertTrue($kept->keep(3, 1, new KeptOrderRead($read->serverId, $read->readAt, $read->shows, ['900' => $this->orders->shown['900']]))->isSuccess());
        $cell = $this->controller()->showsNow(self::routed('GET', $query))->getBody();

        self::assertStringNotContainsString("Not\u{a0}read\u{a0}yet", $cell);
        self::assertStringContainsString("1\u{a0}not\u{a0}matched<br>3\u{a0}not\u{a0}known", $cell, 'Jellyfin shows S02E02 as no episode, and its connection maps no path to a file on disk, so Tabularr cannot tell the episode of the others.');
        self::assertStringContainsString('hx-get="/partials/title/1/server-shows-wrong?connection=jellyfin-1"', $cell);

        $this->key = '';
        self::assertStringContainsString("1\u{a0}not\u{a0}matched", $this->controller()->showsNow(self::routed('GET', $query))->getBody(), 'A Jellyfin connection without a key counts what was read too.');
    }

    /**
     * m498b item 2: a card's Plex panel said "Plex shows all 60 files as the right episode." from the
     * last read and then "That series is no longer on the media server." when the connection had no
     * address, no key, or was turned off, which made the second sentence false. The series is still
     * where the last read found it, so the panel keeps only that and says nothing it cannot count.
     */
    public function testACardOnAConnectionTabularrCannotUseSaysNothingOfASeriesGone(): void
    {
        $query = ['connection' => 'plex-1', 'wish' => 'order:tvdbDvd', 'server' => 'Plex'];
        foreach (['turned off' => [false, '127.0.0.1'], 'without an address' => [true, '']] as $case => [$enabled, $address]) {
            $this->enabled = $enabled;
            $this->address = $address;
            $body = $this->controller()->wouldShow(self::routed('GET', $query))->getBody();

            self::assertStringNotContainsString('no longer on the media server', $body, 'A connection ' . $case . ' says nothing of the series.');
            self::assertSame('', trim($body), 'A connection ' . $case . ' leaves the panel with what the last read found.');
        }
        $this->enabled = true;
        $this->address = '127.0.0.1';
        self::assertSame('', trim($this->controller()->wouldShow(self::routed('GET', ['connection' => 'gone-1'] + $query))->getBody()), 'A connection that is no longer in Tabularr says nothing either.');
        self::assertStringContainsString('Tabularr has not read Plex&#039;s own list of this order yet.', $this->controller()->wouldShow(self::routed('GET', $query))->getBody());
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG 8.4: the Refresh in Plex of an Episode Matching card's Plex
     * panel says what reads the orders afterwards, the next sync, because no dialog stands open there.
     */
    public function testARefreshFromACardSaysTheNextSyncReadsTheOrders(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $line = $this->controller()->refresh(self::routed('POST', [], ['connection' => 'plex-1', 'from' => 'card']))->getBody();

        self::assertStringContainsString('Plex refreshes the series, and the next sync of it reads the orders it lists.', $line);
        self::assertStringNotContainsString('this dialog', $line);
    }

    public function testTheEpisodesExportAsCsv(): void
    {
        $response = $this->controller()->export(self::routed('GET', ['connection' => 'plex-1', 'wish' => 'order:tvdbDvd']));

        self::assertSame('text/csv; charset=UTF-8', $response->getHeaders()['Content-Type'] ?? '');
        self::assertStringContainsString("Series,Library,File,File Holds,Plex Shows Now,Plex Will Show,Result\r\n", $response->getBody(), 'The dialog reads no watch history, so the file has no column for it.');
        self::assertStringContainsString('Some Show,Library 1,S01E02,Two,Title of plex://b,Title of plex://c,', $response->getBody());
        self::assertMatchesRegularExpression('/^attachment; filename="Some Show( \(\d{4}\))? - TheTVDB \(DVD\)\.csv"/', $response->getHeaders()['Content-Disposition'] ?? '', 'The file is named after the series and the order it shows.');
    }

    /**
     * 519 1: Set in Plex empties the .plexmatch hints Tabularr wrote for the series, and a second
     * Plex server that reads the same folder and shows the series in the hints' order then shows the
     * files they number as the wrong episode, so the dialog names that server before Set Order. A
     * second server that shows another order loses nothing, and neither does any server where the
     * order is the hints' own.
     */
    public function testTheDialogNamesAnotherPlexThatReadsTheHintsASetEmpties(): void
    {
        $folder = str_replace('\\', '/', $this->createTemporaryDirectory('shared-hints'));
        $text = "ep: S01E01: a.mkv\nep: S01E02: b.mkv\n";
        file_put_contents($folder . '/.plexmatch', $text);
        $this->exec("UPDATE media_titles SET title_path = '" . $folder . "' WHERE id = 1");
        $saved = $this->plexmatchRecords()->save(new PlexmatchRecord($folder, 1, PlexmatchState::Written, PlexmatchText::hash($text), [new PlexmatchLine('a.mkv', 1, 1), new PlexmatchLine('b.mkv', 1, 2)], 'tmdbAiring'));
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'plex-2', 'Attic Plex', 'plex')");
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, library_type, episode_order, created_at, updated_at, last_walked_at) VALUES (3, 'plex', '4', 'TV', 'show', 'tmdbAiring', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, guid, created_at, updated_at) VALUES (1, 3, 'plex', '4', '77', '" . $this->orders->guid . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->sharedReader = new FakePlexmatchReader($folder, $folder);

        $warning = 'Setting this order empties the .plexmatch file Tabularr wrote for this series. Attic Plex reads the same folder, so it then shows 2 files as the wrong episode.';
        $html = $this->series(['wish' => 'order:tvdbDvd']);
        self::assertStringContainsString($warning, str_replace("\u{a0}", ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
        self::assertStringContainsString('<span class="option-name"><bdi>Attic Plex</bdi></span> reads the same folder', str_replace('&nbsp;', ' ', $html), 'The server is a connected app\'s name, so it is set as one.');

        $this->exec("UPDATE mediaserver_titles SET remote_episode_order = 'tvdbDvd' WHERE connection_id = 3");
        self::assertStringNotContainsString('data-set-order-hints-elsewhere', $this->series(['wish' => 'order:tvdbDvd']), 'Attic Plex shows another order, so the hints do not help it now.');
        $this->exec("UPDATE mediaserver_titles SET remote_episode_order = '' WHERE connection_id = 3");
        self::assertStringNotContainsString('data-set-order-hints-elsewhere', $this->series(['wish' => 'order:tmdbAiring']), 'The hints are of this order, so the set leaves them.');
    }

    public function testAnOrderStartsTheTaskWithTheConnectionsRow(): void
    {
        $response = $this->controller()->start(new Request('POST', '/', [], [], ['connection' => 'plex-1', 'series' => ['1=best', '1=order:tvdbDvd'], 'save_first' => true, 'put_back' => true, 'preserve' => ['1', 'x'], 'dry_run' => false]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(TaskKeys::of(SetEpisodeOrderSystemTask::class), $this->launched[0]['task_key'] ?? null);
        self::assertSame(['connection_ids' => [2], 'series' => ['1=best', '1=order:tvdbDvd'], 'save_first' => true, 'put_back' => true, 'preserve' => [1], 'dry_run' => false], $this->launched[0]['options'] ?? null);
    }

    /** A Jellyfin connection beside the Plex one, for a test that sets `$jellyfin`. */
    #[\Override]
    protected function orderServers(): OrderServerFactory
    {
        if ($this->jellyfin === null) {
            return parent::orderServers();
        }
        $jellyfin = new Connection('jellyfin-1', 'Den', 'jellyfin', true, '127.0.0.1', 8096, false, '', $this->key, '', allowedChanges: $this->allowed);

        return new OrderServerFactory(new MediaServerShowOrdersRegistry(['jellyfin' => $this->jellyfin, 'plex' => $this->orders]), StubConnectionRegistry::of([$jellyfin, $this->connection()]));
    }

    /**
     * EPISODE-MATCHING-DIALOG-ROWS 2: a Jellyfin series whose order Tabularr holds no listing of, and
     * whose other orders were never fetched, says so with the button that fetches them, the fetch
     * Fetch Other Orders on its card makes. Opening the dialog fetches nothing, and the button's
     * route fetches that one series' orders.
     */
    public function testASeriesWhoseOtherOrdersAreNotFetchedOffersToFetchThemAndOpensWithoutFetching(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $this->jellyfin = new FakeShowOrders();
        $this->jellyfin->numbersByFile = true;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'jellyfin-1', 'Den', 'jellyfin')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (1, 3, 'jellyfin', '900', 'j900', '" . self::NOW . "', '" . self::NOW . "')");
        $open = fn(): string => $this->controller()->series(self::routed('GET', ['connection' => 'jellyfin-1', 'mode' => 'set', 'wish' => 'now']))->getBody();
        $this->row = new EpisodeOrderReviewRow(1, 'Some Show', 2019, '/tv/Some Show', 'ended', EpisodeOrderGroup::Switch, [1 => 2], [], '', '', '', true, tmdbService: 'themoviedb', canFetchOrders: true);

        $html = $open();

        self::assertSame([], $this->fetched, 'Opening the dialog fetches nothing.');
        self::assertStringContainsString('Tabularr has not fetched the other episode orders of this series yet.', $html);
        self::assertStringNotContainsString('Tabularr has no list of the episodes', $html, 'The sentence stands in place of the problem, which says the same.');
        self::assertMatchesRegularExpression('~<button type="button" class="btn btn--sm btn--holds-press" data-action="set-episode-order\.fetch-orders"[^>]*>.*Fetch Other Orders</button>~s', $html);

        $this->row = new EpisodeOrderReviewRow(1, 'Some Show', 2019, '/tv/Some Show', 'ended', EpisodeOrderGroup::Switch, [1 => 2], [], '', '', '', true, tmdbService: 'themoviedb');
        self::assertStringNotContainsString('set-episode-order.fetch-orders', $open(), 'Where every order was fetched, no fetch is offered.');

        $answer = $this->controller()->fetchOrders(self::routed('POST', [], ['connection' => 'jellyfin-1']));
        self::assertSame([200, [1]], [$answer->getStatusCode(), $this->fetched]);
        self::assertSame(422, $this->controller()->fetchOrders((new Request('POST', '/', [], [], []))->withRouteParams(['id' => 'x']))->getStatusCode());
    }

    /**
     * Set Episode Order in Media Servers is the one way to set an order on a server, and Compare
     * Episodes sets nothing, so the path that set Plex in one press, its decision, and the script that
     * followed its run are gone, and nothing can reach a Set that skips the dialog.
     */
    public function testNoPathSetsAnOrderWithoutTheDialog(): void
    {
        $root = dirname(__DIR__, 4);
        $source = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
        self::assertFileDoesNotExist($root . '/src/Web/Presenters/DirectOrderSet.php');
        self::assertStringNotContainsString('function direct(', $source('src/Web/Controllers/SetEpisodeOrderController.php'));
        self::assertStringNotContainsString('set-episode-order/direct', $source('src/Web/Routing/ProviderMatchRoutes.php'));
        self::assertStringNotContainsString('function followRun', $source('web/assets/js/app/set-episode-order.js'));
        self::assertStringNotContainsString('function readNow(', $source('src/Web/Services/SetEpisodeOrderPreview.php'));
        self::assertStringNotContainsString('function plexConnections(', $source('src/Web/Services/SetEpisodeOrderPreview.php'));
        self::assertStringNotContainsString('function recordShownOrder(', $source('src/MediaServer/Repositories/MediaServerTitleRepository.php'));
    }

    public function testSeveralSeriesShowAPageAtATimeAndCountWhatWasKept(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $ids = ['1'];
        for ($id = 2; $id <= 25; $id++) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ($id, 'Show $id', '/tv/Show $id', 'series', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES ($id, 2, 'plex', '" . (1000 + $id) . "', 'plex://show/$id', '" . self::NOW . "', '" . self::NOW . "')");
            $ids[] = (string) $id;
        }
        $this->drawRows('1=order:tvdbDvd', kept: false);
        $this->orders->reads = [];

        $html = $this->dialog(['titles' => implode(',', $ids), 'wish' => 'order:tvdbDvd', 'checked' => '3']);

        self::assertSame([], $this->orders->reads, 'Opening the dialog asks Plex nothing.');
        self::assertSame(25, substr_count($html, '<tbody data-set-order-series='));
        self::assertSame(5, preg_match_all('/<tbody[^>]* hidden>/', $html), 'The series past the first page wait hidden.');
        self::assertStringContainsString('data-set-order-page-size="20"', $html);
        self::assertStringContainsString('data-set-order-page="2"', $html, 'The shared pager moves to the second page.');
        self::assertStringContainsString('<tbody data-set-order-series="3" data-set-order-wish="order:tvdbDvd" data-set-order-checked>', $html);
        self::assertSame(1, substr_count($html, '<input type="checkbox" checked aria-label='), 'Only the series a person checked before starts checked.');
        self::assertStringContainsString('<input type="checkbox" checked aria-label="Show 3"', $html);
        self::assertStringContainsString('data-set-order-read data-set-order-summary data-set-order-order="order:tvdbDvd"', $html);
        self::assertStringContainsString('Kept from an earlier read.', $html);
        self::assertMatchesRegularExpression('/Not Read Yet <span class="segmented-control__count">24<\/span>/', $html);
    }

    public function testRowsDrawOnlyWhatWasKeptWithoutAskingPlexAndReadTheRest(): void
    {
        self::assertSame('', $this->drawRows('1=order:tvdbDvd', kept: true));
        self::assertSame([], $this->orders->reads, 'A series never read is left out and Plex is asked nothing.');

        $read = $this->drawRows('1=order:tvdbDvd', kept: false);
        self::assertStringStartsWith('<tbody data-set-order-series="1" data-set-order-wish="order:tvdbDvd">', $read);
        self::assertStringNotContainsString('data-set-order-kept', $read);
        self::assertStringNotContainsString('Read just now', $read, 'A row does not say when the series was read.');
        self::assertStringNotContainsString('set-episode-order.read-one', $read, 'The toolbar holds the one button that reads the series again.');
        self::assertStringNotContainsString('Out of Date', $read, 'A fresh read is not marked.');
        self::assertStringNotContainsString('<input type="checkbox" checked', $read, 'A series drawn from Plex starts unchecked.');
        self::assertSame(['shows', 'inOrder 900 tvdbDvd', 'episodes 900'], $this->orders->reads);

        $this->orders->reads = [];
        $kept = $this->drawRows('1=order:tvdbDvd', kept: true);
        self::assertStringContainsString('data-set-order-kept', $kept);
        self::assertSame([], $this->orders->reads);
    }

    /** A read more than a week old shows Out of Date beside the name of the series. */
    public function testAnOldReadShowsOutOfDateBesideTheName(): void
    {
        $this->drawRows('1=order:tvdbDvd', kept: false);
        $this->exec('UPDATE runtime.mediaserver_order_reads SET read_at = read_at - ' . (10 * 86400));

        $kept = $this->drawRows('1=order:tvdbDvd', kept: true);

        self::assertMatchesRegularExpression('#<td class="so-name">(?:(?!</td>).)*<span class="badge[^"]*"[^>]*data-tooltip="Tabularr read this series from Plex more than a week ago\."[^>]*>Out of Date</span>\s*</div></td>#s', $kept);
        self::assertStringNotContainsString('data-table__muted">Read ', $kept, 'A row does not say when the series was read.');
    }

    public function testTheCheckNamesTheSeriesThatChangedAndSaysWhenPlexCannotAnswer(): void
    {
        $this->drawRows('1=order:tvdbDvd', kept: false);
        self::assertSame([], $this->forgotten());

        $this->orders->refreshedAt++;
        self::assertSame([1], $this->forgotten());
        self::assertSame('', $this->drawRows('1=order:tvdbDvd', kept: true), 'The series that changed is read again.');

        $this->drawRows('1=order:tvdbDvd', kept: false);
        $this->orders->away = true;
        $response = $this->controller()->check(new Request('POST', '/', [], [], ['connection' => 'plex-1', 'titles' => ['1']]));
        self::assertSame(502, $response->getStatusCode());
        self::assertStringContainsString('so the dialog shows what it read before', $response->getBody());
    }

    public function testReadAgainForgetsWhatWasKept(): void
    {
        $this->drawRows('1=order:tvdbDvd', kept: false);
        $response = $this->controller()->forget(new Request('POST', '/', [], [], ['connection' => 'plex-1', 'titles' => ['1']]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_reads'));
    }

    /**
     * SET-ORDER-WATCH-MARKS 1: Look for New Orders starts a job for the series named and answers its
     * id, and the request itself asks neither TMDB nor Plex, so no web worker waits on them.
     */
    public function testLookForNewOrdersStartsAJobForTheSeriesNamed(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $answer = $this->newOrders(['1', '2']);

        self::assertSame(['job_id' => 4], $answer['data'] ?? null);
        self::assertSame([], $this->fetched, 'TMDB is asked by the job, not by the request.');
        self::assertSame([], $this->orders->asked, 'Plex is asked by the job, not by the request.');
        self::assertSame('Look for New Orders', (new TaskRegistry())->get(Cast::toString($this->launched[0]['task_key'] ?? ''))?->getLabel());
        self::assertSame(['connection_ids' => [2], 'series' => [1, 2]], $this->launched[0]['options'] ?? null);
        self::assertSame(422, $this->controller()->newOrders(new Request('POST', '/', [], [], ['connection' => 'plex-1', 'titles' => []]))->getStatusCode(), 'No series is refused.');
    }

    public function testThePagerShowsOnlyWhenTheSeriesFillMoreThanOnePage(): void
    {
        $two = $this->controller()->pager(new Request('GET', '/', ['page' => '2', 'total' => '45']))->getBody();
        self::assertStringContainsString('data-set-order-page="3"', $two);
        self::assertStringContainsString('data-action="set-episode-order.page"', $two);
        self::assertSame('', trim($this->controller()->pager(new Request('GET', '/', ['page' => '1', 'total' => '20']))->getBody()));
    }

    private function drawRows(string $series, bool $kept): string
    {
        return $this->controller()->rows(new Request('GET', '/', ['connection' => 'plex-1', 'mode' => 'set', 'series' => $series, 'kept' => $kept ? '1' : '0']))->getBody();
    }

    /** What the check forgot of the first series. */
    private function forgotten(): mixed
    {
        $data = self::decoded($this->controller()->check(new Request('POST', '/', [], [], ['connection' => 'plex-1', 'titles' => ['1']]))->getBody())['data'] ?? null;
        self::assertIsArray($data);

        return $data['forgotten'] ?? null;
    }

    /**
     * @param list<string> $titles
     * @return array<array-key, mixed>
     */
    private function newOrders(array $titles): array
    {
        return self::decoded($this->controller()->newOrders(new Request('POST', '/', [], [], ['connection' => 'plex-1', 'titles' => $titles]))->getBody());
    }

    /** @return array<array-key, mixed> */
    private static function decoded(string $body): array
    {
        $decoded = json_decode($body, true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @param array<string, string> $body */
    private function dialog(array $body): string
    {
        return $this->controller()->dialog(new Request('POST', '/', [], [], $body))->getBody();
    }

    /** @param array<string, string> $query */
    private function series(array $query): string
    {
        return $this->controller()->series(self::routed('GET', $query + ['connection' => 'plex-1', 'mode' => 'set']))->getBody();
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $body
     */
    private static function routed(string $method, array $query, array $body = []): Request
    {
        return (new Request($method, '/', $query, [], $body))->withRouteParams(['id' => '1']);
    }

    private function controller(): SetEpisodeOrderController
    {
        $review = self::createStub(EpisodeOrderReview::class);
        $review->method('titleIds')->willReturnCallback(static fn(EpisodeOrderGroup $group): Result => Result::successWithArray($group === EpisodeOrderGroup::Switch ? [1] : []));
        $review->method('linesFor')->willReturnCallback(fn(): Result => Result::successWithArray($this->lines));
        $review->method('rowFor')->willReturnCallback(fn(): Result => Result::successWithNullableObject($this->row, EpisodeOrderReviewRow::class));
        $review->method('available')->willReturn(true);
        $review->method('applyingOrders')->willReturnCallback(fn(): array => $this->applying === '' ? [] : [1 => array_fill(0, 50, $this->applying)]);
        $review->method('renamedReadAt')->willReturnCallback(fn(): string => $this->renamed);
        $review->method('unansweredReadAt')->willReturnCallback(fn(): ?string => $this->silent);
        $review->method('fetchOrders')->willReturnCallback(function (int $titleId): Result {
            $this->fetched[] = $titleId;

            return Result::successWithArray(['TMDB', 'TVDB']);
        });
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $launch): Result {
            $this->launched[] = Cast::toStringKeyedArray($launch);

            return Result::successWithArray(['job_id' => 4]);
        });

        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(fn(string $key): string => $key === 'general.date_format' ? $this->dateFormat : '');

        return new SetEpisodeOrderController(
            $this->preview($review),
            $review,
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            $handler,
            new TaskRegistry(),
            new ResultHandler($this->logger),
            self::createStub(TitleModalArt::class),
            new DateFormatterFactory($config, new AutomaticSettings()),
            $this->logger,
            new PlexmatchSharedFolder(
                $this->plexmatchRecords(),
                new PlexmatchDisk(FileTransferFactory::sameDevice()),
                new PlexmatchSeriesRepository($this->main, $this->logger, $this->factory, self::createStub(EpisodeParserFactory::class), self::createStub(LibraryOptionsFactory::class), new ShownEpisodeRepository($this->main, $this->logger, $this->factory, $this->providerTitles())),
                new PlexmatchReaders($this->sharedReader === null ? [] : ['plex' => $this->sharedReader]),
                new ResultHandler($this->logger),
            ),
        );
    }
}
