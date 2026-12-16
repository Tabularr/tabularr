<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Files;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\Library\Files\TrashCopyRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\LiveLibraryStatistics;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * The read of the files trashed with a video, which a restore of the video asks from the title page,
 * seeks the copies of that one file by `idx_task_trash_copies_media` on the statistics of a large
 * library, rather than walking every copy the trash holds.
 */
final class TrashCopiesOfAFilePlanTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    protected function setUp(): void
    {
        $this->bootTheApp('trash-copies-of-a-file-plan');
        LiveLibraryStatistics::installOn($this->appDb());
    }

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    public function testTheCopiesTrashedWithAFileAreSoughtByItsIndex(): void
    {
        $db = $this->appDb();
        [$read, $texts] = $db->recordingStatements(fn(): bool => $this->service(TrashCopyRepository::class)->trashedWith(1)->isSuccess());
        self::assertTrue($read, 'The read failed: ' . $db->lastErrorMsg());
        $plans = [];
        foreach ($texts as $sql) {
            if (preg_match('/^\s*(SELECT|WITH)\b/i', $sql) === 1) {
                $plans[] = $this->explain($db, $sql);
            }
        }

        self::assertStringContainsString('USING INDEX idx_task_trash_copies_media (', implode("\n", $plans));
    }

    private function explain(SqliteConnection $db, string $sql): string
    {
        $rows = $db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($rows, $db->lastErrorMsg() . ' in ' . $sql);
        $plan = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan[] = RowCast::string($row['detail'] ?? null);
        }

        return implode(' | ', $plan);
    }
}
