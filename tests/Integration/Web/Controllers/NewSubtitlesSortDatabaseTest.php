<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Core\Utils\RowCast;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparison;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\Web\Controllers\NewSubtitlesController;
use App\Web\Controllers\SubtitleManagerController;
use App\Web\Http\Request;
use Tests\Support\Subtitles\FixedSubtitleComparisons;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The Sort menu of New Subtitles. Title lists the titles by name. Newest First lists the title with
 * the newest subtitle first, by the time its row shows, then by name, and the subtitles of a title
 * stay together in the order Title gives them, over every page and under each status. Edit
 * Subtitles opened by Review lists the videos in the page's order, so Checked goes to the next
 * subtitle of the list.
 */
final class NewSubtitlesSortDatabaseTest extends ControllerDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->config->setDatabaseSettings(['new_subtitles.languages' => 'en', SpeechCheckSetting::KEY => SpeechCheckSetting::WhenAsked->value]);
        $this->replaceService(SubtitleComparisonService::class, new FixedSubtitleComparisons(SubtitleComparison::noReference(time())));
        // The folder names run against the titles' names, so an order by path shows as a wrong one.
        $this->film(101, 'Alpha', 'D', ['2026-12-01 10:00:00', '2026-12-05 10:00:00']);
        $this->film(102, 'Bravo', 'C', ['2026-12-09 10:00:00']);
        $this->film(103, 'Charlie', 'B', ['2026-12-05 10:00:00']);
        $this->film(104, 'Delta', 'A', ['2026-12-02 10:00:00']);
    }

    public function testNewestFirstPutsTheTitleWithTheNewestSubtitleFirstAndKeepsEachTitleTogether(): void
    {
        self::assertSame([10101, 10102, 10201, 10301, 10401], $this->listed(['sort' => 'title']));
        self::assertSame([10101, 10102, 10201, 10301, 10401], $this->listed([]), 'Title is the order of a plain visit.');
        self::assertSame([10201, 10101, 10102, 10301, 10401], $this->listed(['sort' => 'newest']), 'Alpha and Charlie hold a subtitle of one time, so their names decide.');
    }

    /** A subtitle of a video of two episodes names both and their titles, and stays at its first episode's place. */
    public function testASubtitleOfTwoEpisodesNamesBothAtItsFirstOnesPlace(): void
    {
        $this->film(105, 'Echo', 'E', ['2026-12-03 10:00:00']);
        $this->film(106, 'Echo', 'F', ['2026-12-04 10:00:00']);
        $now = '2026-11-01 00:00:00';
        $this->db->exec("UPDATE media_titles SET kind = 'series' WHERE id IN (105, 106)");
        $this->db->exec('UPDATE media_items SET media_title_id = 105 WHERE id = 106');
        $this->insert('media_volumes', ['id' => 1050, 'media_title_id' => 105, 'number' => 1, 'created_at' => $now, 'updated_at' => $now]);
        foreach ([2 => 'Two', 3 => 'Three', 4 => 'Four', 6 => 'Six'] as $number => $name) {
            $this->insert('media_entries', ['id' => 1050 + $number, 'media_volume_id' => 1050, 'media_title_id' => 105, 'number' => $number, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach ([[105, 1054, 1], [105, 1056, 2], [106, 1052, 1], [106, 1053, 2]] as [$item, $entry, $position]) {
            $this->insert('media_entry_items', ['media_entry_id' => $entry, 'media_item_id' => $item, 'media_title_id' => 105, 'position' => $position, 'created_at' => $now]);
        }

        self::assertSame([10601, 10501], array_slice($this->listed(['sort' => 'title']), -2));
        $html = html_entity_decode((string) $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['sort' => 'title']))->getBody());
        foreach (['S01E02-E03', 'Two + Three', 'S01E04, E06', 'Four + Six'] as $text) {
            self::assertStringContainsString($text, $html);
        }
    }

    public function testThePagesFollowOneAnother(): void
    {
        for ($id = 1; $id <= 40; $id++) {
            $this->film(200 + $id, sprintf('Echo %02d', $id), 'E' . $id, [sprintf('2026-11-%02d 10:00:00', 1 + $id % 28)]);
        }
        $first = $this->listed(['sort' => 'newest']);
        $second = $this->listed(['sort' => 'newest', 'page' => '2']);

        self::assertSame([10201, 10101, 10102, 10301, 10401], array_slice($first, 0, 5));
        self::assertCount(SettingsRegistry::NEW_SUBTITLES_PAGE_SIZE, $first);
        self::assertCount(20, $second);
        self::assertSame([], array_intersect($first, $second));
        $times = array_map(fn(int $id): string => RowCast::string($this->db->querySingle("SELECT listed_at FROM media_new_subtitles WHERE id = $id")), [...array_slice($first, 5), ...$second]);
        $sorted = $times;
        rsort($sorted);
        self::assertSame($sorted, $times, 'The second page goes on where the first one ends.');
    }

    /** A checked row shows when it was checked and an ignored one when it was ignored, so each status goes by that time. */
    public function testEachStatusGoesByTheTimeItsRowsShow(): void
    {
        $this->db->exec("UPDATE media_new_subtitles SET checked_at = '2026-12-10 10:00:00' WHERE id = 10401");
        $this->db->exec("UPDATE media_new_subtitles SET checked_at = '2026-12-11 10:00:00' WHERE id = 10101");
        $this->db->exec("UPDATE media_new_subtitles SET checked_at = '2026-12-10 11:00:00' WHERE id = 10201");
        self::assertSame([10101, 10201, 10401], $this->listed(['sort' => 'newest', 'status' => 'checked']));
        self::assertSame([10102, 10301], $this->listed(['sort' => 'newest', 'status' => 'waiting']), 'The subtitle of Alpha that is checked does not move the one that waits.');
        self::assertSame([10101, 10102, 10201, 10401, 10301], $this->listed(['sort' => 'newest', 'status' => 'all']));

        $this->db->exec("UPDATE media_new_subtitles SET ignored_at = '2026-12-12 10:00:00' WHERE id = 10301");
        $this->db->exec("UPDATE media_new_subtitles SET ignored_at = '2026-12-12 11:00:00' WHERE id = 10401");
        self::assertSame([10401, 10301], $this->listed(['sort' => 'newest', 'status' => 'ignored']));
        self::assertSame([10401, 10301, 10101, 10102, 10201], $this->listed(['sort' => 'newest', 'status' => 'all']));
    }

    public function testThePageHasASortMenuBesideTheStatusMenuAndItsAddressKeepsTheOrder(): void
    {
        $response = $this->controller()->content(new Request('GET', '/partials/new-subtitles', ['sort' => 'newest']));
        $html = $response->getBody();

        self::assertSame('/new-subtitles?sort=newest', $response->getHeaders()['HX-Push-Url'] ?? null);
        self::assertSame(1, preg_match('~id="ns-status"[^>]*></div>\s*</(?:div|label|span)>\s*<div class="ns-filter" role="group" aria-label="Sort">\s*<span class="ns-filter-label">Sort</span>\s*<div id="ns-sort" data-combo="([^"]*)"~', $html, $menu), $html);
        $combo = json_decode(html_entity_decode($menu[1] ?? '', ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($combo);
        self::assertSame(['sort', 'newest', ['Title', 'Newest First']], [$combo['name'] ?? null, $combo['value'] ?? null, array_column((array) ($combo['options'] ?? []), 'label')]);
    }

    /** A visit whose address names no order asks with the remembered one, so the page draws its shell first. */
    public function testAVisitWhoseAddressNamesNoOrderDrawsTheShell(): void
    {
        $filters = ['show' => '', 'origin' => '', 'languages' => ['']];

        self::assertStringContainsString('data-new-subtitles-remembered', $this->controller()->page(new Request('GET', '/new-subtitles', $filters))->getBody());
        self::assertStringNotContainsString('data-new-subtitles-remembered', $this->controller()->page(new Request('GET', '/new-subtitles', [...$filters, 'sort' => 'newest']))->getBody());
    }

    /** Review of a selection sends the videos in the page's order, and the dialog lists and walks them in it. */
    public function testReviewWalksTheSubtitlesInTheOrderOfTheList(): void
    {
        foreach ([['newest', [10201, 10101, 10102, 10301, 10401]], ['title', [10101, 10102, 10201, 10301, 10401]]] as [$sort, $rows]) {
            self::assertSame($rows, $this->listed(['sort' => $sort]));
            $videos = array_values(array_unique(array_map(static fn(int $id): string => (string) (intdiv($id, 100) * 100), $rows)));

            $dialog = $this->service(SubtitleManagerController::class)->dialog(new Request('GET', '/partials/subtitles', [
                'file_ids' => $videos, 'new_subtitles' => array_map(strval(...), $rows),
            ]))->getBody();

            self::assertStringContainsString('data-walk="' . implode(' ', $rows) . '"', $dialog, $sort);
            self::assertSame(1, preg_match('~data-scope="([^"]*)"~', $dialog, $scope));
            parse_str(html_entity_decode($scope[1] ?? '', ENT_QUOTES), $query);
            /** @var array<string, mixed> $query */
            $tree = $this->service(SubtitleManagerController::class)->tree(new Request('GET', '/partials/subtitles/tree', $query))->getBody();
            foreach ([$dialog, $tree] as $html) {
                self::assertNotFalse(preg_match_all('~data-video-id="(\d+)"~', $html, $shown));
                self::assertSame($videos, array_values(array_unique($shown[1])), 'The dialog lists the videos in the order of the list, and so does a tree drawn again.');
            }
        }
    }

    /**
     * A film with a video and one English subtitle file for each time, each with a row on the page.
     *
     * @param list<string> $listedAt
     */
    private function film(int $id, string $title, string $folder, array $listedAt): void
    {
        $now = '2026-11-01 00:00:00';
        $path = $this->libraryPath . '/' . $folder . ' ' . $id;
        mkdir($path);
        $this->insert('media_titles', ['id' => $id, 'title' => $title, 'title_path' => $path, 'kind' => 'movie', 'created_at' => $now, 'updated_at' => $now]);
        $this->insert('media_items', ['id' => $id, 'media_title_id' => $id, 'part_number' => 1, 'created_at' => $now, 'updated_at' => $now]);
        foreach ([[$id * 100, 'film.mkv'], ...array_map(static fn(int $index): array => [$id * 100 + $index + 1, 'film.' . ($index + 1) . '.en.srt'], array_keys($listedAt))] as [$fileId, $name]) {
            file_put_contents($path . '/' . $name, "1\n00:00:01,000 --> 00:00:02,000\nHello.\n");
            $this->insert('media_files', [
                'id' => $fileId, 'media_item_id' => $id, 'library_id' => 1, 'file_path' => $path . '/' . $name, 'filename' => $name,
                'file_extension' => pathinfo($name, PATHINFO_EXTENSION), 'file_size' => filesize($path . '/' . $name), 'file_mtime' => filemtime($path . '/' . $name), 'created_at' => $now,
            ]);
        }
        foreach ($listedAt as $index => $at) {
            $this->insert('media_new_subtitles', [
                'id' => $id * 100 + $index + 1, 'media_item_id' => $id, 'media_file_id' => $id * 100 + $index + 1, 'subtitle_hash' => 'hash-' . $id . '-' . $index,
                'source_kind' => 'scan', 'reason_kind' => 'new', 'listed_at' => $at, 'language' => 'EN',
            ]);
        }
    }

    /**
     * @param array<string, string> $query
     * @return list<int> The rows the page lists, in its order.
     */
    private function listed(array $query): array
    {
        $html = $this->controller()->content(new Request('GET', '/partials/new-subtitles', $query))->getBody();
        self::assertNotFalse(preg_match_all('~id="new-subtitle-(\d+)"~', $html, $ids));

        return array_map(intval(...), $ids[1]);
    }

    private function controller(): NewSubtitlesController
    {
        return $this->service(NewSubtitlesController::class);
    }
}
