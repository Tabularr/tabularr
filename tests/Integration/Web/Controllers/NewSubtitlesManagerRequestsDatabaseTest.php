<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Files\WritePolicy;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysis;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysisService;
use App\MediaProcessing\Subtitles\Checks\SubtitleContentHash;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerFollows;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerFollowsRegistry;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerOffer;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestAction;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestRepository;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestState;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRequest;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSubject;
use App\MediaProcessing\Subtitles\Timing\DialogueCues;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\System\AskSubtitleManagerSystemTask;
use App\Web\Controllers\NewSubtitlesController;
use App\Web\Http\Request;
use App\Web\Services\NewSubtitleTrashWarning;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Speech\SpeechCheckExamples;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * What a New Subtitles row of a subtitle Bazarr downloaded offers and says through the page's own
 * requests, while a Bazarr connection is turned on: Bazarr's own sync after the download, Delete
 * and Blacklist with its confirm, Ask Bazarr to Sync beside a timing alert, a row that waits for
 * Bazarr, and the compare of a sync Bazarr finished.
 *
 * The task that sends the requests never starts, because its launch is replaced, so a test reads
 * what the launch was given.
 */
final class NewSubtitlesManagerRequestsDatabaseTest extends ControllerDatabaseTest
{
    private const int ROW = 1;

    /** @var list<array<mixed>> */
    private array $launches = [];

    protected function definitionOverrides(): array
    {
        return [ConnectionRegistry::class => StubConnectionRegistry::of([new Connection('bazarr', 'Bazarr', 'bazarr', true, 'localhost', 6767, false, '', 'key', '')])];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en']);
        $this->db->exec('UPDATE mediainfo_general_tracks SET duration = 270 WHERE media_file_id = 1');
        $this->db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = 1');
        $this->insert('connections', ['id' => 7, 'config_key' => 'bazarr', 'name' => 'Bazarr', 'type' => 'bazarr']);
        $tasks = $this->createStub(TaskHandler::class);
        $tasks->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launches[] = $input;

            return Result::successWithArray(['job_id' => 5]);
        });
        $this->replaceService(TaskHandler::class, $tasks);
    }

    public function testARowSaysWhatBazarrsOwnSyncMovedAfterTheDownload(): void
    {
        $this->listBazarrFile(self::lines(0));
        $this->insert('media_subtitle_downloads', ['subtitle_hash' => $this->hash(), 'connection_id' => 7, 'outcome' => 'found', 'provider' => 'opensubtitlescom', 'score' => 91.67, 'action' => 'downloaded', 'read_at' => '2026-11-30 10:00:00', 'sync_offset_ms' => 1_300, 'sync_scale' => 1.0]);

        $row = $this->pageRow();

        self::assertStringContainsString('opensubtitlescom, 91.67%', $row);
        self::assertStringContainsString('>Synced by Bazarr<', $row);
        self::assertStringContainsString('Bazarr moved it 1.3 seconds later when it synced the subtitle with the sound of the video after the download.', $row);
    }

    public function testAWaitingBazarrFileOffersDeleteAndBlacklistWhichAsksFirst(): void
    {
        $this->listBazarrFile(self::lines(0));

        $row = $this->pageRow();

        self::assertStringContainsString('aria-label="Delete and Blacklist"', $row);
        self::assertStringContainsString('data-confirm-title="Delete and Blacklist This Subtitle?"', $row);
        self::assertStringContainsString('data-confirm-variant="danger"', $row);
        self::assertStringContainsString('keeps it on its blacklist so it is never downloaded again', $row);
        self::assertStringContainsString('aria-label="Move to Trash"', $row, 'Plain Move to Trash stays.');
    }

    /**
     * A row a scan listed whose subtitle Bazarr's history holds names Bazarr, not the scan, and
     * offers Delete and Blacklist and, beside its timing alert, Ask Bazarr to Sync.
     */
    public function testARowAScanListedWhoseSubtitleBazarrsHistoryHoldsNamesBazarrAndOffersBothRequests(): void
    {
        $this->keepTrackInSync();
        $this->listBazarrFile(self::lines(1_400), 'scan');
        $this->insert('media_subtitle_downloads', ['subtitle_hash' => $this->hash(), 'connection_id' => 7, 'outcome' => 'found', 'provider' => 'opensubtitlescom', 'score' => 91.67, 'action' => 'downloaded', 'read_at' => '2026-11-30 10:00:00']);

        $row = $this->readRow();

        self::assertStringContainsString('From a scan', $row, 'The row still says what listed it.');
        self::assertStringContainsString('Bazarr downloaded this subtitle from opensubtitlescom with a score of 91.67%.', $row);
        self::assertStringContainsString('aria-label="Delete and Blacklist"', $row);
        self::assertStringContainsString('Ask Bazarr to Sync', $row);
    }

    /**
     * A subtitle someone uploaded in Bazarr came from no provider, so its row says so, offers Move
     * to Trash and Ask Bazarr to Sync, and shows Delete and Blacklist off with the reason, and the
     * page refuses one with the reason.
     */
    public function testAnUploadInBazarrOffersMoveToTrashButNoDeleteAndBlacklist(): void
    {
        $this->keepTrackInSync();
        $this->listBazarrFile(self::lines(1_400), 'scan');
        $this->insert('media_subtitle_downloads', ['subtitle_hash' => $this->hash(), 'connection_id' => 7, 'outcome' => 'found', 'provider' => 'manual', 'score' => 100.0, 'action' => 'uploaded', 'read_at' => '2026-11-30 10:00:00']);

        $row = $this->readRow();

        self::assertStringContainsString('>Uploaded in Bazarr<', $row);
        self::assertStringNotContainsString('Uploaded in Scan', $row);
        self::assertStringContainsString('aria-disabled="true" data-tooltip="' . htmlspecialchars(SubtitleManagerOffer::UPLOAD_NOT_BLACKLISTED, ENT_QUOTES) . '" data-row-action="blacklist"', $row, 'Delete and Blacklist is off in its place and says why.');
        self::assertStringNotContainsString('data-confirm-title="Delete and Blacklist This Subtitle?"', $row);
        self::assertStringContainsString('aria-label="Move to Trash"', $row);
        self::assertStringContainsString('Ask Bazarr to Sync', $row);
        $answer = $this->controller()->ask(new Request('POST', '/ui/new-subtitles/ask', body: ['ids' => [(string) self::ROW], 'action' => 'reject']));
        self::assertStringContainsString('so it came from no provider, and a blacklist would keep nothing from being downloaded again', $answer->getBody());
        self::assertSame([], $this->launches);
    }

    /**
     * Both requests make Bazarr change a file in the library, as Delete Title makes Sonarr delete
     * one, so Library Access set to Read Only shows them turned off with the reason, and they send
     * nothing.
     */
    public function testLibraryAccessSetToReadOnlyTurnsTheRequestsOff(): void
    {
        $this->replaceService(WritePolicy::class, FixedWritePolicy::globallyReadOnly());
        $this->keepTrackInSync();
        $this->listBazarrFile(self::lines(1_400));

        $row = $this->readRow();

        self::assertStringContainsString('Ask Bazarr to Sync', $row);
        self::assertStringContainsString('aria-label="Delete and Blacklist"', $row);
        self::assertSame(1, preg_match('/<button [^>]*data-row-action="ask-sync" aria-disabled="true" data-tooltip="' . preg_quote(htmlspecialchars(NameMark::plain(WritePolicy::GLOBAL_READ_ONLY_MESSAGE), ENT_QUOTES), '/') . '"/', $row), 'Ask Bazarr to Sync is off in its place, where the keyboard reaches its reason.');
        self::assertDoesNotMatchRegularExpression('/<button [^>]*\\bdisabled\\b[^>]*data-row-action="ask-sync"/', $row, 'Ask Bazarr to Sync is never disabled, which the keyboard skips.');
        self::assertStringContainsString('aria-disabled="true" data-tooltip="' . htmlspecialchars(NameMark::plain(WritePolicy::GLOBAL_READ_ONLY_MESSAGE), ENT_QUOTES) . '" data-row-action="blacklist"', $row, 'Delete and Blacklist is off in its place, where the keyboard reaches its reason.');
        self::assertStringNotContainsString('/ui/new-subtitles/ask', $row, 'A button that is off sends nothing.');

        // The strip of Edit Subtitles draws its own two buttons off in the same way.
        $strip = $this->controller()->strip(new Request('GET', '/partials/new-subtitles/strip/' . self::ROW, routeParams: ['id' => (string) self::ROW]))->getBody();
        $reason = preg_quote(htmlspecialchars(NameMark::plain(WritePolicy::GLOBAL_READ_ONLY_MESSAGE), ENT_QUOTES), '/');
        foreach (['Ask Bazarr to Sync', 'Delete and Blacklist'] as $name) {
            self::assertSame(1, preg_match('/<button [^>]*aria-disabled="true" data-tooltip="' . $reason . '">(?:(?!<\/button>).)*' . $name . '<\/button>/s', $strip), 'The strip\'s ' . $name . ' is off, where the keyboard reaches its reason.');
        }
        self::assertDoesNotMatchRegularExpression('/<button [^>]*\\sdisabled[\\s=>]/', $strip, 'No button of the strip is disabled, which the keyboard skips.');
        self::assertStringNotContainsString('/ui/new-subtitles/ask', $strip, 'A button of the strip that is off sends nothing.');
    }

    /**
     * The row that waits for the request names the connection the run asks, as the line above the
     * list does, and not the type of subtitle manager.
     */
    public function testAWaitingRowNamesTheConnectionTheLineAboveTheListNames(): void
    {
        $this->replaceService(ConnectionRegistry::class, StubConnectionRegistry::of([new Connection('bazarr', 'Lab Bazarr', 'bazarr', true, 'localhost', 6767, false, '', 'key', '')]));
        $this->listBazarrFile(self::lines(0));

        $answer = $this->controller()->ask(new Request('POST', '/ui/new-subtitles/ask', body: ['ids' => [(string) self::ROW], 'action' => 'reject']));

        self::assertStringContainsString('Tabularr is asking Lab Bazarr to delete and blacklist 1 subtitle', $answer->getBody());
        self::assertStringContainsString('Waiting for Lab Bazarr to delete and blacklist this subtitle and to search for another.', $this->row($answer->getBody()));
        $request = $this->requests()->latestOf([self::ROW => 4])->getValue()[self::ROW] ?? null;
        self::assertNotNull($request);
        self::assertStringContainsString(' data-subtitle-request="' . $request->id . '"', $this->row($answer->getBody()), 'The page draws the row again when the run that sends its request ends.');
    }

    /**
     * The page asks Bazarr nothing while it writes a request and while it draws the row that waits
     * for it, because the task asks Bazarr. A Bazarr that answers late would otherwise hold the
     * page's request, and the row and the line above the list would say nothing until it answered.
     */
    public function testAskingAndDrawingTheWaitingRowAskBazarrNothing(): void
    {
        $asked = 0;
        $this->replaceService(SubtitleManagerFollowsRegistry::class, new SubtitleManagerFollowsRegistry(['bazarr' => new class ($asked) implements SubtitleManagerFollows {
            public function __construct(private int &$asked) {}

            public function types(): array
            {
                return ['bazarr'];
            }

            public function followed(Connection $connection, array $mediaManagers): Result
            {
                $this->asked++;

                return Result::successWithArray([]);
            }
        }]));
        $this->listBazarrFile(self::lines(0));

        $answer = $this->controller()->ask(new Request('POST', '/ui/new-subtitles/ask', body: ['ids' => [(string) self::ROW], 'action' => 'reject']));
        $page = $this->pageRow();

        self::assertStringContainsString('Tabularr is asking Bazarr to delete and blacklist 1 subtitle', $answer->getBody());
        self::assertStringContainsString('Waiting for Bazarr to delete and blacklist this subtitle and to search for another.', $page);
        self::assertSame(0, $asked, 'The page asked Bazarr which media managers it follows.');
    }

    public function testAskingWritesAWaitingRequestStartsTheTaskAndDrawsTheRowWaiting(): void
    {
        $this->listBazarrFile(self::lines(0));

        $answer = $this->controller()->ask(new Request('POST', '/ui/new-subtitles/ask', body: ['ids' => [(string) self::ROW], 'action' => 'reject']));

        self::assertSame(200, $answer->getStatusCode());
        $row = $this->row($answer->getBody());
        self::assertStringContainsString('Waiting for Bazarr to delete and blacklist this subtitle and to search for another.', $row);
        self::assertStringNotContainsString('data-confirm-title="Delete and Blacklist This Subtitle?"', $row, 'A row whose request is on its way offers no second one.');
        self::assertStringContainsString('aria-disabled="true" data-tooltip="Tabularr waits for Bazarr to answer the request it sent for this subtitle." data-row-action="blacklist"', $row);
        self::assertStringContainsString('Tabularr is asking Bazarr to delete and blacklist 1 subtitle and to search for another.', $answer->getBody());
        $request = $this->requests()->latestOf([self::ROW => 4])->getValue()[self::ROW] ?? null;
        self::assertNotNull($request);
        self::assertStringContainsString('id="new-subtitles-notice" class="ns-notice" aria-live="polite" hx-swap-oob="outerHTML" data-subtitle-requests="' . $request->id . '"', $answer->getBody(), 'The line waits for the run that sends the request.');
        self::assertSame([SubtitleManagerRequestAction::Reject, SubtitleManagerRequestState::Waiting, 4], [$request->action, $request->state, $request->mediaFileId]);
        self::assertCount(1, $this->launches);
        self::assertSame([AskSubtitleManagerSystemTask::OPTION_REQUESTS => (string) $request->id], $this->launches[0]['options'] ?? null);

        $again = $this->controller()->ask(new Request('POST', '/ui/new-subtitles/ask', body: ['ids' => [(string) self::ROW], 'action' => 'resync']));
        self::assertStringContainsString("None of these subtitles is a file in Bazarr&#039;s history that waits on the New Subtitles page without a request on its way.", strip_tags($again->getBody()));
        self::assertCount(1, $this->launches);
    }

    /**
     * Every waiting row shows Delete and Blacklist in the same place while a subtitle manager is
     * connected, so no row leaves a gap: a row whose request is on its way shows it off, with its
     * reason, and the list keeps no empty place for it.
     */
    public function testARowWhoseRequestIsOnItsWayShowsDeleteAndBlacklistOffInItsPlace(): void
    {
        $this->listBazarrFile(self::lines(0));

        $page = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody();
        self::assertStringContainsString('<div class="ns-list" data-new-subtitles-list', $page);
        self::assertStringContainsString('data-confirm-title="Delete and Blacklist This Subtitle?"', $this->row($page));

        $answer = $this->controller()->ask(new Request('POST', '/ui/new-subtitles/ask', body: ['ids' => [(string) self::ROW], 'action' => 'reject']));
        $waiting = $this->row($answer->getBody());
        self::assertStringContainsString('aria-label="Delete and Blacklist"', $waiting);
        self::assertStringContainsString('aria-disabled="true"', $waiting);
        self::assertStringNotContainsString('ns-no-blacklist', $waiting);
    }

    /**
     * A row drawn again on its own, as a live update draws it once Bazarr's history of its
     * subtitle is read, shows the same buttons in the same places as the rows of the list:
     * Delete and Blacklist first, off while no subtitle manager offers it and on once Bazarr's
     * history holds the download, then Review, Move to Trash, and Checked.
     */
    public function testARowDrawnAgainOnItsOwnShowsTheButtonsInTheirPlaces(): void
    {
        $this->listBazarrFile(self::lines(0), 'scan');
        $order = ['blacklist', 'review', 'trash', 'check'];

        $listed = $this->pageRow();
        $before = $this->drawnAgain();
        self::assertSame($order, self::buttons($listed));
        self::assertSame($order, self::buttons($before), 'A row drawn again on its own keeps the places of the list.');
        self::assertMatchesRegularExpression('/<button[^>]*aria-disabled="true"[^>]*data-row-action="blacklist"/', $before, 'Delete and Blacklist is off while no history holds the download.');

        $this->insert('media_subtitle_downloads', ['subtitle_hash' => $this->hash(), 'connection_id' => 7, 'outcome' => 'found', 'provider' => 'opensubtitlescom', 'score' => 91.67, 'action' => 'downloaded', 'read_at' => '2026-11-30 10:00:00']);

        $after = $this->drawnAgain();
        self::assertSame($order, self::buttons($after), 'The row that gained Delete and Blacklist keeps the places of the list.');
        self::assertDoesNotMatchRegularExpression('/<button[^>]*aria-disabled="true"[^>]*data-row-action="blacklist"/', $after, 'Delete and Blacklist is on once the history holds the download.');
    }

    public function testASubtitleWhoseTimingIsOffOffersAskBazarrToSync(): void
    {
        $this->keepTrackInSync();
        $this->listBazarrFile(self::lines(1_400));

        $row = $this->readRow();

        self::assertStringContainsString('Runs 1.4 s late', $row);
        self::assertStringContainsString('about 1.4 seconds late against', $row);
        self::assertStringContainsString('data-row-action="ask-sync"', $row);
        self::assertStringContainsString('Ask Bazarr to Sync', $row);
    }

    public function testAFinishedSyncSaysWhatItMovedAndComparesTheSubtitleBeforeAndAfter(): void
    {
        $this->listBazarrFile(self::lines(1_300));
        $id = $this->requests()->add(SubtitleManagerRequestAction::Resync, [self::ROW => 4], time())->getValue()[0];
        self::assertTrue($this->requests()->keepBefore($id, self::srt(self::lines(0)), 'srt')->isSuccess());
        self::assertTrue($this->requests()->end($id, SubtitleManagerRequestState::Done, "Bazarr's sync moved it 1.3 seconds later.", time(), 1_300)->isSuccess());

        $row = $this->pageRow();

        self::assertStringContainsString("Bazarr's sync moved it 1.3 seconds later.", html_entity_decode($row, ENT_QUOTES));
        self::assertStringContainsString('hx-get="/partials/new-subtitles/requests/' . $id . '/compare"', $row);
        $compare = $this->controller()->compareSync((new Request('GET', '/partials/new-subtitles/requests/' . $id . '/compare'))->withRouteParams(['id' => (string) $id]))->getBody();
        self::assertStringContainsString('Before Bazarr', html_entity_decode($compare, ENT_QUOTES));
        self::assertStringContainsString('After Bazarr', html_entity_decode($compare, ENT_QUOTES));
        self::assertStringNotContainsString('copy kept in the trash', $compare);
        self::assertStringContainsString('00:00:06,300', $compare);
    }

    public function testAFailedRequestIsOneShortAlertAndOffersTheButtonsAgain(): void
    {
        $this->listBazarrFile(self::lines(0));
        $id = $this->requests()->add(SubtitleManagerRequestAction::Reject, [self::ROW => 4], time())->getValue()[0];
        self::assertTrue($this->requests()->end($id, SubtitleManagerRequestState::Failed, 'Bazarr did not delete and blacklist the subtitle. Bazarr refused the request.', time())->isSuccess());

        $row = $this->pageRow();

        self::assertStringNotContainsString('ns-request', $row, 'A toast says the sentence, so the row keeps one short alert and no red text.');
        self::assertStringContainsString('Not blacklisted', $row);
        self::assertStringContainsString('data-tooltip="Bazarr did not delete and blacklist the subtitle. Bazarr refused the request."', $row);
        self::assertStringContainsString('aria-label="Delete and Blacklist"', $row);
    }

    /**
     * New Subtitles lists the next download of a video in the row the earlier subtitle left, so a
     * request about the earlier subtitle file stays off the row of the new one.
     */
    public function testARequestAboutAnEarlierSubtitleOfTheRowIsNotShownOnTheNextDownload(): void
    {
        $this->listBazarrFile(self::lines(0));
        $id = $this->requests()->add(SubtitleManagerRequestAction::Reject, [self::ROW => 3], time())->getValue()[0];
        self::assertTrue($this->requests()->end($id, SubtitleManagerRequestState::Done, 'Bazarr deleted the subtitle, keeps it from being downloaded again, and searches for another one.', time())->isSuccess());

        $row = $this->pageRow();

        self::assertStringNotContainsString('Bazarr deleted the subtitle', $row);
        self::assertStringNotContainsString('ns-request', $row);
        self::assertStringContainsString('aria-label="Delete and Blacklist"', $row);
    }

    /**
     * The Move to Trash dialog warns about every file whose row offers Delete and Blacklist: one
     * Bazarr's trigger listed, and one a scan listed whose download record Bazarr's history holds,
     * but not one a person uploaded in Bazarr, nor one with no download record that a scan listed.
     */
    public function testTheTrashWarningCountsTheFilesWhoseRowOffersDeleteAndBlacklist(): void
    {
        $this->listBazarrFile(self::lines(0));
        self::assertSame(1, $this->trashWarning()->managerDownloads([4]));

        $this->db->exec("UPDATE media_new_subtitles SET source_kind = 'scan'");
        self::assertSame(0, $this->trashWarning()->managerDownloads([4]), 'A scan found it, and no subtitle manager holds a record of it.');

        $this->insert('media_subtitle_downloads', ['subtitle_hash' => $this->hash(), 'connection_id' => 7, 'outcome' => 'found', 'provider' => 'opensubtitlescom', 'score' => 91.67, 'action' => 'downloaded', 'read_at' => '2026-11-30 10:00:00']);
        self::assertSame(1, $this->trashWarning()->managerDownloads([4]), 'The history of Bazarr holds its download.');

        $this->db->exec("UPDATE media_subtitle_downloads SET provider = 'manual', action = 'uploaded'");
        self::assertSame(0, $this->trashWarning()->managerDownloads([4]), 'A person uploaded it in Bazarr.');

        self::assertSame(0, $this->trashWarning()->managerDownloads([1, 99]), 'A video and a file with no row count none.');
        self::assertSame(0, $this->trashWarning()->managerDownloads([]));
    }

    /**
     * Edit Subtitles draws its strip again from GET /partials/new-subtitles/strip/{id} when its tree
     * refreshes after a step, so after Clean the strip reads the cleaned file, whose cues the
     * page's row follows to the new version, and no longer says Ads found. The strip has no Clean
     * button of its own, because the action bar above the list has Clean, and a strip that nothing
     * asks a look for has no callout. A row that is gone draws no strip.
     */
    public function testTheStripDrawnAgainAfterCleanShowsNoAdsFound(): void
    {
        $ad = [[150_000, 152_000, 'Advertise your product or brand here, contact www.OpenSubtitles.org today']];
        $this->listBazarrFile([...self::lines(0), ...$ad]);

        $before = $this->controller()->strip(new Request('GET', '/partials/new-subtitles/strip/' . self::ROW, routeParams: ['id' => (string) self::ROW]))->getBody();
        self::assertStringContainsString('data-new-subtitle-id="' . self::ROW . '"', $before);
        self::assertStringContainsString('>Ads found</button>', $before, 'The cleaner would remove the advertisement.');
        self::assertStringContainsString('The cleaner would remove 1 cue as an advertisement, such as &quot;Advertise your product or brand here, contact www.OpenSubtitles.org today&quot;. Clean removes it. Click the alert to open Clean.', $before, 'The tooltip gives the count and an example, and names no dialog, because the person is in Edit Subtitles.');
        self::assertStringNotContainsString('in Edit Subtitles', $before, 'The strip never names the dialog it stands in.');
        self::assertStringContainsString('Clean in Edit Subtitles removes it. Click the alert to open Clean in Edit Subtitles.', $this->readRow(), 'The row of New Subtitles names the dialog, which is not open there.');
        self::assertStringNotContainsString('subtitles.open-clean', $before, 'The strip has no Clean button.');
        self::assertStringNotContainsString('This subtitle waits', $before, 'The strip does not say where the subtitle came from.');

        $cleaned = self::srt(self::lines(0));
        file_put_contents($this->libraryPath . '/Example/episode.en.srt', $cleaned);
        $this->db->exec("UPDATE media_new_subtitles SET subtitle_hash = '" . SubtitleContentHash::ofBytes($cleaned) . "' WHERE id = " . self::ROW);

        $after = $this->controller()->strip(new Request('GET', '/partials/new-subtitles/strip/' . self::ROW, routeParams: ['id' => (string) self::ROW]))->getBody();
        self::assertStringContainsString('id="new-subtitles-strip"', $after);
        self::assertStringNotContainsString('Ads found', $after, 'The strip says nothing of ads once the file is clean.');
        self::assertSame('', $this->controller()->strip(new Request('GET', '/partials/new-subtitles/strip/99', routeParams: ['id' => '99']))->getBody());
    }

    /** @param list<array{int, int, string}> $lines */
    private function listBazarrFile(array $lines, string $source = 'bazarr'): void
    {
        $content = self::srt($lines);
        file_put_contents($this->libraryPath . '/Example/episode.en.srt', $content);
        $this->seedFile(4, 1, $this->libraryPath . '/Example/episode.en.srt');
        $this->db->exec('UPDATE media_files SET library_id = 1');
        $this->insert('media_new_subtitles', [
            'id' => self::ROW, 'media_item_id' => 10, 'media_file_id' => 4, 'track_number' => null,
            'subtitle_hash' => SubtitleContentHash::ofBytes($content), 'source_kind' => $source,
            'reason_kind' => 'new', 'listed_at' => '2026-11-30 10:00:00', 'language' => 'EN',
        ]);
    }

    private function hash(): string
    {
        return Cast::toString($this->db->querySingle('SELECT subtitle_hash FROM media_new_subtitles WHERE id = ' . self::ROW));
    }

    /** @return list<array{int, int, string}> forty spoken lines inside the episode, moved by `$shift` milliseconds */
    private static function lines(int $shift): array
    {
        $lines = [];
        $start = 5_000;
        for ($i = 0; $i < 40; $i++) {
            $lines[] = [$start + $shift, $start + $shift + 1_500, 'English line number ' . $i . '.'];
            $start += 3_000 + crc32('7919:' . $i) % 6_000;
        }

        return $lines;
    }

    /** @param list<array{int, int, string}> $lines */
    private static function srt(array $lines): string
    {
        $time = static fn(int $ms): string => sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1_000) % 60, $ms % 1_000);
        $srt = '';
        foreach ($lines as $i => [$start, $end, $text]) {
            $srt .= ($i + 1) . "\n" . $time($start) . ' --> ' . $time($end) . "\n" . $text . "\n\n";
        }

        return $srt;
    }

    private function requests(): SubtitleManagerRequestRepository
    {
        return $this->service(SubtitleManagerRequestRepository::class);
    }

    private function readRow(): string
    {
        return $this->row($this->controller()->facts(new Request('POST', '/ui/new-subtitles/facts', body: ['ids' => [(string) self::ROW]]))->getBody());
    }

    private function pageRow(): string
    {
        return $this->row($this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody());
    }

    /** The row as the page draws it again on its own, through the rows a live update asks for. */
    private function drawnAgain(): string
    {
        return $this->row($this->controller()->rows(new Request('GET', '/partials/new-subtitles/rows', ['ids' => [(string) self::ROW]]))->getBody());
    }

    /**
     * The buttons of a row's actions in their order, named by what each does.
     *
     * @return list<string>
     */
    private static function buttons(string $row): array
    {
        self::assertSame(1, preg_match('/<span class="ns-actions">(.*?)<\/div>/s', $row, $actions), 'The row draws its buttons, which hold no div.');
        preg_match_all('/<button\b([^>]*)>/', $actions[1] ?? '', $buttons);
        $names = [];
        foreach ($buttons[1] as $attributes) {
            $names[] = match (true) {
                str_contains($attributes, 'data-row-action="blacklist"') => 'blacklist',
                str_contains($attributes, 'data-action="new-subtitles.review"') => 'review',
                str_contains($attributes, 'data-row-action="trash"') => 'trash',
                str_contains($attributes, '/ui/new-subtitles/check') => 'check',
                default => 'other',
            };
        }

        return $names;
    }

    private function row(string $html): string
    {
        self::assertSame(1, preg_match('/<div class="ns-row[^"]*" id="new-subtitle-' . self::ROW . '".*?(?=<div class="ns-row|<div id="new-subtitles-notice"|$)/s', $html, $match), 'The response draws the row.');

        return $match[0] ?? '';
    }

    private function trashWarning(): NewSubtitleTrashWarning
    {
        return $this->service(NewSubtitleTrashWarning::class);
    }

    private function controller(): NewSubtitlesController
    {
        return $this->service(NewSubtitlesController::class);
    }

    /**
     * Gives the episode an English text track that a check found in sync with the audio and whose
     * text is at hand, so the timing comparison has a track to compare the row's subtitle with.
     */
    private function keepTrackInSync(): void
    {
        $this->insert('mediainfo_text_tracks', ['media_file_id' => 1, 'stream_order' => 2, 'format' => 'UTF-8', 'codec_id' => 'S_TEXT/UTF8', 'language' => 'eng']);
        $dialogue = array_map(static fn(array $line): array => ['start' => $line[0], 'end' => $line[1], 'text' => hash('sha256', DialogueCues::visibleText($line[2]))], self::lines(0));
        $analysis = $this->createStub(EmbeddedSubtitleAnalysisService::class);
        $analysis->method('ready')->willReturn(['text:order:2' => new EmbeddedSubtitleAnalysis('text:order:2', 'srt', 'signature', array_column($dialogue, 'end'), $dialogue, true, true, false, null)]);
        $this->replaceService(EmbeddedSubtitleAnalysisService::class, $analysis);
        $size = RowCast::int($this->db->querySingle('SELECT file_size FROM media_files WHERE id = 1'));
        $mtime = RowCast::int($this->db->querySingle('SELECT file_mtime FROM media_files WHERE id = 1'));
        $subject = new SpeechCheckSubject(1, SubtitleComparisonRequest::stamp($size, $mtime), 'en', null, '', 2);
        $this->insert('runtime.cache_speech_checks', [
            'subject_key' => $subject->key(), 'media_file_id' => 1, 'video_stamp' => $subject->videoStamp, 'stream_order' => 2,
            'subtitle_language' => 'en', 'asked_at' => '2026-12-09 10:00:00', 'checked_at' => '2026-12-09 10:01:00', 'result_json' => SpeechCheckExamples::late(40)->toJson(),
        ]);
    }
}
