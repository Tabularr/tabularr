<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V268SubtitleDownloads;
use App\Core\Database\Migration\Steps\V269SubtitleDownloadSyncs;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V269 gives `media_subtitle_downloads` the two columns of the subtitle manager's own sync,
 * empty on every row it held, and a second run changes nothing.
 */
final class V269SubtitleDownloadSyncsTest extends LibraryMutationDatabaseTest
{
    public function testItAddsTheEmptySyncColumnsAndKeepsEveryRow(): void
    {
        $this->exec('DROP TABLE media_subtitle_downloads');
        self::assertSucceeded((new V268SubtitleDownloads())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        $this->exec("INSERT INTO media_subtitle_downloads (subtitle_hash, connection_id, outcome, provider, score, matches_json, missed_matches_json, action, asked, read_at)
                     VALUES ('abc', 1, 'found', 'opensubtitlescom', 91.67, '[]', '[]', 'downloaded', 1, '2026-11-30T00:00:00Z')");
        $step = new V269SubtitleDownloadSyncs();

        self::assertSame([269, true], [$step->targetVersion(), $step->describe() !== '']);
        self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));

        self::assertSame(
            [['subtitle_hash' => 'abc', 'provider' => 'opensubtitlescom', 'sync_offset_ms' => null, 'sync_scale' => null]],
            $this->rows('SELECT subtitle_hash, provider, sync_offset_ms, sync_scale FROM media_subtitle_downloads'),
        );
    }
}
