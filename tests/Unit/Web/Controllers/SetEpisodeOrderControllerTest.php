<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Connections\Registry\ConnectionChange;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchState;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\SetEpisodeOrderSystemTask;
use App\Web\Controllers\SetEpisodeOrderController;
use App\Web\Http\Request;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\TitleModalArt;
use Tests\Support\EpisodeOrderDatabaseTest;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\CheckedViewRenderer;

/** The Set Episode Order in Plex, Pin to TheTVDB, and Undo Episode Order dialogs, and the run they start. */
final class SetEpisodeOrderControllerTest extends EpisodeOrderDatabaseTest
{
    /** @var list<array<string, mixed>> */
    private array $launched = [];

    /** @var list<int> the series whose orders were fetched from TMDB again */
    private array $fetched = [];

    /** The date format of Settings the dialog's days follow. */
    private string $dateFormat = DateFormatter::FORMAT_ISO;

    public function testOneSeriesOpensWithOneBoxAndReadsItselfFromPlex(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders, ConnectionChange::WatchHistory];
        $html = $this->dialog(['titles' => '1']);

        self::assertStringContainsString('Some Show, in Plex.', $html);
        self::assertStringContainsString('data-set-order-series="1" data-set-order-wish=""', $html);
        self::assertStringContainsString('data-set-order-allowed', $html);
        self::assertStringContainsString('id="set-episode-order-preserve" checked data-set-order-writes="1"', $html);
        self::assertStringContainsString('Preserve Watch History for This Series', $html);
        self::assertStringContainsString('Watch history stays as it is, because no file becomes a different episode.', $html);
        self::assertStringNotContainsString('set-episode-order-put-back', $html);
        self::assertStringNotContainsString('Dry Run', $html);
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
     * other columns. The order menu is as wide as its longest order, Best Fit of Each Series.
     */
    public function testTheListOfSeriesKeepsItsColumnsAndTheMenuFitsEveryOrder(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Zebra', '/tv/Zebra', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (2, 2, 'plex', '777', 'plex://show/ffff', '" . self::NOW . "', '" . self::NOW . "')");
        $html = $this->dialog(['titles' => '1,2']);

        self::assertStringContainsString('<colgroup><col class="so-series__check"><col class="so-series__name"><col class="so-series__now"><col class="so-series__new"><col class="so-series__libraries"><col class="so-series__episodes"><col class="so-series__watch"><col class="so-series__again"></colgroup>', $html);
        self::assertMatchesRegularExpression('#<th class="data-table__fit so-check"><input type="checkbox" id="set-episode-order-select-all" aria-label="Check every series the filter shows"[^>]* data-set-order-check-all data-action-change="set-episode-order.check-all"></th>#', $html);
        self::assertStringContainsString('<th>Watch History</th><th class="data-table__fit so-again">Read Again</th></tr></thead>', $html);
        self::assertStringNotContainsString('<input type="checkbox" checked', $html, 'Every series starts unchecked.');
        self::assertStringContainsString('<td class="so-name"><span class="so-name__text" title="Zebra" data-title-value>Zebra</span></td>', $html);
        self::assertStringContainsString('<select class="control control--sm so-wish" aria-label="Order for every series"', $html);

        $read = $this->drawRows('1=order:tvdbDvd', kept: false);
        self::assertMatchesRegularExpression('#<span class="so-name__text" title="([^"]+)" data-title-value>\1</span>#', $read);
        self::assertMatchesRegularExpression('#<td class="data-table__muted so-now" title="([^"]+)" data-title-value data-so-label="Order Now">\1</td>#', $read);
    }

    /**
     * The order menu above the list is as wide as its longest order, and its text stops as far from
     * the arrow's cell as it starts from the menu's left edge, so Best Fit of Each Series never runs
     * into the arrow.
     */
    public function testTheOrderMenuLeavesRoomBeforeItsArrow(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/set-episode-order.css');


        // The small select sets its own padding with `select.control.control--sm`, so the rule names as much.
        self::assertMatchesRegularExpression('/\.list-toolbar \.so-wish \{[^}]*width: auto;[^}]*\}\s*(?:\/\*[^*]*\*\/\s*)?\.list-toolbar select\.control\.so-wish \{\s*padding-right: calc\(var\(--ctl-chevron-cell\) \+ var\(--ctl-padding-x-compact\)\);/s', $css);
    }

    /**
     * One series puts its settings in a strip over the list, each over the column it changes, and
     * its list in a box that scrolls on its own, where a row lights under the pointer and holds one
     * line.
     */
    public function testOneSeriesStandsItsSettingsOverTheColumnsTheyChange(): void
    {
        $html = $this->series(['wish' => 'order:tvdbDvd']);

        self::assertMatchesRegularExpression('#<div class="so-plan">.*class="so-plan__cell so-plan__now">.*class="so-plan__cell so-plan__new">\s*<label class="so-plan__label" for="set-episode-order-new-1">New Order</label>#s', $html);
        self::assertMatchesRegularExpression('#<div class="list-toolbar so-toolbar">.*<div class="so-scroll">\s*<div data-set-order-of=#s', $html);
        self::assertStringContainsString('data-table--hover data-table--sticky so-list so-episodes', $html);
        self::assertStringContainsString('<col class="so-episodes__watch">', $html);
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
        self::assertStringContainsString('Watch history stays as it is, because no file of the chosen series becomes a different episode.', $html);
    }

    public function testWithoutThePermissionTheDialogSaysWhereItIs(): void
    {
        $html = $this->dialog(['titles' => '1']);

        self::assertStringContainsString('<span class="option-name">Allow Setting Episode Orders</span> is off in Tabularr&#039;s <span class="option-name">Plex</span> connection. Turn&nbsp;it&nbsp;on under Plex Permissions in ' . SettingsPath::Connections->value . '.', $html);
        self::assertStringNotContainsString('data-set-order-allowed', $html);
        self::assertStringNotContainsString('set-episode-order-preserve', $html);
    }

    public function testWithoutWritingTheBoxStillSavesAndSaysWhereThePermissionIs(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $html = str_replace(['&nbsp;', "\u{a0}"], ' ', $this->dialog(['titles' => '1']));

        self::assertStringContainsString('id="set-episode-order-preserve" checked data-set-order-writes="0"', $html);
        self::assertStringContainsString('Allow Writing Watch History is off in Tabularr&#039;s Plex connection, so Tabularr saves the marks and puts nothing back.', strip_tags($html));
        self::assertStringContainsString('Turn it on under Plex Permissions in ' . str_replace("\u{a0}", ' ', SettingsPath::Connections->value) . ' before you set the order', strip_tags($html));
    }

    public function testPinAndUndoUseTheSameBox(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders, ConnectionChange::WatchHistory];
        $pin = $this->dialog(['titles' => '1', 'mode' => 'pin']);
        $undo = $this->dialog(['titles' => '1', 'mode' => 'undo']);

        self::assertStringContainsString('Pin to TVDB', $pin);
        self::assertStringContainsString('data-set-order-wish="pin"', $pin);
        self::assertStringContainsString('has not been seen yet', $pin);
        self::assertStringContainsString('id="set-episode-order-preserve" checked', $pin);
        self::assertStringContainsString('id="set-episode-order-preserve" checked', $undo);
    }

    /** The day Plex stops offering TheTVDB's orders follows the date format of Settings, as the Order tab's does. */
    public function testPinNamesTheDayInTheDateFormatOfSettings(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];
        $this->dateFormat = DateFormatter::FORMAT_ISO;
        $html = $this->dialog(['titles' => '1', 'mode' => 'pin']);

        self::assertStringContainsString('Plex offers TVDB data until 2026-12-03,', $html);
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

        self::assertStringContainsString('another Plex server than the one at this address now', $other);
        self::assertStringContainsString('data-set-order-blocked', $other);
        self::assertStringNotContainsString('data-set-order-blocked', $same);
    }

    public function testASeriesNoPlexHoldsSaysSo(): void
    {
        self::assertStringContainsString('No Plex connection holds this series.', $this->dialog(['titles' => '77']));
    }

    public function testASeriesListsEachFileBeforeAndAfterWithItsMarks(): void
    {
        $this->server->mark('1', '5102', new WatchState(true, 1));
        $html = $this->series(['wish' => 'order:tvdbDvd']);

        self::assertStringContainsString('The library&#039;s, The Movie Database (Aired)', $html);
        self::assertStringContainsString('<option value="order:tvdbDvd" selected>TheTVDB (DVD)</option>', $html);
        self::assertStringContainsString('2 watch marks would mix', $html);
        self::assertStringContainsString('Moves to S02E01', $html);
        self::assertStringContainsString('<td class="so-watch" data-so-label="Watch History" title="Moves to S02E01. Robin" data-title-value><div class="so-watch__line"><span class="badge badge--sm badge--warning">Moves to S02E01</span><span class="so-watch__names">Robin</span></div></td>', $html);
        self::assertStringContainsString('data-set-order-order="order:tvdbDvd" data-set-order-preserve', $html);
        self::assertStringNotContainsString('data-set-order-blocked', $html);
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

        self::assertStringContainsString('<td data-so-label="Libraries"><span class="so-library" title="Library 1" data-title-value>Library 1</span><span class="so-library" title="Library 2" data-title-value>Library 2</span></td>', $read);
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/set-episode-order.css');

        self::assertMatchesRegularExpression('/@container \(width >= 960px\) \{.*\.so-series \.so-library \{\s*display: block;\s*overflow: hidden;\s*text-overflow: ellipsis;\s*white-space: nowrap;\s*\}/s', $css);
        self::assertMatchesRegularExpression('/\.so-library \+ \.so-library::before \{\s*content: ", ";\s*\}/', $css, 'Where the columns do not fit, the libraries read as a list.');
    }

    /** The button that opens a row's episodes turns its chevron down while the episodes show, as other rows that open do. */
    public function testTheExpandButtonsChevronTurnsWhenTheRowOpens(): void
    {
        $read = $this->drawRows('1=order:tvdbDvd', kept: false);

        self::assertMatchesRegularExpression('/<button type="button" class="btn btn--ghost btn--sm btn--icon so-expand" aria-expanded="false"[^>]*data-action="set-episode-order\.open">/', $read);
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/set-episode-order.css');
        self::assertMatchesRegularExpression('/\.so-expand\[aria-expanded="true"\] > i \{\s*transform: rotate\(90deg\);\s*\}/', $css);
    }

    public function testASeriesInTwoLibrariesSaysWhatThatMeans(): void
    {
        $this->orders->items = ['900' => '1', '901' => '2'];
        $html = $this->series(['wish' => 'order:tvdbDvd']);

        self::assertStringContainsString('both of its libraries', $html);
        self::assertStringContainsString('title="Library 1, Library 2" data-title-value>Library 1, Library 2</span>', $html);
        self::assertStringContainsString('data-set-order-library="901"', $html);
    }

    public function testTheAccountsThatCannotBePutBackAreNamed(): void
    {
        $this->server->unread = [new UnreadWatchAccount('Alex', 'No access.')];
        $html = $this->controller()->accounts(new Request('GET', '/', ['connection' => 'plex-1']))->getBody();

        self::assertStringContainsString('The watch history of Alex can be neither saved nor put back. No&nbsp;access.', $html);
        self::assertStringNotContainsString('access-of-', $html);
        self::assertStringNotContainsString('no order is set', $html);

        $this->server->unread = [new UnreadWatchAccount('Home users and friends', 'plex.tv could not be reached.', failed: true)];
        $html = $this->controller()->accounts(new Request('GET', '/', ['connection' => 'plex-1']))->getBody();
        self::assertStringContainsString('With Preserve Watch History checked, no order is set until they can be read.', str_replace(['&nbsp;', "\u{a0}"], ' ', $html));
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

    public function testTheEpisodesExportAsCsv(): void
    {
        $response = $this->controller()->export(self::routed('GET', ['connection' => 'plex-1', 'wish' => 'order:tvdbDvd']));

        self::assertSame('text/csv; charset=UTF-8', $response->getHeaders()['Content-Type'] ?? '');
        self::assertStringContainsString('Some Show,Library 1,S01E02,Two,Title of plex://b,Title of plex://c,', $response->getBody());
        self::assertMatchesRegularExpression('/^attachment; filename="Some Show( \(\d{4}\))? - TheTVDB \(DVD\)\.csv"/', $response->getHeaders()['Content-Disposition'] ?? '', 'The file is named after the series and the order it shows.');
    }

    public function testAnOrderStartsTheTaskWithTheConnectionsRow(): void
    {
        $response = $this->controller()->start(new Request('POST', '/', [], [], ['connection' => 'plex-1', 'series' => ['1=best', '1=order:tvdbDvd'], 'save_first' => true, 'put_back' => true, 'preserve' => ['1', 'x'], 'dry_run' => false]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(TaskKeys::of(SetEpisodeOrderSystemTask::class), $this->launched[0]['task_key'] ?? null);
        self::assertSame(['connection_ids' => [2], 'series' => ['1=best', '1=order:tvdbDvd'], 'save_first' => true, 'put_back' => true, 'preserve' => [1], 'dry_run' => false], $this->launched[0]['options'] ?? null);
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
        self::assertStringNotContainsString('Read just now', $read, 'The time of the read is only in the tooltip of the button that reads the series again.');
        self::assertMatchesRegularExpression('#<td class="data-table__fit so-again">\s*<span class="so-read" data-set-order-read-at="\d+">\s*<button type="button" class="btn btn--ghost btn--sm btn--icon" data-action="set-episode-order.read-one" aria-label="Read [^"]+ Again from Plex" data-tooltip="Read [^"]+ Again from Plex\. Tabularr read this series from Plex less than a minute ago\."#', $read);
        self::assertDoesNotMatchRegularExpression('#<td class="so-name">(?:(?!</td>).)*set-episode-order\.read-one#s', $read, 'The name cell holds only the name and the button that opens the episodes.');
        self::assertStringNotContainsString('<input type="checkbox" checked', $read, 'A series drawn from Plex starts unchecked.');
        self::assertSame(['shows', 'inOrder 900 tvdbDvd', 'episodes 900'], $this->orders->reads);

        $this->orders->reads = [];
        $kept = $this->drawRows('1=order:tvdbDvd', kept: true);
        self::assertStringContainsString('data-set-order-kept', $kept);
        self::assertSame([], $this->orders->reads);
    }

    /** A read more than a week old shows Out of Date beside the button that reads the series again, in the row's last column. */
    public function testAnOldReadShowsOutOfDateBesideTheReadAgainButton(): void
    {
        $this->drawRows('1=order:tvdbDvd', kept: false);
        $this->exec('UPDATE runtime.mediaserver_order_reads SET read_at = read_at - ' . (10 * 86400));

        $kept = $this->drawRows('1=order:tvdbDvd', kept: true);

        self::assertMatchesRegularExpression('#<td class="data-table__fit so-again">\s*<span class="so-read" data-set-order-read-at="\d+">\s*<span class="badge[^"]*"[^>]*>Out of Date</span>\s*<button type="button" class="btn btn--ghost btn--sm btn--icon" data-action="set-episode-order.read-one"[^>]* data-tooltip="Read [^"]+ Again from Plex\. Tabularr read this series from Plex more than a week ago, so Plex may show something else now\."#', $kept);
        self::assertStringNotContainsString('data-table__muted">Read ', $kept, 'Only the tooltip says when the series was read.');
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

    public function testLookForNewOrdersFetchesTheOrdersAndAsksPlexToRefreshTheSeries(): void
    {
        $this->drawRows('1=order:tvdbDvd', kept: false);
        self::assertSame(['refreshed' => false, 'allowed' => false, 'fetched' => true, 'problems' => []], $this->newOrders()['data'] ?? null, 'Without the permission Plex is not asked to refresh.');
        self::assertSame([1], $this->fetched);
        self::assertSame([], $this->orders->asked);
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_reads'), 'The series is read again either way.');

        $this->allowed = [ConnectionChange::EpisodeOrders];
        $this->drawRows('1=order:tvdbDvd', kept: false);
        self::assertSame(['refreshed' => true, 'allowed' => true, 'fetched' => true, 'problems' => []], $this->newOrders()['data'] ?? null);
        self::assertSame(['refresh 900'], $this->orders->asked);
        self::assertSame(0, (int) $this->db->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_order_reads'));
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

    /** @return array<array-key, mixed> */
    private function newOrders(): array
    {
        return self::decoded($this->controller()->newOrders(self::routed('POST', [], ['connection' => 'plex-1']))->getBody());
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
        $review->method('linesFor')->willReturn(Result::successWithArray([]));
        $review->method('available')->willReturn(true);
        $review->method('fetchOrders')->willReturnCallback(function (int $titleId): Result {
            $this->fetched[] = $titleId;

            return Result::success();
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
        );
    }
}
