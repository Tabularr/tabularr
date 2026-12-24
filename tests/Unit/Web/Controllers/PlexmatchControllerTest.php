<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTitleRef;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\Models\MediaManagerFileRename;
use App\MediaManager\PlexmatchWarnings;
use App\MediaServer\Plexmatch\PlexmatchDecider;
use App\MediaServer\Plexmatch\PlexmatchLine;
use App\MediaServer\Plexmatch\PlexmatchRecord;
use App\MediaServer\Plexmatch\PlexmatchSeries;
use App\MediaServer\Plexmatch\PlexmatchState;
use App\MediaServer\Plexmatch\PlexmatchStatus;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeMap\FileNamedOtherwise;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderScore;
use App\MetadataProvider\EpisodeRename\EpisodeRenamePlanner;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Metadata\RemovePlexmatchFiles;
use App\Tasks\User\Metadata\WriteNfoFiles;
use App\Tasks\User\Metadata\WritePlexmatchFiles;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Web\Controllers\PlexmatchController;
use App\Web\Http\Request;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeOrderUser;
use App\Web\Presenters\RenameInSonarrPreview;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\EpisodeOrderCards;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\EpisodeRenameOnCard;
use App\Web\Services\NfoScheduleOffer;
use App\Web\Services\RenameInSonarr;
use App\Web\Services\SetEpisodeOrderPreview;
use App\Web\Services\TaskLiveNotices;
use App\Web\Services\WrongEpisodeReview;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\Web\CheckedViewRenderer;

/** The Order tab's block and its two commands, over the real views. */
final class PlexmatchControllerTest extends TestCase
{
    private bool $offered = false;

    private int $added = 0;

    private bool $addFails = false;

    /** @var list<array<array-key, mixed>> */
    private array $launched = [];

    private bool $refuses = false;

    /** @var EpisodeOrderReviewRow|Result<EpisodeOrderReviewRow>|null The series on Episode Matching as a press finds it. */
    private EpisodeOrderReviewRow|Result|null $row = null;

    protected function setUp(): void
    {
        $this->row = self::cardRow(0, [0]);
    }

    /** @var list<FileNamedOtherwise> The files Rename in Sonarr covers. */
    private array $named = [];

    /** @var list<array<string, mixed>> the live updates sent */
    private array $published = [];

    /** @var array<string, MediaManagerFileRename> Sonarr's rename preview. */
    private array $sonarrNames = [];

    /**
     * Rename in Sonarr lists each file as one set, its name now over the one Sonarr would give it or
     * over the sentence that Sonarr keeps it, in a dialog as wide as the names, with the sentence
     * under the list, and its Rename button names how many files Sonarr renames and sends only those.
     */
    public function testRenameInSonarrListsTheNamesSonarrWouldGive(): void
    {
        $folder = '/tv/Some Show/Season 01/';
        $this->named = [new FileNamedOtherwise(1, 102, $folder . 'S01E02 - Bo Fight.mkv', 'S01E02 - Bo Fight.mkv'), new FileNamedOtherwise(1, 103, $folder . 'S01E03 - Kept.mkv', 'S01E03 - Kept.mkv')];
        $this->sonarrNames = [$folder . 'S01E02 - Bo Fight.mkv' => MediaManagerFileRename::rename(9, $folder . 'S01E02 - Bo Fight.mkv', $folder . 'S01E02 - The Quicksand Girlfriend.mkv')];

        $body = $this->controller(null)->renameInSonarr(new Request('GET', '/partials/title/1/rename-in-sonarr', [], [], [], ['id' => '1']))->getBody();

        self::assertStringContainsString('Rename in Sonarr', $body);
        self::assertStringContainsString('modal-size--elastic', $body);
        self::assertStringNotContainsString('<table', $body);
        self::assertStringContainsString('<div class="name-change"><div><bdi>S01E02 - Bo Fight.mkv</bdi></div><div><bdi>S01E02 - The Quicksand Girlfriend.mkv</bdi></div></div>', $body);
        self::assertStringContainsString('<div class="name-change"><div><bdi>S01E03 - Kept.mkv</bdi></div><div class="name-change__kept">Sonarr keeps this name</div></div>', $body);
        self::assertStringContainsString('<p class="eo-rename__does">' . ViewEscape::escape(RenameInSonarrPreview::RENAMES) . '</p>', $body);
        self::assertStringNotContainsString('watching', $body, 'Sonarr has each file on its episode, so the dialog never asks a person to watch one.');
        self::assertStringContainsString('>Rename 1 File</button>', $body);
        self::assertStringContainsString('&quot;file_ids&quot;:&quot;102&quot;', $body);
        self::assertStringContainsString('>Cancel</button>', $body);
    }

    public function testRenameInSonarrWithNothingToRenameSaysWhyAndOffersOnlyClose(): void
    {
        $this->named = [];

        $body = $this->controller(null)->renameInSonarr(new Request('GET', '/partials/title/1/rename-in-sonarr', [], [], [], ['id' => '1']))->getBody();

        self::assertStringContainsString(ViewEscape::escape(RenameInSonarrPreview::NONE), $body);
        self::assertStringContainsString('modal-size--md', $body, 'A sentence alone is a compact dialog.');
        self::assertStringNotContainsString('modal-size--elastic', $body);
        self::assertStringNotContainsString('data-row-action="rename-in-sonarr"', $body, 'No Rename button.');
        self::assertStringNotContainsString('>Cancel</button>', $body);
    }

    public function testRenameInSonarrsRenameQueuesTheTaskOnTheListedFiles(): void
    {
        $this->named = [new FileNamedOtherwise(1, 102, '/tv/Some Show/Season 01/S01E02 - Bo Fight.mkv', 'S01E02 - Bo Fight.mkv')];
        $this->sonarrNames = ['/tv/Some Show/Season 01/S01E02 - Bo Fight.mkv' => MediaManagerFileRename::rename(9, '/tv/Some Show/Season 01/S01E02 - Bo Fight.mkv', '/tv/Some Show/Season 01/S01E02 - The Quicksand Girlfriend.mkv')];

        $body = $this->controller(null)->startRenameInSonarr(new Request('POST', '/ui/title/1/rename-in-sonarr', [], [], ['file_ids' => '102,999'], ['id' => '1']))->getBody();

        self::assertStringContainsString('<span class="option-name">Rename Files in Media Manager</span> is queued for 1 file.', $body);
        self::assertStringContainsString('Tabularr left out 1 file of the list, because it changed in Sonarr since the list was drawn.', $body, 'The dialog never queues fewer files than it listed without saying so, because the list is no longer shown.');
        self::assertStringContainsString('modal-size--md', $body);
        self::assertStringNotContainsString('name-change', $body);
        self::assertSame([['task_key' => (new TaskRegistry())->keyFor(RenameFilesInMediaManager::class), 'media_file_ids' => [102], 'trigger_source' => 'manual']], $this->launched);
    }

    /**
     * The answer that the rename is queued also puts the run's line on the series' card, where the
     * server draws it from the run's record on every redraw, and tells the other open pages, so each
     * card is drawn again in its place when that run ends and shows the names the rename gave.
     */
    public function testRenameInSonarrsQueuedRenameMarksTheCardAsWaiting(): void
    {
        $this->named = [new FileNamedOtherwise(1, 102, '/tv/Some Show/Season 01/S01E02 - Bo Fight.mkv', 'S01E02 - Bo Fight.mkv')];
        $this->sonarrNames = ['/tv/Some Show/Season 01/S01E02 - Bo Fight.mkv' => MediaManagerFileRename::rename(9, '/tv/Some Show/Season 01/S01E02 - Bo Fight.mkv', '/tv/Some Show/Season 01/S01E02 - The Quicksand Girlfriend.mkv')];

        $body = $this->controller(null)->startRenameInSonarr(new Request('POST', '/ui/title/1/rename-in-sonarr', [], [], ['file_ids' => '102'], ['id' => '1']))->getBody();

        self::assertMatchesRegularExpression('~<div hx-swap-oob="innerHTML:#episode-card-1 \[data-card-runs\]"><div class="inline-status inline-status--sm" role="status" data-card-run="1">.*?Rename Files in Media Manager</span> is queued for this series\.</span></div></div>~s', $body);
        self::assertSame([[[1], true, 1]], array_map(static fn(array $event): array => [$event['title_ids'], $event['redraw'], $event['run_id']], $this->published));
    }

    public function testRenameInSonarrThatQueuedNothingLeavesTheCardAsItIs(): void
    {
        $body = $this->controller(null)->startRenameInSonarr(new Request('POST', '/ui/title/1/rename-in-sonarr', [], [], ['file_ids' => ''], ['id' => '1']))->getBody();

        self::assertStringNotContainsString('hx-swap-oob', $body);
    }

    public function testNothingShowsWhereTheAppWroteNoFile(): void
    {
        self::assertSame('', $this->controller(null)->block($this->get())->getBody());
    }

    public function testTheBlockSaysHowManyFilesItTellsPlexAndListsThem(): void
    {
        $body = $this->controller(self::record())->block($this->get())->getBody();

        self::assertStringContainsString('tells Plex the TMDB number of 2 files.', $body);
        self::assertStringContainsString('ep: S01E03: Season 02/&lt;b&gt;.mkv', $body);
        self::assertStringContainsString('/ui/title/1/plexmatch/remove', $body);
        self::assertStringNotContainsString('Write Again', $body);
    }

    public function testAFileWithNoLineYetOffersWriteAgain(): void
    {
        $body = $this->controller(self::record(), ['Season 02/new.mkv'])->block($this->get())->getBody();

        self::assertStringContainsString('1 file has no line yet, because it is new or renamed', $body);
        self::assertStringContainsString('/ui/title/1/plexmatch/write', $body);
        self::assertStringContainsString('3 files have no line yet, because they are new or renamed', $this->controller(self::record(), ['a', 'b', 'c'])->block($this->get())->getBody());
    }

    public function testAnEmptiedFileSaysWhatItWaitsFor(): void
    {
        $body = $this->controller(new PlexmatchRecord('/tv/Show', 1, PlexmatchState::Emptied, 'h', [], 'tmdbAiring'))->block($this->get())->getBody();

        self::assertStringContainsString('is empty and waits until Plex has read that.', $body);
        self::assertStringNotContainsString('Show Files', $body);
    }

    public function testTheCommandsQueueTheTaskForTheSeriesFolder(): void
    {
        $controller = $this->controller(self::record());

        self::assertStringContainsString('Write .plexmatch Files is queued for this series.', $controller->write($this->post())->getBody());
        self::assertStringContainsString('Remove .plexmatch Files is queued for this series.', $controller->remove($this->post())->getBody());
        $keys = new TaskRegistry();
        self::assertSame([
            ['task_key' => $keys->keyFor(WritePlexmatchFiles::class), 'target_paths' => ['/tv/Some Show'], 'trigger_source' => 'manual'],
            ['task_key' => $keys->keyFor(RemovePlexmatchFiles::class), 'target_paths' => ['/tv/Some Show'], 'trigger_source' => 'manual'],
        ], $this->launched);
    }

    public function testARefusedLaunchIsSaid(): void
    {
        $this->refuses = true;

        self::assertStringContainsString('The library is read only.', $this->controller(self::record())->write($this->post())->getBody());
        self::assertSame(400, $this->controller(self::record())->write(new Request('POST', '/x', [], [], [], []))->getStatusCode());
    }

    public function testAPanelActionOfACardQueuesItsTaskForTheSeriesFolder(): void
    {
        $controller = $this->controller(self::record());

        $plexmatch = $controller->queuePanelAction($this->panelAction('write-plexmatch'));
        $rename = $controller->queuePanelAction($this->panelAction('rename'));

        self::assertStringContainsString('Write .plexmatch Files is queued for this series.', $plexmatch->getBody());
        self::assertStringContainsString('role="status"', $plexmatch->getBody());
        self::assertStringContainsString('<span class="option-name">Rename Files to Episode Order</span> is queued for this series.', $rename->getBody());
        $keys = new TaskRegistry();
        self::assertSame([
            ['task_key' => $keys->keyFor(WritePlexmatchFiles::class), 'target_paths' => ['/tv/Some Show'], 'trigger_source' => 'manual'],
            ['task_key' => $keys->keyFor(RenameToEpisodeOrder::class), 'target_paths' => ['/tv/Some Show'], 'trigger_source' => 'manual'],
        ], $this->launched);
    }

    /**
     * A-CARD-IN-AN-OLD-TAB-ACTS-FOR-THE-ORDER-IT-SHOWS: a task acts for the order in use, so a card that
     * shows another order than the one in use by now starts nothing. It is drawn again in its own place,
     * open on its order, with one sentence that says the order was changed and nothing was started.
     *
     * @param \Closure(): (EpisodeOrderReviewRow|Result<EpisodeOrderReviewRow>|null) $row The series as it is at the press.
     */
    #[DataProvider('pressesInAnOldTab')]
    public function testAPressOnACardWhoseOrderIsNoLongerInUseStartsNothing(string $action, \Closure $row, string $cardOrder, string $says): void
    {
        $this->row = $row();

        $answer = $this->controller(self::record())->queuePanelAction($this->panelAction($action, $cardOrder));

        self::assertSame($says === '' ? 1 : 0, count($this->launched));
        if ($says === '') {
            self::assertStringContainsString('is queued for this series.', $answer->getBody());

            return;
        }
        self::assertStringContainsString($says, $answer->getBody());
        self::assertSame(['#episode-card-1', 'outerHTML'], [$answer->getHeaders()['HX-Retarget'] ?? null, $answer->getHeaders()['HX-Reswap'] ?? null]);
        if ($this->row instanceof EpisodeOrderReviewRow) {
            self::assertStringContainsString('id="episode-card-1"', $answer->getBody());
            self::assertStringContainsString('data-done-notice="' . $says . '" data-done-tone="error"', $answer->getBody());
            self::assertSame($this->row->lineOf($cardOrder) !== null, str_contains($answer->getBody(), 'data-card-panels'), 'The card stays open on its order while the series has it.');
        }
    }

    /** @return iterable<string, array{string, \Closure(): (EpisodeOrderReviewRow|Result<EpisodeOrderReviewRow>|null), string, string}> */
    public static function pressesInAnOldTab(): iterable
    {
        $dvd = 'themoviedb|dvd:5eb730';
        $tabularr = 'The order was changed in Tabularr after this card was drawn, so nothing was started.';
        $plex = 'The order was changed in Plex after this card was drawn, so nothing was started.';
        yield 'Tabularr was set to another order' => ['rename', static fn() => self::cardRow(1, [0]), $dvd, $tabularr];
        yield 'Plex alone was, and the rename follows Tabularr' => ['rename', static fn() => self::cardRow(0, [1]), $dvd, ''];
        yield 'the series no longer has the order' => ['rename', static fn() => self::cardRow(0, [0]), 'themoviedb|alternate:gone', $tabularr];
        yield 'the press names no order' => ['rename', static fn() => self::cardRow(0, [0]), '', $tabularr];
        yield 'Plex was set to another order' => ['write-plexmatch', static fn() => self::cardRow(0, [1]), $dvd, $plex];
        yield 'one of two Plex servers was' => ['write-plexmatch', static fn() => self::cardRow(0, [0, 1]), $dvd, $plex];
        yield 'Plex shows an order with no row' => ['write-plexmatch', static fn() => self::cardRow(0, [null]), $dvd, $plex];
        yield 'Tabularr alone was, and the hints follow Plex' => ['write-plexmatch', static fn() => self::cardRow(1, [0, 0]), $dvd, ''];
        yield 'the order of Plex was not read again yet' => ['write-plexmatch', static fn() => self::cardRow(0, [null], true), $dvd, ''];
        yield 'the orders cannot be read' => ['rename', static fn() => Result::databaseFailure('locked'), $dvd, 'The episode orders of this series could not be read, so nothing was started.'];
        yield 'the series has no card any more' => ['rename', static fn() => null, $dvd, 'This series has no episode orders any more, so nothing was started.'];
    }

    public function testAPanelActionThatQueuesNothingIsRefused(): void
    {
        $controller = $this->controller(self::record());

        self::assertSame(400, $controller->queuePanelAction($this->panelAction('use-order'))->getStatusCode(), 'Use is a request of its own, not a task.');
        self::assertSame(400, $controller->queuePanelAction($this->panelAction('nothing'))->getStatusCode());
        self::assertSame([], $this->launched);

        $this->refuses = true;
        self::assertStringContainsString('The library is read only.', $controller->queuePanelAction($this->panelAction('rename'))->getBody());
    }

    public function testTheLiveNoticesOfATaskAreDrawn(): void
    {
        $key = (new TaskRegistry())->keyFor(WritePlexmatchFiles::class);

        self::assertStringContainsString('Sonarr &lt;i&gt; writes them too.', $this->controller(null)->liveNotices(new Request('GET', '/x', ['task_key' => $key], [], [], []))->getBody());
        self::assertSame('', trim($this->controller(null)->liveNotices(new Request('GET', '/x', ['task_key' => 'ffffffff'], [], [], []))->getBody()));
        self::assertTrue(TaskLiveNotices::has(WritePlexmatchFiles::class));
        self::assertFalse(TaskLiveNotices::has(RemovePlexmatchFiles::class));
    }

    /** Write NFO Files offers its schedule once there are files to keep current, and adds it on a click alone. */
    public function testWriteNfoFilesOffersTheScheduleThatKeepsItsFilesCurrent(): void
    {
        $key = (new TaskRegistry())->keyFor(WriteNfoFiles::class);
        $request = new Request('GET', '/x', ['task_key' => $key], [], [], []);

        $this->offered = false;
        self::assertStringNotContainsString('Add Monthly Schedule', $this->controller(null)->liveNotices($request)->getBody());
        $this->offered = true;
        $offer = $this->controller(null)->liveNotices($request)->getBody();
        self::assertStringContainsString('monthly run of Rewrite Own Files Only keeps it current.', $offer);
        self::assertStringContainsString('hx-post="/ui/tasks/live-notices/nfo-schedule"', $offer);
        self::assertSame(0, $this->added, 'Nothing is added by looking.');

        $added = $this->controller(null)->addNfoSchedule(new Request('POST', '/x', [], [], [], []))->getBody();
        self::assertSame(1, $this->added);
        self::assertStringContainsString('Keep NFO Files Current is added, and it runs on the 15th of every month at 03:00.', $added);
        self::assertStringContainsString('changes it.', $added);

        $this->addFails = true;
        self::assertStringContainsString('library holds a file Tabularr wrote yet.', $this->controller(null)->addNfoSchedule(new Request('POST', '/x', [], [], [], []))->getBody());
    }

    /** @param list<string> $missing */
    private function controller(?PlexmatchRecord $record, array $missing = []): PlexmatchController
    {
        $logger = new SpyLogger();
        $status = self::createStub(PlexmatchStatus::class);
        $status->method('of')->willReturn($record === null ? Result::success() : Result::successWithArray(['record' => $record, 'missing' => $missing]));
        $decider = self::createStub(PlexmatchDecider::class);
        $decider->method('series')->willReturn(Result::successWithObject(new PlexmatchSeries(1, 'Some Show', '/tv/Some Show', false, false, true, false)));
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $launch): Result {
            $this->launched[] = $launch;

            return $this->refuses ? Result::invalidArgumentFailure('The library is read only.') : Result::successWithArray(['job_id' => 1]);
        });
        $warnings = self::createStub(PlexmatchWarnings::class);
        $warnings->method('all')->willReturn(['Sonarr <i> writes them too.']);
        $offer = self::createStub(NfoScheduleOffer::class);
        $offer->method('isOffered')->willReturnCallback(fn(): bool => $this->offered);
        $offer->method('add')->willReturnCallback(function (): Result {
            $this->added++;

            return $this->addFails ? Result::invalidArgumentFailure('No library holds a file Tabularr wrote yet.') : Result::successWithInt(5);
        });

        return new PlexmatchController(
            $status,
            $decider,
            $handler,
            new TaskRegistry(),
            new TaskLiveNotices($warnings, $offer, $this->connections()),
            $offer,
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            new ResultHandler($logger),
            $logger,
            $this->renameInSonarr($handler, $logger),
            self::createStub(\App\Web\Services\ReorderFiles::class),
            $this->seriesRuns(),
            $this->cards($logger),
        );
    }

    /** A Sonarr that does not allow release profiles, a Radarr that does, and a Plex, which offers no such permission. */
    private function connections(): \App\Connections\Registry\ConnectionRegistry
    {
        $connection = static fn(string $id, string $name, string $type, \App\Connections\Registry\ConnectionChange ...$allowed): \App\Connections\Registry\Connection => new \App\Connections\Registry\Connection($id, $name, $type, true, 'host', 1, false, '', 'key', '', allowedChanges: array_values($allowed));
        $registry = self::createStub(\App\Connections\Registry\ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn([
            $connection('sonarr_attic', 'Attic <Sonarr>', 'sonarr', \App\Connections\Registry\ConnectionChange::FileQualities),
            $connection('radarr_main', 'Main Radarr', 'radarr', \App\Connections\Registry\ConnectionChange::ReleaseProfiles),
            $connection('plex_main', 'Plex', 'plex'),
        ]);

        return $registry;
    }

    /** The cards of a series whose row is `$row`. */
    private function cards(SpyLogger $logger): EpisodeOrderCards
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('rowFor')->willReturnCallback(fn(): Result => $this->row instanceof Result ? $this->row : Result::successWithNullableObject($this->row, EpisodeOrderReviewRow::class, ''));
        $kept = self::createStub(SetEpisodeOrderPreview::class);
        $kept->method('withKeptReads')->willReturnArgument(0);

        return new EpisodeOrderCards(
            $orders,
            $kept,
            new EpisodeRenameOnCard(self::createConfiguredStub(EpisodeRenamePlanner::class, ['plan' => Result::successWithObject(new \App\MetadataProvider\EpisodeRename\SeriesRenamePlan(1, 'Some Show', '/tv/Some Show', 'DVD', null))]), new ResultHandler($logger)),
            self::createStub(WrongEpisodeReview::class),
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            new ResultHandler($logger),
        );
    }

    /**
     * A series Tabularr numbers by `$tabularr` and two Plex servers show in `$plex`, TMDB's DVD order at
     * 0 and its Aired order at 1. A null order of Plex is one the series has no row for.
     *
     * @param list<int|null> $plex
     */
    private static function cardRow(int $tabularr, array $plex, bool $orderUnread = false): EpisodeOrderReviewRow
    {
        $users = [new EpisodeOrderUser(EpisodeOrderUser::TABULARR, 'Tabularr', 'Tabularr numbers this series by it.', $tabularr)];
        foreach ($plex as $index => $line) {
            $users[] = (new EpisodeOrderUser('plex', 'Plex ' . $index, 'It shows this series.', $line, orderUnread: $orderUnread))->asServer(EpisodeOrderUser::SHOW_ORDER, 2 + $index, 'Plex', [0, 1], true, connectionKey: 'plex_' . $index);
        }

        return new EpisodeOrderReviewRow(1, 'Some Show', 2017, '/tv/Some Show', 'ended', EpisodeOrderGroup::Needs, [1 => 30], [
            new EpisodeOrderLine('themoviedb', 'TMDB', 'DVD', 'dvd:5eb730', [1 => 30], new EpisodeOrderScore(23, 7, 0, 0, null), false, best: true),
            new EpisodeOrderLine('themoviedb', 'TMDB', 'Aired', 'aired:', [1 => 30], new EpisodeOrderScore(20, 10, 0, 0, null), false),
        ], '', '', '', true, tmdbService: 'themoviedb', tmdbId: '1396', usedBy: $users);
    }

    /** The runs of a series over no database, whose live updates are kept in `$published`. */
    private function seriesRuns(): \App\Web\Services\SeriesRuns
    {
        $publisher = self::createStub(\App\Realtime\Mercure\MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(function (string $topic, \App\Realtime\Mercure\MercureEvent $event): Result {
            $this->published[] = $event->toArray();

            return Result::success();
        });

        return new \App\Web\Services\SeriesRuns(self::createStub(\App\Tasks\Jobs\TaskJobRepository::class), new TaskRegistry(), $publisher, new ResultHandler(new SpyLogger()));
    }

    /** Each connection that would stop a real run of Add Locking Tags has the button that opens it. */
    public function testAddLockingTagsNamesTheConnectionsThatDoNotAllowIt(): void
    {
        $key = (new TaskRegistry())->keyFor(\App\Tasks\User\Manage\LockTitlesToReleases::class);
        $body = $this->controller(null)->liveNotices(new Request('GET', '/x', ['task_key' => $key], [], [], []))->getBody();

        self::assertStringContainsString('Allow Adding Release Profiles', $body);
        self::assertStringContainsString('Attic &lt;Sonarr&gt;', $body);
        self::assertStringContainsString('edit_connection=sonarr_attic', $body);
        self::assertStringNotContainsString('Main Radarr', $body);
        self::assertStringNotContainsString('Plex', $body);
    }

    private function renameInSonarr(TaskHandler $handler, SpyLogger $logger): RenameInSonarr
    {
        $map = self::createStub(EpisodeMapRepository::class);
        $map->method('namedOtherwiseFiles')->willReturnCallback(fn(): Result => Result::successWithArray($this->named === [] ? [] : [1 => $this->named]));
        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturn('/tv/Some Show');
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $processor = self::createStub(ServarrProcessor::class);
        $processor->method('resolveTitle')->willReturn(Result::successWithObject(new ServarrTitleRef(new ServarrContext($meta, '/tv/Some Show', 'http://host', 'key', 1, 'Sonarr'), 34)));
        $planner = self::createStub(ServarrFileRenameProcessor::class);
        $planner->method('plan')->willReturnCallback(fn(): Result => Result::successWithArray($this->sonarrNames));
        $commands = MediaManagerPorts::servarrCommands($processor, self::createStub(ServarrCommandProcessor::class), $planner);

        return new RenameInSonarr($map, $paths, MediaManagerPorts::servarrTitles($commands, $logger), MediaManagerPorts::servarrRenamers($commands), $handler, new TaskRegistry(), new ResultHandler($logger));
    }

    private static function record(): PlexmatchRecord
    {
        return new PlexmatchRecord('/tv/Show', 1, PlexmatchState::Written, 'h', [new PlexmatchLine('Season 02/<b>.mkv', 1, 3), new PlexmatchLine('Season 02/c.mkv', 1, 4)], 'tmdbAiring', false, '2026-11-23 12:00:00');
    }

    private function get(): Request
    {
        return new Request('GET', '/partials/title/1/plexmatch', [], [], [], ['id' => '1']);
    }

    private function panelAction(string $action, string $cardOrder = 'themoviedb|dvd:5eb730'): Request
    {
        return new Request('POST', '/ui/title/1/episode-panels/' . $action, [], [], ['card_order' => $cardOrder, 'view_group' => ''], ['id' => '1', 'action' => $action]);
    }

    private function post(): Request
    {
        return new Request('POST', '/ui/title/1/plexmatch/write', [], [], [], ['id' => '1']);
    }
}
