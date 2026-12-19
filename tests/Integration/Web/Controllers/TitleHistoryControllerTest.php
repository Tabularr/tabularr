<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Utils\RowCast;
use App\Library\Identity\TitleMerge;
use App\Library\TitleHistory\TitleChangeCause;
use App\Web\Controllers\TitleHistoryController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/** Merge Again as a request, which anyone signed in can send for any two titles, whatever the dialog offers. */
final class TitleHistoryControllerTest extends TestCase
{
    use AssertsResults;
    use BootsTheAppOnItsOwnRoot;

    private const string NOW = '2026-12-14 10:00:00';

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    public function testMergeAgainIsRefusedForTwoTitlesThatWereNeverMerged(): void
    {
        $this->bootTheApp('merge-again');
        $this->title(1, 'Gone Show', live: false);
        $this->title(2, 'Another Show', live: true);

        $body = $this->mergeAgain(2, 1)->getBody();

        self::assertStringContainsString('These two titles were not split apart, so there is nothing to merge again.', $body);
        self::assertNull($this->appDb()->querySingle('SELECT merged_into_id FROM media_titles WHERE id = 1'));
        self::assertSame(0, RowCast::int($this->appDb()->querySingle('SELECT COUNT(*) FROM media_title_events')));
    }

    public function testMergeAgainMergesTheTitlesAPersonSplit(): void
    {
        $this->bootTheApp('merge-again');
        $this->title(1, 'Moved Show', live: false);
        $this->title(2, 'Moved Show', live: true);
        self::assertSucceeded($this->service(TitleMerge::class)->merge(1, 2, TitleChangeCause::tabularr(), 'files', self::NOW));
        self::assertSucceeded($this->service(TitleMerge::class)->split(1, TitleChangeCause::person(), true, self::NOW));

        $body = $this->mergeAgain(2, 1)->getBody();

        self::assertStringContainsString('Merged again.', $body);
        self::assertSame(2, $this->appDb()->querySingle('SELECT merged_into_id FROM media_titles WHERE id = 1'));
    }

    /**
     * The merge is made, and the Scan & Update that reads the title again cannot be queued for a
     * folder outside every library, so the notice says both in the warning tone, not as a success.
     */
    public function testANoticeWhoseScanCouldNotBeQueuedIsAWarning(): void
    {
        $this->bootTheApp('merge-again');
        $this->title(1, 'Moved Show', live: false);
        $this->title(2, 'Moved Show', live: true);
        self::assertSucceeded($this->service(TitleMerge::class)->merge(1, 2, TitleChangeCause::tabularr(), 'files', self::NOW));
        self::assertSucceeded($this->service(TitleMerge::class)->split(1, TitleChangeCause::person(), true, self::NOW));

        $body = $this->mergeAgain(2, 1)->getBody();

        self::assertMatchesRegularExpression('/inline-status--warning[^>]*>.*Merged again\. <span class="option-name">Scan &amp; Update<\/span> could not be queued: /s', $body);
        self::assertStringNotContainsString('inline-status--success', $body);
    }

    private function mergeAgain(int $titleId, int $otherId): Response
    {
        return $this->service(TitleHistoryController::class)
            ->mergeAgain(new Request('POST', "/ui/title/$titleId/merge-again", [], [], ['other_title_id' => (string) $otherId], ['id' => (string) $titleId]));
    }

    private function title(int $id, string $name, bool $live): void
    {
        $db = $this->appDb();
        $path = '/m/' . $id . '/' . $name;
        $removed = $live ? 'NULL, NULL' : "'" . self::NOW . "', 'missing'";
        foreach ([
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ($id, '$name', '$path', 'movie', '" . self::NOW . "', '" . self::NOW . "')",
            "INSERT INTO media_items (id, media_title_id, part_number, created_at, updated_at) VALUES ($id, $id, 1, '" . self::NOW . "', '" . self::NOW . "')",
            "INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason) VALUES ($id, '$path/film.mkv', 'film.mkv', 'mkv', 100, 1, '" . self::NOW . "', $removed)",
        ] as $sql) {
            self::assertTrue($db->exec($sql), $db->lastErrorMsg());
        }
    }
}
