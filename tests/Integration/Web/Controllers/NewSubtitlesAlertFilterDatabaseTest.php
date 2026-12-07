<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Checks\SubtitleContentHash;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;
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
 * The Alerts filter of New Subtitles over a migrated library: the menu offers the kinds of alert
 * the rows of the status hold, each with its count, a row Read New Subtitles has not read yet is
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
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en']);
        $this->replaceService(SubtitleComparisonService::class, new FixedSubtitleComparisons(SubtitleComparison::noReference(time())));
    }

    /** Before Read New Subtitles has run, every row is under Not Read, which is the one kind the menu offers. */
    public function testARowNotReadYetIsUnderNotRead(): void
    {
        $page = $this->content(['alert' => 'not_read']);

        self::assertStringContainsString('id="new-subtitle-' . self::ENGLISH . '"', $page);
        self::assertStringContainsString('id="new-subtitle-' . self::MISLABELED . '"', $page);
        self::assertSame([['', 'All', '2'], ['not_read', 'Not Read', '2']], $this->menu($page));
        self::assertStringNotContainsString('id="new-subtitle-', $this->content(['alert' => 'reads_as']));
    }

    /**
     * Once the rows are read, the menu offers each kind they hold with its count, and choosing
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
        self::assertSame([['', 'All', '2'], ['reads_as', 'Reads as Another Language', '1'], ['no_alerts', 'No Alerts', '1']], $this->menu($page));
        self::assertSame('reads_as', $this->comboValue($page));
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

        self::assertSame([['', 'All', '2'], ['video_changed', 'Video Changed', '1'], ['not_read', 'Not Read', '1'], ['no_alerts', 'No Alerts', '1']], $this->menu($this->content([])));
    }

    private function readEveryRow(): void
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('isCancelRequested')->willReturn(false);
        $result = $this->service(ReadNewSubtitlesSystemTask::class)->execute(new TaskExecutionContext(1, TaskKeys::of(ReadNewSubtitlesSystemTask::class), [], [], null), $reporter);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @param array<string, string> $query */
    private function content(array $query): string
    {
        return $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['status' => 'waiting', ...$query]))->getBody();
    }

    /**
     * The Alerts menu's items as value, label, and count.
     *
     * @return list<array{string, string, string}>
     */
    private function menu(string $page): array
    {
        return array_map(
            static fn(array $option): array => [Cast::toString($option['value'] ?? ''), Cast::toString($option['label'] ?? ''), Cast::toString($option['badge'] ?? '')],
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
