<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Connections\Registry\ConnectionChange;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\MediaServer\WatchHistory\WatchAccountKind;
use App\MediaServer\WatchHistory\WatchHistorySave;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\MediaServer\WatchHistory\WatchRestoreAction;
use App\MediaServer\WatchHistory\WatchRestoreLine;
use App\MediaServer\WatchHistory\WatchRestorePreview;
use App\MediaServer\WatchHistory\WatchRestoreReport;
use App\MediaServer\WatchHistory\WatchRestoreRequest;
use App\MediaServer\WatchHistory\WatchState;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\WatchHistoryRestoreSystemTask;
use App\Tasks\System\WatchHistorySaveSystemTask;
use App\Web\Controllers\WatchHistoryController;
use App\Web\Http\Request;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\WatchHistoryDatabaseTest;
use Tests\Support\Web\CheckedViewRenderer;

/** The Watch History section: its table, its dialogs, and the runs they start. */
final class WatchHistoryControllerTest extends WatchHistoryDatabaseTest
{
    /** @var list<array<string, mixed>> */
    private array $launched = [];

    private ?string $refuse = null;

    public function testTheTableNamesEachSaveAndWhoWasNotRead(): void
    {
        self::assertStringContainsString('No watch history has been saved yet.', $this->controller()->table(self::get())->getBody());

        $this->server->unread = [new UnreadWatchAccount('Alex', 'Friends outside the Plex Home are left alone.')];
        $save = $this->saved();
        $html = $this->controller()->table(self::get())->getBody();

        self::assertStringContainsString('<bdi>Plex</bdi>, everything', $html);
        self::assertStringContainsString('2 accounts', $html);
        self::assertStringContainsString('data-tooltip="Alex: Friends outside the Plex Home are left alone."', $html);
        self::assertStringContainsString('data-watch-save="' . $save->name . '"', $html);
        self::assertStringNotContainsString('Robin', $html, 'The table says nothing of who watched.');
    }

    /**
     * With no media server to read from, the empty table and the dialog say what to do in the same
     * words the Save Watch History button's tooltip uses, rather than offering a first save.
     */
    public function testWithNoServerTheTableAndTheDialogSayWhatToDo(): void
    {
        $this->enabled = false;
        $reason = "Turn on Plex on the Settings\u{00A0}→\u{00A0}Connections page first.";

        $table = $this->controller()->table(self::get())->getBody();
        self::assertStringContainsString('No watch history has been saved yet. ' . $reason, $table);
        self::assertStringNotContainsString('writes the first file', $table);
        self::assertStringContainsString('No media server is connected and enabled. ' . $reason, $this->controller()->saveDialog(self::get())->getBody());

        $this->enabled = true;
        self::assertStringContainsString('writes the first file', $this->controller()->table(self::get())->getBody());
    }

    /**
     * Each answer of the table carries Save Watch History out of band, so a server turned on in
     * another tab lights the button in the section header up when the table is read again.
     */
    public function testTheTableSendsSaveWatchHistoryAsTheServersAreNow(): void
    {
        $this->enabled = false;
        $off = $this->controller()->table(self::get())->getBody();
        self::assertMatchesRegularExpression('~<button id="watch-history-save"[^>]*aria-disabled="true"[^>]*hx-swap-oob="true">~', $off);

        $this->enabled = true;
        $on = $this->controller()->table(self::get())->getBody();
        self::assertMatchesRegularExpression('~<button id="watch-history-save"[^>]*data-action="watch-history.open-save"[^>]*hx-swap-oob="true">~', $on);
        self::assertStringNotContainsString('aria-disabled', $on);
    }

    /**
     * A save whose server is off or gone keeps its Restore button, drawn unavailable with the reason
     * as its tooltip and no action, so the keyboard reaches it and pressing it opens nothing.
     */
    public function testARowWhoseServerIsOffHoldsItsRestoreBackWithTheReason(): void
    {
        $save = $this->saved();
        $this->enabled = false;
        $html = str_replace('&nbsp;', ' ', $this->controller()->table(self::get())->getBody());

        self::assertMatchesRegularExpression('~<button class="btn btn--sm" type="button" aria-disabled="true" data-tooltip="Plex is off\. Turn it on in Settings\x{00A0}→\x{00A0}Connections\.">Restore…</button>~u', $html);
        self::assertStringNotContainsString('data-watch-save="' . $save->name . '"', $html);
    }

    /**
     * A usable media server whose connection has no row in the database cannot be named in a run,
     * so the dialog says that Tabularr could not find the connection and how to write it, rather
     * than that no media server is connected.
     */
    public function testTheSaveDialogSaysWhenTheConnectionRowIsMissing(): void
    {
        $this->exec('DELETE FROM connections WHERE id = 2');

        $html = $this->controller()->saveDialog(self::get())->getBody();

        self::assertStringNotContainsString('No media server is connected', $html);
        self::assertStringContainsString('Tabularr could not find the connection Plex in its database.', $html);
    }

    public function testTheSaveDialogOffersEveryMediaServerByItsRow(): void
    {
        $html = $this->controller()->saveDialog(self::get())->getBody();

        self::assertStringContainsString('&quot;value&quot;:&quot;2&quot;,&quot;label&quot;:&quot;Plex&quot;', $html);
        self::assertStringContainsString('id="watch-history-keep" class="control" type="number" min="0" max="1000" value="10"', $html);
    }

    public function testAFriendIsReadWithTheAccessOfTheServerOwner(): void
    {
        $this->server->kinds = ['1' => WatchAccountKind::Owner, '2' => WatchAccountKind::Friend];
        $html = $this->controller()->accounts(new Request('GET', '/', ['connection' => '2']))->getBody();

        self::assertStringContainsString('<td class="data-table__fit">Friend</td>', $html);
        self::assertSame(1, substr_count($html, 'Access of the server owner'));
        self::assertStringContainsString('is asked of Plex for this run and forgotten when it ends.', $html);
    }

    public function testTheAccountsSayWhoCannotBeReadAndHoldNoAccess(): void
    {
        $this->server->unread = [new UnreadWatchAccount('Alex', 'Friends outside the Plex Home are left alone.')];
        $html = $this->controller()->accounts(new Request('GET', '/', ['connection' => '2']))->getBody();

        self::assertStringContainsString('data-watch-account="1"', $html);
        self::assertStringContainsString('Friends outside the Plex Home are left alone.', $html);
        self::assertStringNotContainsString('access-of-', $html);
        self::assertStringContainsString('Connection 9&nbsp;is off, deleted, or not a media server.', $this->controller()->accounts(new Request('GET', '/', ['connection' => '9']))->getBody());
        self::assertStringContainsString('Every account of each media server is saved.', $this->controller()->accounts(new Request('GET', '/', ['connection' => '0']))->getBody());
    }

    public function testASaveAndARestoreStartTheirTasksWithWhatWasChosen(): void
    {
        $this->controller()->save(new Request('POST', '/', [], [], ['connection' => 2, 'account_ids' => ['1'], 'keep' => 3]));
        $this->controller()->restore(new Request('POST', '/', [], [], ['account_ids' => ['1'], 'title_ids' => [7, 'x'], 'clear' => true, 'dry_run' => true], ['name' => 'watch-history-1']));
        $this->controller()->restore(new Request('POST', '/', [], [], [], ['name' => 'watch-history-1']));

        self::assertSame(
            [
                [TaskKeys::of(WatchHistorySaveSystemTask::class), ['connection_ids' => [2], 'accounts' => ['1'], 'keep' => 3]],
                [TaskKeys::of(WatchHistoryRestoreSystemTask::class), ['save' => 'watch-history-1', 'accounts' => ['1'], 'title_ids' => [7], 'clear' => true, 'dry_run' => true]],
                [TaskKeys::of(WatchHistoryRestoreSystemTask::class), ['save' => 'watch-history-1', 'accounts' => [], 'title_ids' => [], 'clear' => false, 'dry_run' => false]],
            ],
            array_map(static fn(array $input): array => [$input['task_key'] ?? '', $input['options'] ?? []], $this->launched),
        );
    }

    public function testARunThatIsRefusedSaysWhy(): void
    {
        $this->refuse = 'Allow Writing Watch History is off.';
        $response = $this->controller()->restore(new Request('POST', '/', [], [], [], ['name' => 'watch-history-1']));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Allow Writing Watch History is off.', $response->getBody());
    }

    public function testTheRestoreDialogNamesTheTitlesAndWhatStopsIt(): void
    {
        $save = $this->saved();
        $html = $this->controller()->restoreDialog(self::get($save->name))->getBody();

        self::assertStringContainsString('&quot;label&quot;:&quot;Some Show&quot;', $html);
        self::assertStringContainsString('Allow Writing Watch History is off in Tabularr&#039;s Plex connection. Open&nbsp;Plex on the Connections page of Settings, and turn on Allow Writing Watch History under Plex Permissions.', $html);
        self::assertStringNotContainsString('data-watch-allowed', $html);
        self::assertStringContainsString('data-watch-connected', $html, 'A dry run needs no permission.');
        self::assertStringContainsString('Plex takes no date', $html);

        $this->allowed = [ConnectionChange::WatchHistory];
        self::assertStringContainsString('data-watch-allowed', $this->controller()->restoreDialog(self::get($save->name))->getBody());
        self::assertSame(404, $this->controller()->restoreDialog(self::get('../' . $save->name))->getStatusCode());

        $this->enabled = false;
        $html = $this->controller()->restoreDialog(self::get($save->name))->getBody();
        self::assertStringContainsString('Plex is off. Turn it on', str_replace('&nbsp;', ' ', $html));
        self::assertStringNotContainsString('data-watch-connected', $html, 'A server that is off is not compared either.');
    }

    /** A save made on another library database offers no titles to choose, and the dialog says why. */
    public function testTheRestoreDialogOfASaveFromAnotherDatabaseOffersNoTitles(): void
    {
        $save = $this->saved();
        $this->installation = 'fedcba9876543210';

        $html = $this->controller()->restoreDialog(self::get($save->name))->getBody();

        self::assertStringNotContainsString('Some Show', $html);
        self::assertMatchesRegularExpression('/id="watch-history-chosen-titles"[^>]*disabled/', $html);
        self::assertStringContainsString('library database is not the one this watch history was saved from', $html);
    }

    public function testThePreviewIsTheOneOfTheRunThatWasAskedFor(): void
    {
        $save = $this->saved();
        $preview = new WatchRestorePreview(9, 1_000, new WatchRestoreRequest(dryRun: true));
        $report = new WatchRestoreReport();
        $report->begin('1', 'Robin');
        $report->addUnread(new UnreadWatchAccount('Sam', 'The server no longer has this account.', '2', true));
        $preview->finish($report);
        self::assertTrue((new WatchHistoryStore($this->logger))->writePreview($save, $preview)->isSuccess());

        $html = $this->controller()->preview(new Request('GET', '/', ['job' => '9'], [], [], ['name' => $save->name]))->getBody();
        self::assertStringContainsString('data-watch-preview="9" data-watch-changes="0"', $html);
        self::assertStringContainsString('Cannot be read', $html);
        self::assertStringContainsString('id="watch-history-lines" hx-swap-oob="true"', $html);

        self::assertStringNotContainsString('Will Lose Marks', $html);
        $lost = new WatchRestoreLine('1', 'Robin', 'Marked by hand', new WatchState(false, 1, 500), new WatchState(true, 1, 500), WatchRestoreAction::Change, '', new WatchState(false, 1, 500));
        $preview->add($lost);
        $report->add($lost);
        self::assertTrue((new WatchHistoryStore($this->logger))->writePreview($save, $preview)->isSuccess());
        $html = (string) preg_replace('/\s+/', ' ', $this->controller()->preview(new Request('GET', '/', ['job' => '9'], [], [], ['name' => $save->name]))->getBody());
        self::assertStringContainsString('aria-pressed="true" data-action="watch-history.group" data-watch-group="lose">Will Lose Marks', $html);
        self::assertStringContainsString('<div data-watch-lines="lose">', $html);
        self::assertStringContainsString('<div data-watch-lines="change" hidden>', $html);
        self::assertMatchesRegularExpression('~Marked by hand</td>.*Mark as unwatched</td>~', $html);
        self::assertStringContainsString('data-watch-changes="1"', $html);

        $other = $this->controller()->preview(new Request('GET', '/', ['job' => '8'], [], [], ['name' => $save->name]))->getBody();
        self::assertStringNotContainsString('data-watch-preview', $other);
    }

    public function testADeletedSaveLeavesTheTable(): void
    {
        $save = $this->saved();

        self::assertStringContainsString('No watch history has been saved yet.', $this->controller()->delete(self::get($save->name))->getBody());
        self::assertNull((new WatchHistoryStore($this->logger))->find($save->name));
    }

    private function saved(): WatchHistorySave
    {
        $this->server->mark('1', '5101', new WatchState(true, 1));
        $this->server->mark('2', '5102', new WatchState(true, 1));
        $saved = $this->saver()->save($this->connection(), 'Save Watch History');
        self::assertTrue($saved->isSuccess(), $saved->getMessage());

        return $saved->getValue();
    }

    private static function get(string $name = ''): Request
    {
        return new Request('GET', '/', [], [], [], ['name' => $name]);
    }

    private function controller(): WatchHistoryController
    {
        $tasks = self::createStub(TaskHandler::class);
        $tasks->method('launch')->willReturnCallback(function (array $input): Result {
            /** @var array<string, mixed> $input */
            $this->launched[] = $input;

            return $this->refuse === null ? Result::successWithArray(['job_id' => 9, 'status' => 'queued']) : Result::invalidArgumentFailure($this->refuse);
        });

        return new WatchHistoryController(
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            new WatchHistoryStore($this->logger),
            $this->servers(),
            $this->histories(),
            StubConnectionRegistry::of([$this->connection()]),
            $this->watchFiles(),
            $this->databases(),
            $tasks,
            new TaskRegistry(),
            $this->logger,
            new ResultHandler($this->logger),
        );
    }
}
