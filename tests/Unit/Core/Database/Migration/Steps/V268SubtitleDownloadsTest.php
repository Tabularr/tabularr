<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V268SubtitleDownloads;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V268 creates `media_subtitle_downloads`, empty, beside the subtitle checks, and running it a
 * second time keeps a row it holds.
 */
final class V268SubtitleDownloadsTest extends LibraryMutationDatabaseTest
{
    public function testItCreatesTheEmptyTableAndASecondRunKeepsItsRows(): void
    {
        $this->exec('DROP TABLE media_subtitle_downloads');
        $step = new V268SubtitleDownloads();

        self::assertSame([268, true], [$step->targetVersion(), $step->describe() !== '']);
        self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        self::assertSame([], $this->rows('SELECT * FROM media_subtitle_downloads'));

        $this->exec("INSERT INTO media_subtitle_downloads (subtitle_hash, connection_id, outcome, provider, score, matches_json, missed_matches_json, action, asked, read_at)
                     VALUES ('abc', 1, 'found', 'opensubtitlescom', 91.67, '[\"series\"]', '[]', 'downloaded', 1, '2026-11-30T00:00:00Z')");
        self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        self::assertSame(
            [['subtitle_hash' => 'abc', 'provider' => 'opensubtitlescom', 'score' => 91.67]],
            $this->rows('SELECT subtitle_hash, provider, score FROM media_subtitle_downloads'),
        );
    }

    public function testAnOutcomeItDoesNotKnowIsRefused(): void
    {
        self::assertFalse($this->db->exec("INSERT INTO media_subtitle_downloads (subtitle_hash, connection_id, outcome, read_at) VALUES ('x', 1, 'maybe', '2026-11-30')"));
    }
}
