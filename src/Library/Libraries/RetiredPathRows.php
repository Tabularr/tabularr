<?php

declare(strict_types=1);

namespace App\Library\Libraries;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;

/**
 * The rows `library_paths` keeps of folders that were removed from a library, where the library
 * takes one of them back, in its dialog or by a move of its location.
 */
final class RetiredPathRows
{
    /** What two rows of one library that name one path share, whatever the case of its letters. */
    public static function key(string $path): string
    {
        return strtolower(trim($path));
    }

    /**
     * Folds the retired rows `$retiredIds` of a library's path into the row `$keptId` the library
     * keeps for it, so the library holds one row of the path.
     *
     * The kept row takes the start of a first scan a retired row recorded when it has none and a
     * file row still lies under the path, which is the rule a path added again follows, see
     * docs/LIBRARY_SCAN_CONTRACT.md "Before a library's first scan has started". The retired rows
     * and their media server rows are then deleted. Nothing else names a retired row: a file
     * names its library, not its path row, and a rule that names a removed folder reads it as
     * removed whether its row is kept or not. A live row in the list is left as it is, and a save of
     * the library retires it when its folders no longer list it.
     *
     * @param list<int> $retiredIds
     * @return Result<null>
     */
    public static function fold(SqliteStatementRunner $runner, LoggerInterface $logger, int $keptId, array $retiredIds, string $path): Result
    {
        $retiredIds = array_values(array_diff(array_unique($retiredIds), [$keptId]));
        if ($retiredIds === []) {
            return Result::success('No retired row of the path to fold.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $in = SqlFragment::placeholders($retiredIds, new SqlPlaceholderAllocator(), SQLITE3_INTEGER);
        [$fileLo, $fileHi] = PathNormalizer::prefixRange($path);
        $startResult = $runner->execute(
            'UPDATE library_paths
                SET first_scan_started_at = (SELECT MAX(retired.first_scan_started_at) FROM library_paths retired
                                              WHERE retired.id IN (' . $in->sql . ') AND retired.deleted_at IS NOT NULL)
              WHERE id = :kept_id
                AND first_scan_started_at IS NULL
                AND EXISTS (SELECT 1 FROM media_files mf WHERE mf.file_path >= :file_lo AND mf.file_path < :file_hi)',
            array_merge([
                ':kept_id' => [$keptId, SQLITE3_INTEGER],
                ':file_lo' => [$fileLo, SQLITE3_TEXT],
                ':file_hi' => [$fileHi, SQLITE3_TEXT],
            ], $in->bindings),
            'RetiredPathRows first scan',
            LogCategory::forClass(self::class),
        );
        if ($startResult->isFailure()) {
            return $startResult;
        }

        $serversResult = $runner->execute(
            'DELETE FROM library_path_media_servers
              WHERE library_path_id IN (SELECT id FROM library_paths WHERE id IN (' . $in->sql . ') AND deleted_at IS NOT NULL)',
            $in->bindings,
            'RetiredPathRows media servers',
            LogCategory::forClass(self::class),
        );
        if ($serversResult->isFailure()) {
            return $serversResult;
        }

        $deleteResult = $runner->execute(
            'DELETE FROM library_paths WHERE id IN (' . $in->sql . ') AND deleted_at IS NOT NULL',
            $in->bindings,
            'RetiredPathRows delete',
            LogCategory::forClass(self::class),
        );
        if ($deleteResult->isFailure()) {
            return $deleteResult;
        }

        $logger->info(sprintf(
            'Folded %s of the library path "%s" into its row %d, so the library holds one row of it.',
            CountFormatter::withNoun(count($retiredIds), 'retired row', 'retired rows'),
            LogText::path($path),
            $keptId,
        ), LogCategory::forClass(self::class));

        return Result::success('Retired rows of the path folded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
