<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;

/**
 * How long a series' files that hold one episode each run, which tells how many episodes a file
 * of the same series named for several really holds.
 *
 * A file holds one episode when its item is linked to exactly one episode, and its length is the
 * runtime MediaInfo read. The figure is the median of those in the file's own season, or of the
 * whole series when the season has fewer than {@see LEAST_FILES}, so one special or one damaged
 * file does not move it. Fewer such files than that in the whole series give no figure.
 */
class SeriesEpisodeLength
{
    /** The least number of single-episode files a median rests on. */
    public const int LEAST_FILES = 3;

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $runnerFactory,
        LoggerInterface $logger,
    ) {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger);
    }

    /**
     * The median runtime in seconds of the single-episode files of the series library file
     * `$mediaFileId` belongs to, in season `$season` when it has enough of them, or null when
     * the series has too few.
     *
     * @return Result<float|null>
     */
    public function secondsFor(int $mediaFileId, ?int $season): Result
    {
        $title = $this->runner->fetchOne(
            'SELECT mi.media_title_id AS title FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mf.id = :file',
            [':file' => [$mediaFileId, SQLITE3_INTEGER]],
            'seriesOfFile',
            LogCategory::forClass(self::class),
        );
        if ($title->isFailure()) {
            return $title;
        }
        $row = $title->getValue();
        $titleId = is_array($row) ? RowCast::nullableInt($row['title'] ?? null) : null;
        if ($titleId === null) {
            return Result::successWithNullableFloat(null);
        }
        if ($season !== null) {
            $inSeason = $this->median($titleId, $season);
            if ($inSeason->isFailure() || $inSeason->getValue() !== null) {
                return $inSeason;
            }
        }

        return $this->median($titleId, null);
    }

    /**
     * The median, or null when fewer than {@see LEAST_FILES} files are known.
     *
     * @return Result<float|null>
     */
    private function median(int $titleId, ?int $season): Result
    {
        $read = $this->runner->fetchOne(
            /** @lang SQLite */
            '
            WITH singles AS (
                SELECT g.duration AS seconds
                FROM media_items mi
                JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
                JOIN mediainfo_general_tracks g ON g.media_file_id = mf.id
                JOIN media_entry_items mei ON mei.media_item_id = mi.id
                JOIN media_entries e ON e.id = mei.media_entry_id
                JOIN media_volumes v ON v.id = e.media_volume_id
                WHERE mi.media_title_id = :title AND mi.kind = \'media\'
                  AND g.duration > 0
                  AND (:season IS NULL OR v.number = :season)
                  AND (SELECT COUNT(*) FROM media_entry_items x WHERE x.media_item_id = mi.id) = 1
            )
            SELECT (SELECT COUNT(*) FROM singles) AS files,
                   (SELECT seconds FROM singles ORDER BY seconds LIMIT 1 OFFSET (SELECT COUNT(*) FROM singles) / 2) AS median',
            [':title' => [$titleId, SQLITE3_INTEGER], ':season' => [$season, $season === null ? SQLITE3_NULL : SQLITE3_INTEGER]],
            'seriesEpisodeLength',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $row = $read->getValue();
        $files = is_array($row) ? RowCast::int($row['files'] ?? 0) : 0;
        $median = is_array($row) ? RowCast::nullableFloat($row['median'] ?? null) : null;

        return Result::successWithNullableFloat($files >= self::LEAST_FILES ? $median : null);
    }
}
