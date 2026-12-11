<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Web\Controllers\NewSubtitlesController;
use App\Web\Controllers\SubtitleManagerController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use Tests\Support\Subtitles\FixedSubtitleComparisons;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * Checked and Ignore in the strip of Edit Subtitles walk through the subtitles the dialog shows
 * that wait on New Subtitles: each answers with the strip of the next subtitle that still waits,
 * skipping one already checked, and says that none is left once the last one is marked, which
 * closes the dialog. A count beside Checked says how many of the walk's subtitles still wait.
 * Every mark names the row it marked as checked, here and to other tabs, which draw that row as
 * checked at once from GET /partials/new-subtitles/rows.
 */
final class NewSubtitlesWalkDatabaseTest extends ControllerDatabaseTest
{
    private const int ENGLISH = 1;
    private const int FRENCH = 2;
    private const int TRACK = 3;
    private const array WALK = ['1', '2', '3'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedFile(4, 1, $this->libraryPath . '/Example/episode.en.srt');
        $this->seedFile(5, 1, $this->libraryPath . '/Example/episode.fr.srt');
        $this->db->exec('UPDATE media_files SET library_id = 1');
        foreach (['en', 'fr'] as $language) {
            file_put_contents($this->libraryPath . '/Example/episode.' . $language . '.srt', "1\n00:00:01,000 --> 00:00:02,000\nHello.\n");
        }
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en,fr', 'new_subtitles.list_embedded' => '1']);
        $this->replaceService(SubtitleComparisonService::class, new FixedSubtitleComparisons(SubtitleComparison::noReference(time())));
        foreach ([[self::ENGLISH, 4, null, 'EN'], [self::FRENCH, 5, null, 'FR'], [self::TRACK, 1, 2, 'EN']] as [$id, $file, $track, $language]) {
            $this->insert('media_new_subtitles', [
                'id' => $id, 'media_item_id' => 10, 'media_file_id' => $file, 'track_number' => $track,
                'subtitle_hash' => 'hash-' . $id, 'source_kind' => $track === null ? 'scan' : 'embedded',
                'reason_kind' => 'new', 'listed_at' => '2026-11-28 10:00:00', 'language' => $language,
            ]);
        }
    }

    public function testCheckedMovesOnToTheNextSubtitleThatWaitsAndClosesTheDialogAfterTheLast(): void
    {
        $first = $this->checkInStrip(self::ENGLISH);
        self::assertStringContainsString('data-new-subtitle-id="' . self::FRENCH . '"', $first->getBody(), 'The strip shows the next subtitle.');
        self::assertStringContainsString('>2 of 3 still wait<', $first->getBody());
        self::assertSame(['new-subtitles-changed' => ['checked' => [self::ENGLISH]], 'new-subtitles-walk' => ['marked' => self::ENGLISH, 'checked' => true, 'next' => self::FRENCH]], self::trigger($first));

        $second = $this->checkInStrip(self::FRENCH);
        self::assertStringContainsString('data-new-subtitle-id="' . self::TRACK . '"', $second->getBody());
        self::assertStringContainsString('>1 of 3 still waits<', $second->getBody());

        $last = $this->checkInStrip(self::TRACK);
        self::assertSame(['marked' => self::TRACK, 'checked' => true, 'next' => 0], self::trigger($last)['new-subtitles-walk'] ?? null, 'None is left, so the dialog closes.');
        self::assertStringContainsString('This subtitle is marked as checked.', $last->getBody());
        foreach ([self::ENGLISH, self::FRENCH, self::TRACK] as $id) {
            self::assertNotNull($this->column($id, 'checked_at'));
        }
    }

    public function testCheckedSkipsASubtitleAlreadyCheckedAndComesBackRoundToOneBeforeIt(): void
    {
        $this->db->exec("UPDATE media_new_subtitles SET checked_at = '2026-11-29 10:00:00' WHERE id = " . self::TRACK);

        $response = $this->checkInStrip(self::FRENCH);

        $walk = self::trigger($response)['new-subtitles-walk'] ?? null;
        self::assertIsArray($walk);
        self::assertSame(self::ENGLISH, $walk['next'] ?? null);
        self::assertStringContainsString('data-new-subtitle-id="' . self::ENGLISH . '"', $response->getBody());
    }

    /**
     * Ignore moves on too, and names its row as ignored in the same update a mark sends, so the
     * page in this tab and in every other tab draws it ignored in its place on Waiting, where it
     * reads "Ignored just now", is crossed out as a checked row is, and wears the Ignored badge.
     */
    public function testIgnoreMovesOnTooAndNamesItsRowAsIgnoredWhichThePagesDrawInItsPlace(): void
    {
        $published = [];
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(static function (string $topic, MercureEvent $event) use (&$published): Result {
            $published[] = $event->toArray();

            return Result::noOp('Recorded.');
        });
        $this->replaceService(MercurePublisher::class, $publisher);

        $response = $this->controller()->ignore(new Request('POST', '/ui/new-subtitles/ignore', body: ['ids' => [self::ENGLISH], 'strip' => '1', 'walk' => self::WALK]));

        self::assertSame(['new-subtitles-changed' => ['ignored' => [self::ENGLISH]], 'new-subtitles-walk' => ['marked' => self::ENGLISH, 'checked' => false, 'next' => self::FRENCH]], self::trigger($response));
        self::assertNotNull($this->column(self::ENGLISH, 'ignored_at'));
        self::assertSame([[], [self::ENGLISH]], [$published[0]['checked'] ?? null, $published[0]['ignored'] ?? null]);

        $rows = $this->controller()->rows(new Request('GET', '/partials/new-subtitles/rows', ['ids' => [(string) self::ENGLISH]]))->getBody();
        self::assertSame(1, preg_match('/class="ns-row is-checked" id="new-subtitle-' . self::ENGLISH . '"[^>]*data-just-marked[^>]*hx-swap-oob/', $rows), 'The ignored row is drawn crossed out, in its place.');
        self::assertStringContainsString('Ignored just now', $rows);
        self::assertSame(1, preg_match('/<span class="ns-alerts">\s*<span class="badge[^"]*"[^>]*>Ignored<\/span>/', $rows), 'The ignored row wears the Ignored badge.');
    }

    /**
     * The count beside Checked says what Checked does, and the button's tooltip says whether it
     * shows the next subtitle or closes the dialog. A walk of one subtitle shows no count. The
     * tooltips of Ignore and Checked end with a period, as the strip's other tooltips do.
     */
    public function testTheStripCountsWhatIsLeftAndSaysWhatCheckedDoes(): void
    {
        $walking = $this->strip(self::ENGLISH, self::WALK);
        self::assertStringContainsString('>3 of 3 still wait<', $walking);
        self::assertStringContainsString('data-walk="1 2 3"', $walking);
        self::assertStringContainsString('Mark this subtitle as checked and show the next subtitle that waits."', $walking);

        $alone = $this->strip(self::ENGLISH, ['1']);
        self::assertStringNotContainsString(' left<', $alone);
        self::assertStringContainsString('Mark this subtitle as checked and close Edit Subtitles, as no other subtitle waits."', $alone);
        self::assertStringContainsString('Take this subtitle off Waiting unchecked and close Edit Subtitles, as no other subtitle waits."', $alone);
        self::assertStringNotContainsString('as none is left', $alone);

        // A strip opened with no walk, from one row, ends its two tooltips with a period too.
        $unwalked = $this->strip(self::ENGLISH, []);
        self::assertStringContainsString('Take this subtitle off Waiting without checking it."', $unwalked);
        self::assertStringContainsString('Mark this subtitle as checked, which takes it off Waiting."', $unwalked);
    }

    /**
     * A strip opened by a Review of a selection that held subtitles the dialog could not show
     * says how many in a whole sentence, carries the number in `data-missing` for a strip drawn
     * again, and Checked sends it, so the strip of the next subtitle says it too.
     */
    public function testTheStripSaysHowManySelectedSubtitlesItCouldNotShowThroughTheWalk(): void
    {
        $strip = self::spaced($this->strip(self::ENGLISH, self::WALK, missing: 2));
        self::assertStringContainsString('2 of the selected subtitles are not in Edit Subtitles, so review them on the New Subtitles page.', $strip);
        self::assertStringContainsString('data-missing="2"', $strip);
        self::assertStringContainsString('&quot;missing&quot;:&quot;2&quot;', $strip);

        self::assertStringContainsString('1 of the selected subtitles is not in Edit Subtitles, so review it on the New Subtitles page.', self::spaced($this->strip(self::ENGLISH, self::WALK, missing: 1)));
        self::assertStringNotContainsString('not in Edit Subtitles', $this->strip(self::ENGLISH, self::WALK));

        $next = self::spaced($this->controller()->check(new Request('POST', '/ui/new-subtitles/check', body: ['ids' => [self::ENGLISH], 'kind' => 'marked', 'strip' => '1', 'walk' => self::WALK, 'missing' => '2']))->getBody());
        self::assertStringContainsString('2 of the selected subtitles are not in Edit Subtitles, so review them on the New Subtitles page.', $next);
    }

    /**
     * Review of a selection whose first subtitle's file is not on disk opens Edit Subtitles on the
     * next selected subtitle the dialog holds, and its strip says that one selected subtitle is
     * not in Edit Subtitles.
     */
    public function testReviewOfASelectionWhoseFirstFileIsGoneSaysSoInTheStrip(): void
    {
        unlink($this->libraryPath . '/Example/episode.en.srt');

        $dialog = self::spaced($this->service(SubtitleManagerController::class)->dialog(new Request('GET', '/partials/subtitles', [
            'file_ids' => ['1'], 'new_subtitles' => [(string) self::ENGLISH, (string) self::FRENCH],
        ]))->getBody());

        self::assertStringContainsString('data-new-subtitle-id="' . self::FRENCH . '"', $dialog);
        self::assertStringContainsString('1 of the selected subtitles is not in Edit Subtitles, so review it on the New Subtitles page.', $dialog);
    }

    /**
     * A mark publishes the rows it marked as checked, which another tab draws from
     * GET /partials/new-subtitles/rows as checked, each in its place, and the line above the list
     * stays as it is.
     */
    public function testAMarkNamesItsRowsToOtherTabsWhichDrawThemCheckedInTheirPlace(): void
    {
        $published = [];
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(static function (string $topic, MercureEvent $event) use (&$published): Result {
            $published[] = $event->toArray();

            return Result::noOp('Recorded.');
        });
        $this->replaceService(MercurePublisher::class, $publisher);

        $this->checkInStrip(self::ENGLISH);
        self::assertSame([self::ENGLISH], $published[0]['checked'] ?? null);

        $rows = $this->controller()->rows(new Request('GET', '/partials/new-subtitles/rows', ['ids' => [(string) self::ENGLISH, (string) self::FRENCH]]))->getBody();
        self::assertSame(1, preg_match('/id="new-subtitle-' . self::ENGLISH . '"[^>]*data-just-marked[^>]*hx-swap-oob/', $rows), 'The checked row is drawn checked, in its place.');
        self::assertSame(1, preg_match('/id="new-subtitle-' . self::FRENCH . '"(?![^>]*data-just-marked)[^>]*hx-swap-oob/', $rows), 'A row that waits stays as it is.');
        self::assertStringNotContainsString('new-subtitles-notice', $rows);
    }

    /**
     * The bar of a selection offers Review, which opens Edit Subtitles on the selected rows,
     * followed by Move to Trash and Mark as Checked, in the order a row shows its own buttons.
     */
    public function testTheBarOffersReviewBeforeMoveToTrashAndMarkAsChecked(): void
    {
        $page = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting']))->getBody();

        self::assertSame(1, preg_match('/<button[^>]*data-action="new-subtitles\.review-selection"[^>]*>.*?Review\s*<\/button>\s*<button[^>]*data-bulk-trash[^>]*>.*?Move to Trash\s*<\/button>\s*<button[^>]*data-bulk-post="\/ui\/new-subtitles\/check"/s', $page));
    }

    /** @param list<string> $walk */
    private function strip(int $id, array $walk, int $missing = 0): string
    {
        $query = ['walk' => $walk, ...($missing > 0 ? ['missing' => (string) $missing] : [])];

        return $this->controller()->strip(new Request('GET', '/partials/new-subtitles/strip/' . $id, $query, routeParams: ['id' => (string) $id]))->getBody();
    }

    private function checkInStrip(int $id): Response
    {
        return $this->controller()->check(new Request('POST', '/ui/new-subtitles/check', body: ['ids' => [$id], 'kind' => 'marked', 'strip' => '1', 'walk' => self::WALK]));
    }

    /** The markup with each no-break space the page joins a number to its word with read as a space. */
    private static function spaced(string $html): string
    {
        return str_replace('&nbsp;', ' ', $html);
    }

    /** @return array<mixed> */
    private static function trigger(Response $response): array
    {
        return Json::decodeArrayOrEmpty($response->getHeaders()['HX-Trigger'] ?? '');
    }

    private function controller(): NewSubtitlesController
    {
        return $this->service(NewSubtitlesController::class);
    }

    private function column(int $id, string $column): ?string
    {
        $value = $this->db->querySingle('SELECT ' . $column . ' FROM media_new_subtitles WHERE id = ' . $id);

        return $value === null ? null : RowCast::string($value);
    }
}
