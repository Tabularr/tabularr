<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaFileRepository;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaTable\Presets\UiPresetRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\LiveLibraryStatistics;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * Each index V300 made again is the one SQLite picks for the statement it serves on the statistics of
 * a large library, so removing it fails here, see
 * {@see \App\Core\Database\Migration\Steps\V300RestoredIndexes}. Each case runs the reader the app
 * runs and plans every statement it ran.
 */
final class RestoredIndexPlansTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    protected function setUp(): void
    {
        $this->bootTheApp('restored-index-plans');
        LiveLibraryStatistics::installOn($this->appDb());
    }

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    /** @return array<string, array{0: \Closure(self): bool, 1: string}> */
    public static function readers(): array
    {
        return [
            'the presets of one kind' => [static fn(self $test): bool => $test->service(UiPresetRepository::class)->getTagWorkspaces()->isSuccess(), 'idx_ui_presets_kind_hidden'],
            'the audio tracks of one file' => [static fn(self $test): bool => is_array($test->service(MediaInfoRepository::class)->findAudioTrackRowsByMediaFileId(1)), 'idx_mediainfo_audio_tracks_media_file_id'],
            'whether a live file of that path, size, and time is known' => [static fn(self $test): bool => is_bool($test->service(MediaFileRepository::class)->hasLiveExactPathSizeMtime('/m/A/a.mkv', 10, 100, '/m/A')), 'idx_media_files_fast_live'],
        ];
    }

    /** @param \Closure(self): bool $read */
    #[DataProvider('readers')]
    public function testTheReaderSeeksTheRestoredIndex(\Closure $read, string $index): void
    {
        $db = $this->appDb();
        [$ran, $texts] = $db->recordingStatements(fn(): bool => $read($this));
        self::assertTrue($ran, 'The read failed: ' . $db->lastErrorMsg());
        $plans = [];
        foreach ($texts as $sql) {
            if (preg_match('/^\s*(SELECT|WITH)\b/i', $sql) === 1) {
                $plans[] = $this->explain($db, $sql);
            }
        }

        self::assertStringContainsString('USING INDEX ' . $index . ' (', implode("\n", $plans));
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
