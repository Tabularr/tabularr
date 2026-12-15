<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Adds `spoken_lines`, `sibling_lines`, and `line_gaps` to `runtime.cache_subtitle_timing_comparisons`,
 * what the timing comparison counted of a subtitle's lines beside the other subtitles of its
 * video, which New Subtitles reads to say that a subtitle may be forced or that it lacks lines in
 * a stretch. A kept row gets -1 and empty, which mean not counted, and its comparison runs again
 * anyway, because the comparison's rules key changed with these columns.
 */
final class R109SubtitleLineCounts implements RuntimeMigrationStep
{
    /** Each column with its definition, as the fresh table has them. */
    private const array COLUMNS = [
        'spoken_lines' => 'INTEGER NOT NULL DEFAULT -1',
        'sibling_lines' => 'INTEGER NOT NULL DEFAULT -1',
        'line_gaps' => "TEXT NOT NULL DEFAULT ''",
    ];

    public function targetVersion(): int
    {
        return 109;
    }

    public function describe(): string
    {
        return 'Keeping how many lines each new subtitle has beside the other subtitles of its video';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (self::COLUMNS as $column => $definition) {
            if (!$ddl->addColumnIfMissing($main, 'cache_subtitle_timing_comparisons', $column, $definition)) {
                return Result::databaseFailure('Could not add ' . $column . ' to the table of timing comparisons: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.cache_subtitle_timing_comparisons has the line counts.', LogLevel::Debug)->withCategory($category);
    }
}
