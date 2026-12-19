<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleAlertKind;
use App\MediaProcessing\Subtitles\Checks\SubtitleContentHash;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\ReadNewSubtitlesSystemTask;
use App\Web\Controllers\NewSubtitlesController;
use App\Web\Http\Request;
use Tests\Support\Subtitles\DialogueInLanguages;
use Tests\Support\Subtitles\FixedSubtitleComparisons;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The Alerts filter of New Subtitles over a migrated library: the menu offers every kind of alert
 * with the count of the rows of the status that hold it, a kind no row holds muted with its 0, so
 * no kind seems to vanish, a row Read New Subtitles has not read yet is
 * under Not Read, the list, its address, the status counts, and Select All Shown with Move to
 * Trash follow the chosen kind, and the filter runs in the database.
 *
 * The episode has two subtitle files beside its video, an English one and one whose text is
 * Spanish while its name says English, and both wait on the page.
 */
final class NewSubtitlesAlertFilterDatabaseTest extends ControllerDatabaseTest
{
    private const int ENGLISH = 1;
    private const int MISLABELED = 2;
    private const int MISLABELED_FILE = 5;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec('UPDATE mediainfo_general_tracks SET duration = 1500 WHERE media_file_id = 1');
        $texts = [
            self::ENGLISH => [4, 'episode.en.srt', DialogueInLanguages::srt(DialogueInLanguages::ENGLISH)],
            self::MISLABELED => [self::MISLABELED_FILE, 'episode.forced.en.srt', DialogueInLanguages::srt(DialogueInLanguages::SPANISH)],
        ];
        foreach ($texts as $id => [$file, $name, $text]) {
            $this->seedFile($file, 1, $this->libraryPath . '/Example/' . $name);
            file_put_contents($this->libraryPath . '/Example/' . $name, $text);
            $this->insert('media_new_subtitles', [
                'id' => $id, 'media_item_id' => 10, 'media_file_id' => $file, 'subtitle_hash' => SubtitleContentHash::ofBytes($text),
                'source_kind' => 'scan', 'reason_kind' => 'new', 'listed_at' => '2026-12-07 10:00:00', 'language' => 'EN',
            ]);
        }
        $this->db->exec('UPDATE media_files SET library_id = 1');
        // No check against the audio is asked for by itself, because a check that waits keeps a
        // row from the green check, and these rows are about what the read of the text finds.
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en', SpeechCheckSetting::KEY => SpeechCheckSetting::WhenAsked->value]);
        $this->replaceService(SubtitleComparisonService::class, new FixedSubtitleComparisons(SubtitleComparison::noReference(time())));
    }

    /** Before Read New Subtitles has run, every row is under Not Read, and every other kind is muted with its 0. */
    public function testARowNotReadYetIsUnderNotRead(): void
    {
        $page = $this->content(['alert' => 'not_read']);

        self::assertStringContainsString('id="new-subtitle-' . self::ENGLISH . '"', $page);
        self::assertStringContainsString('id="new-subtitle-' . self::MISLABELED . '"', $page);
        self::assertSame($this->everyKind(2, ['not_read' => 2]), $this->menu($this->alerts(['alert' => 'not_read'])));
        self::assertStringNotContainsString('id="new-subtitle-', $this->content(['alert' => 'reads_as']));
    }

    /**
     * Once the rows are read, the menu offers every kind with its count, and choosing
     * Reads as Another Language lists only the Spanish subtitle, puts the choice in the address,
     * and names the chosen kind on the button.
     */
    public function testAKindListsOnlyItsRowsAndGoesInTheAddress(): void
    {
        $this->readEveryRow();

        $response = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting', 'alert' => 'reads_as']));
        $page = $response->getBody();

        self::assertStringContainsString('id="new-subtitle-' . self::MISLABELED . '"', $page);
        self::assertStringNotContainsString('id="new-subtitle-' . self::ENGLISH . '"', $page);
        self::assertSame('/new-subtitles?alert=reads_as', $response->getHeaders()['HX-Push-Url'] ?? null);
        self::assertSame($this->everyKind(2, ['reads_as' => 1, 'audio_not_checked' => 2]), $this->menu($this->alerts(['alert' => 'reads_as'])));
        self::assertSame('reads_as', $this->comboValue($page));
        self::assertSame('reads_as', $this->comboValue($this->alerts(['alert' => 'reads_as'])));
    }

    /**
     * An address that names a kind of alert keeps it while this browser remembers a view: the
     * page's first request asks for that kind, and the remembered Show, Origin, languages, and order
     * fill in only what the address leaves out. An address that names all four is drawn at once.
     */
    public function testAnAddressThatNamesAKindKeepsItAndTheRememberedViewFillsInTheRest(): void
    {
        $this->readEveryRow();
        $controller = $this->controller();

        $this->assertHtml(
            $controller->page(new Request('GET', '/new-subtitles', ['alert' => 'reads_as'])),
            200,
            ['data-new-subtitles-remembered', 'hx-get="/partials/new-subtitles?alert=reads_as"'],
            ['id="new-subtitle-'],
        );
        $this->assertHtml(
            $controller->page(new Request('GET', '/new-subtitles', ['status' => 'waiting', 'show' => 'shows', 'alert' => 'reads_as'])),
            200,
            ['data-new-subtitles-remembered', 'hx-get="/partials/new-subtitles?show=shows&amp;alert=reads_as"'],
        );
        $this->assertHtml(
            $controller->page(new Request('GET', '/new-subtitles', ['show' => '', 'origin' => '', 'languages' => ['en'], 'sort' => 'title', 'alert' => 'reads_as'])),
            200,
            ['id="new-subtitle-' . self::MISLABELED . '"'],
            ['data-new-subtitles-remembered', 'id="new-subtitle-' . self::ENGLISH . '"'],
        );
    }

    /** The status menu's counts and Select All Shown with Move to Trash take only the rows of the chosen kind. */
    public function testSelectAllShownAndTheCountsFollowTheKind(): void
    {
        $this->readEveryRow();
        $controller = $this->controller();

        $counts = $controller->counts(new Request('POST', '/', body: ['status' => 'waiting', 'alert' => 'reads_as']));
        self::assertSame(1, $this->responseValue($counts, 'waiting'));

        $selection = $controller->selection(new Request('POST', '/', body: ['all' => '1', 'status' => 'waiting', 'alert' => 'reads_as']));
        self::assertSame(1, $this->responseValue($selection, 'subtitles'));

        $trash = Cast::toString($this->responseValue($controller->trash(new Request('POST', '/', body: ['all' => '1', 'status' => 'waiting', 'alert' => 'reads_as'])), 'url'));
        parse_str(Cast::toString(parse_url($trash, PHP_URL_QUERY)), $query);
        self::assertSame([(string) self::MISLABELED_FILE], $query['files'] ?? null, 'Move to Trash deletes the Spanish subtitle alone.');
    }

    /** A row listed again after it was read is under Not Read until it is read again. */
    public function testARowListedAgainIsNotReadUntilItIsReadAgain(): void
    {
        $this->readEveryRow();
        $this->db->exec("UPDATE media_new_subtitles SET listed_at = '2026-12-07 11:00:00', reason_kind = 'video_changed' WHERE id = " . self::MISLABELED);

        self::assertSame($this->everyKind(2, ['video_changed' => 1, 'not_read' => 1, 'audio_not_checked' => 1]), $this->menu($this->alerts([])));
    }

    /**
     * The list draws the Alerts menu without counting the kinds of alert of its rows, which on a
     * large library takes a few tenths of a second, and the menu asks for its counts once the list
     * is drawn, for the same filters, so nobody waits for them and every count is read anew. Until
     * they arrive the menu offers All and the kind chosen, without a count.
     */
    public function testTheListDrawsTheMenuWithoutCountsAndTheMenuAsksForThemAfter(): void
    {
        $this->readEveryRow();

        $page = $this->content(['alert' => 'reads_as', 'q' => 'Example & "Friends"']);

        self::assertSame([['', 'All', '', false], ['reads_as', 'Reads as Another Language', '', false]], $this->menu($page));
        self::assertSame('reads_as', $this->comboValue($page));
        self::assertSame(1, preg_match('/<div id="ns-alerts" data-combo="[^"]*" data-counts-url="[^"]*" hx-get="([^"]*)" hx-trigger="load" hx-target="this" hx-swap="outerHTML"><\/div>/', $page, $lazy), 'The menu asks for its counts once it is drawn and replaces only itself, not the list that the form of the toolbar targets.');
        self::assertSame('/partials/new-subtitles/alerts?alert=reads_as&amp;q=Example%20%26%20%22Friends%22', $lazy[1] ?? null);
        $counted = $this->alerts(['alert' => 'reads_as']);
        self::assertStringNotContainsString('hx-get', $counted, 'The menu with its counts asks for nothing more once it is drawn.');
        self::assertStringContainsString('data-counts-url="/partials/new-subtitles/alerts?alert=reads_as"', $counted, 'The menu reads its counts again from the same address each time it opens.');
        self::assertStringNotContainsString('HX-Push-Url', implode(' ', array_keys($this->controller()->alerts(new Request('GET', '/partials/new-subtitles/alerts', ['alert' => 'reads_as']))->getHeaders())));
        self::assertSame($this->everyKind(2, ['reads_as' => 1, 'audio_not_checked' => 2]), $this->menu($counted));
    }

    /**
     * A subtitle tagged English whose text is Romanian is read as another language than its tag:
     * the menu counts it under Reads as Another Language, the row says "Reads as Romanian", and
     * the subtitle whose text is English, as its tag says, is not under that kind.
     */
    public function testAnEnglishTaggedSubtitleWithRomanianTextReadsAsRomanian(): void
    {
        $romanian = DialogueInLanguages::srt(DialogueInLanguages::ROMANIAN);
        file_put_contents($this->libraryPath . '/Example/episode.forced.en.srt', $romanian);
        $this->db->exec("UPDATE media_new_subtitles SET subtitle_hash = '" . SubtitleContentHash::ofBytes($romanian) . "' WHERE id = " . self::MISLABELED);

        $this->readEveryRow();

        self::assertSame($this->everyKind(2, ['reads_as' => 1, 'audio_not_checked' => 2]), $this->menu($this->alerts([])));
        $page = $this->content(['alert' => 'reads_as']);
        self::assertStringContainsString('id="new-subtitle-' . self::MISLABELED . '"', $page);
        self::assertStringNotContainsString('id="new-subtitle-' . self::ENGLISH . '"', $page);
        self::assertStringContainsString('Reads as Romanian', $page);
        self::assertStringContainsString('This subtitle is tagged English, but its text reads as Romanian.', $page);
    }

    /**
     * Every item of the Alerts menu as the menu draws it with its counts: All with the count of
     * every row, then every kind of alert in the order of the menu with its count, a kind no row
     * holds muted.
     *
     * @param array<string, int> $counts the count of each kind some row holds
     * @return list<array{string, string, string, bool}>
     */
    private function everyKind(int $all, array $counts): array
    {
        $items = [['', 'All', (string) $all, false]];
        foreach (NewSubtitleAlertKind::cases() as $kind) {
            $count = $counts[$kind->value] ?? 0;
            $items[] = [$kind->value, $kind->label(), (string) $count, $count === 0];
        }

        return $items;
    }

    private function readEveryRow(): void
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturn(false);
        $result = $this->service(ReadNewSubtitlesSystemTask::class)->execute(new TaskExecutionContext(1, TaskKeys::of(ReadNewSubtitlesSystemTask::class), [], [], null), $reporter);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * The Alerts menu as the list asks for it with its counts.
     *
     * @param array<string, string> $query
     */
    private function alerts(array $query): string
    {
        return $this->controller()->alerts(new Request('GET', '/partials/new-subtitles/alerts', ['status' => 'waiting', ...$query]))->getBody();
    }

    /** @param array<string, string> $query */
    private function content(array $query): string
    {
        return $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting', ...$query]))->getBody();
    }

    /**
     * The Alerts menu's items as value, label, count, and whether the item is muted.
     *
     * @return list<array{string, string, string, bool}>
     */
    private function menu(string $page): array
    {
        return array_map(
            static fn(array $option): array => [Cast::toString($option['value'] ?? ''), Cast::toString($option['label'] ?? ''), Cast::toString($option['badge'] ?? ''), ($option['optClass'] ?? '') === 'combobox-option--muted'],
            $this->combo($page)['options'],
        );
    }

    private function comboValue(string $page): string
    {
        return $this->combo($page)['value'];
    }

    /** @return array{options: list<array<array-key, mixed>>, value: string} */
    private function combo(string $page): array
    {
        self::assertSame(1, preg_match('/id="ns-alerts" data-combo="([^"]*)"/', $page, $match), 'The page draws the Alerts menu.');
        $combo = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($combo);
        $options = [];
        foreach (is_array($combo['options'] ?? null) ? $combo['options'] : [] as $option) {
            self::assertIsArray($option);
            $options[] = $option;
        }

        return ['options' => $options, 'value' => Cast::toString($combo['value'] ?? '')];
    }

    private function controller(): NewSubtitlesController
    {
        return $this->service(NewSubtitlesController::class);
    }
}
