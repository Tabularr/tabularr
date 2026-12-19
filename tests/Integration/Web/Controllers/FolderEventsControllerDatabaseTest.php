<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Core\Utils\RowCast;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Web\Controllers\FolderEventsController;
use App\Web\Controllers\MediaDetailController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/** The Events tab over a real database: which folders have one, its pages, and its groups. */
final class FolderEventsControllerDatabaseTest extends ControllerDatabaseTest
{
    private string $title;

    protected function setUp(): void
    {
        parent::setUp();
        $this->title = $this->libraryPath . '/Example';
        // The fixture's rows are dated by the clock, so this title starts from its own.
        $this->db->exec('DELETE FROM mediainfo_general_tracks; DELETE FROM mediainfo_video_tracks; DELETE FROM mediainfo_audio_tracks; DELETE FROM mediainfo_text_tracks; DELETE FROM media_files');
    }

    private function row(int $id, string $path, string $found, ?string $ended = null, ?string $reason = null, ?string $hash = null): void
    {
        $this->seedFile($id, 1, $path);
        $statement = $this->db->prepare('UPDATE media_files SET library_id = 1, created_at = :found, deleted_at = :ended, deleted_reason = :reason, edge_hash = :hash, file_size = 10 WHERE id = :id');
        self::assertNotFalse($statement);
        $statement->bindValue(':found', $found);
        $statement->bindValue(':ended', $ended);
        $statement->bindValue(':reason', $reason);
        $statement->bindValue(':hash', $hash, $hash === null ? SQLITE3_NULL : SQLITE3_BLOB);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->execute();
    }

    /** @param array<string, string> $query */
    private function events(array $query = [], ?string $path = null): Response
    {
        return $this->service(FolderEventsController::class)->events(new Request('GET', '/', ['path' => $path ?? $this->title] + $query));
    }

    private function season(string $folder, int $volume): void
    {
        $this->insert('media_volumes', ['id' => $volume, 'media_title_id' => 1, 'number' => $volume, 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
        $this->insert('media_entries', ['id' => $volume, 'media_volume_id' => $volume, 'media_title_id' => 1, 'number' => 1, 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
        $this->insert('media_items', ['id' => 100 + $volume, 'media_title_id' => 1, 'kind' => 'media', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
        $this->insert('media_entry_items', ['media_entry_id' => $volume, 'media_item_id' => 100 + $volume, 'media_title_id' => 1, 'created_at' => '2026-01-01']);
        $this->row(100 + $volume, $this->title . '/' . $folder . '/S0' . $volume . 'E01.mkv', '2026-09-0' . $volume . ' 00:00:00');
        $this->db->exec('UPDATE media_files SET media_item_id = ' . (100 + $volume) . ' WHERE id = ' . (100 + $volume));
    }

    /**
     * A NUL byte encoded twice reaches the controller as `%00`, which the second decode refuses
     * with a log line, so the folder reads as not named rather than as outside every library.
     */
    public function testAPathWithANulByteEncodedTwiceIsRefusedAndLogged(): void
    {
        \App\Core\Http\InputNulByteRefusals::take();

        $this->assertHtml($this->events(path: $this->title . '%00'), 400, ['Folder path is required.']);
        self::assertCount(1, \App\Core\Http\InputNulByteRefusals::take());
    }

    public function testATitlesEventsReadNewestFirst(): void
    {
        $this->row(11, $this->title . '/a.mkv', '2026-09-01 10:00:00', '2026-09-05 10:00:00', 'renamed', 'h1');
        $this->row(12, $this->title . '/b & c.mkv', '2026-09-05 10:00:00', null, null, 'h1');

        $body = $this->events()->getBody();

        self::assertSame(2, substr_count($body, 'class="history-event '));
        self::assertLessThan(strpos($body, 'Added to library'), strpos($body, 'Renamed'));
        self::assertStringContainsString('b &amp; c.mkv', $body);
        self::assertStringNotContainsString('View More', $body);
    }

    public function testATasksEventNamesItsTaskAndLinksItsLogWhileThatIsKept(): void
    {
        $this->row(11, $this->title . '/a.mp4', '2026-09-01 10:00:00', '2026-09-05 10:00:00', 'processed');
        $this->row(12, $this->title . '/a.mkv', '2026-09-05 10:00:00');
        $this->insert('jobs', ['id' => 7, 'task_key' => TaskKeys::of(ConvertToMkv::class), 'status' => 'completed']);
        $this->insert('media_file_events', ['media_file_id' => 11, 'new_media_file_id' => 12, 'job_id' => 7, 'task_key' => 'old-name', 'kind' => 'evaluated', 'details_json' => '{"summary":"Converted to MKV"}', 'created_at' => '2026-09-05 10:00:01']);

        $this->assertHtml($this->events(), 200, ['Convert to MKV', 'Converted to MKV', 'a.mp4'], ['View Log']);

        $this->insert('runtime.job_logs', ['job_id' => 7, 'raw_output' => 'Converted']);
        $this->assertHtml($this->events(), 200, ['View Log', '/partials/task-log/7', '#task-monitor-stack-anchor']);
    }

    /** Details that are not JSON leave the event without its line rather than failing the page. */
    public function testUnreadableDetailsLeaveTheEvent(): void
    {
        $this->row(11, $this->title . '/a.mkv', '2026-09-01 10:00:00');
        $this->insert('media_file_events', ['media_file_id' => 11, 'kind' => 'evaluated', 'details_json' => '{broken', 'created_at' => '2026-09-05 10:00:01']);

        $this->assertHtml($this->events(), 200, ['Unknown task', 'a.mkv'], ['broken']);
    }

    /** Fifty groups, then the rest, with a day's heading once and no group twice. */
    public function testPagesHoldFiftyGroupsAndStandStillWhileEventsArrive(): void
    {
        $count = SettingsRegistry::FOLDER_EVENTS_PAGE_GROUPS + 5;
        for ($n = 0; $n < $count; $n++) {
            $this->row(200 + $n, $this->title . '/f' . $n . '.mkv', gmdate('Y-m-d H:i:s', 1_790_000_000 + $n * 100));
        }
        $first = $this->events()->getBody();
        self::assertSame(SettingsRegistry::FOLDER_EVENTS_PAGE_GROUPS, substr_count($first, 'class="history-event '));
        self::assertSame(1, preg_match('~hx-get="(/partials/history/folder/events\?[^"]+)"~', $first, $next));
        parse_str((string) parse_url(html_entity_decode($next[1] ?? ''), PHP_URL_QUERY), $query);
        $strings = array_map(static fn(mixed $value): string => RowCast::string($value), $query);

        // A file found after the first page was read.
        $this->row(900, $this->title . '/new.mkv', '2026-11-01 00:00:00');
        $second = $this->events(array_combine(array_map(strval(...), array_keys($strings)), $strings))->getBody();

        self::assertSame(5, substr_count($second, 'class="history-event '));
        self::assertStringNotContainsString('new.mkv', $second);
        self::assertStringNotContainsString('View More', $second);
        preg_match_all('~f(\d+)\.mkv~', $first . $second, $names);
        self::assertCount($count, array_unique($names[1]));
        preg_match_all('~history-events-day">([^<]+)~', $first . $second, $days);
        self::assertSame(array_values(array_unique($days[1])), $days[1]);
    }

    /** A first scan is one row that loads its files when it opens. */
    public function testAGroupLoadsItsFilesAPageAtATime(): void
    {
        $count = SettingsRegistry::FOLDER_EVENTS_FILE_PAGE + 3;
        for ($n = 0; $n < $count; $n++) {
            $this->row(200 + $n, $this->title . '/f' . $n . '.mkv', '2026-09-01 10:00:00');
        }
        $body = $this->events()->getBody();
        self::assertSame(1, substr_count($body, 'class="history-event '));
        self::assertStringContainsString('103 files', $body);
        self::assertStringContainsString('103 videos', $body);
        self::assertStringNotContainsString('f5.mkv', $body);
        self::assertSame(1, preg_match('~&amp;key=([^"&]+)"~', $body, $key));

        $controller = $this->service(FolderEventsController::class);
        $query = ['path' => $this->title, 'key' => rawurldecode($key[1] ?? '')];
        $first = $controller->files(new Request('GET', '/', $query))->getBody();
        self::assertSame(SettingsRegistry::FOLDER_EVENTS_FILE_PAGE, substr_count($first, 'class="history-event-line"'));
        self::assertStringContainsString('Show 3 More Files', $first);

        $second = $controller->files(new Request('GET', '/', $query + ['offset' => '100']))->getBody();
        self::assertSame(3, substr_count($second, 'class="history-event-line"'));
        self::assertStringNotContainsString('More Files', $second);

        $this->assertHtml($controller->files(new Request('GET', '/', ['path' => $this->title, 'key' => 'gone'])), 404, ['no longer recorded']);
    }

    public function testASeasonShowsItsOwnEventsAndTheMovesThatTouchIt(): void
    {
        $this->season('Season 01', 1);
        $this->season('Season 02', 2);

        $body = $this->events(path: $this->title . '/Season 02')->getBody();

        self::assertStringContainsString('S02E01.mkv', $body);
        self::assertStringNotContainsString('S01E01.mkv', $body);
        self::assertSame(2, substr_count($this->events()->getBody(), 'class="history-event '));
    }

    public function testAMoveBetweenSeasonsShowsInBoth(): void
    {
        $this->season('Season 01', 1);
        $this->season('Season 02', 2);
        $this->row(300, $this->title . '/Season 01/x.mkv', '2026-09-03 00:00:00', '2026-09-04 00:00:00', 'moved', 'hx');
        $this->row(301, $this->title . '/Season 02/x.mkv', '2026-09-04 00:00:00', null, null, 'hx');

        foreach (['Season 01', 'Season 02'] as $season) {
            $this->assertHtml($this->events(path: $this->title . '/' . $season), 200, ['Moved', 'Season 01/x.mkv', 'x.mkv']);
        }
    }

    /** Which folders offer the tab at all. */
    public function testOnlyATitleOrASeasonHasTheTab(): void
    {
        $this->season('Season 01', 1);
        $this->season('Season 02', 2);
        $this->row(400, $this->title . '/Extras/e.mkv', '2026-09-03 00:00:00');
        mkdir($this->title . '/Season 01');
        $tab = fn(string $path): bool => str_contains($this->service(MediaDetailController::class)->folderHistory(new Request('GET', '/', ['path' => $path]))->getBody(), 'id="history-tab-events"');

        self::assertTrue($tab($this->title));
        self::assertTrue($tab($this->title . '/Season 01'));
        self::assertFalse($tab($this->libraryPath), 'A library holds many titles.');
        self::assertFalse($tab($this->title . '/Extras'), 'A folder with no season is neither.');
        self::assertSame(404, $this->events(path: $this->libraryPath)->getStatusCode());
        self::assertSame(404, $this->events(path: $this->title . '/Extras')->getStatusCode());
    }

    /** A file that moved in from another title names where it was, and is not found here. */
    public function testAMoveFromAnotherTitleNamesWhereItWas(): void
    {
        $this->seedTitle(2, 'Other', $this->libraryPath . '/Other', ['kind' => 'series']);
        $this->seedFile(500, 2, $this->libraryPath . '/Other/a.mkv');
        $this->db->exec("UPDATE media_files SET created_at = '2026-09-01 00:00:00', deleted_at = '2026-09-02 00:00:00', deleted_reason = 'moved', edge_hash = x'AA', file_size = 10 WHERE id = 500");
        $this->row(501, $this->title . '/a.mkv', '2026-09-02 00:00:00', null, null, "\xAA");

        $this->assertHtml($this->events(), 200, ['Moved', 'Other/a.mkv'], ['Found', 'Added to library']);
        // The title it left shows the same move, from its end.
        $this->assertHtml($this->events(path: $this->libraryPath . '/Other'), 200, ['Moved', 'Example/a.mkv']);
    }

    public function testAFolderWithNoEventsSaysSo(): void
    {
        $this->assertHtml($this->events(), 200, ['No events are recorded for this folder.']);
    }

    public function testABadPathIsRefused(): void
    {
        $this->assertHtml($this->events(path: ''), 400, ['Folder path is required.']);
        $this->assertHtml($this->events(path: '/outside'), 403, ['Path is outside any configured library.']);
        $this->assertHtml($this->service(FolderEventsController::class)->files(new Request('GET', '/', ['path' => '/outside'])), 403, ['Path is outside any configured library.']);
    }

    /** Every read seeks, so the cost follows the title and not the library. */
    public function testNoReadScansTheFileTable(): void
    {
        $plans = [
            'SELECT mf.id FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id WHERE mi.media_title_id = 1',
            "SELECT ev.id FROM media_file_events ev LEFT JOIN jobs j ON j.id = ev.job_id WHERE ev.media_file_id IN (1, 2) OR ev.new_media_file_id IN (1, 2)",
            "SELECT mf.id FROM media_files mf LEFT JOIN media_items mi ON mi.id = mf.media_item_id WHERE mf.deleted_at IN ('a', 'b') AND mf.deleted_at IS NOT NULL AND mf.deleted_reason IN ('moved', 'renamed')",
            "SELECT mf.id FROM media_files mf LEFT JOIN media_items mi ON mi.id = mf.media_item_id WHERE mf.edge_hash IN (x'01', x'02') AND mf.deleted_at IS NULL",
        ];
        foreach ($plans as $sql) {
            $steps = $this->db->query('EXPLAIN QUERY PLAN ' . $sql);
            self::assertNotFalse($steps);
            $seen = 0;
            while (($step = $steps->fetchArray(SQLITE3_ASSOC)) !== false) {
                $seen++;
                self::assertStringNotContainsString('SCAN', RowCast::string($step['detail'] ?? ''), $sql);
            }
            self::assertGreaterThan(0, $seen);
        }
    }
}
