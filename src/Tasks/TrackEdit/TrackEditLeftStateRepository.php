<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;

/**
 * The tracks a run of Edit Tracks from a schedule or a trigger left in a file while its presets
 * would change them again at every run, in `runtime.task_track_edit_left_states`.
 *
 * {@see TrackEditLaunchPlanner} remembers the tracks such a run leaves, and a later run of the same
 * presets skips a file whose tracks it remembers, because that run would change the file only for
 * the next run to change it again. The presets are known by their recipes, so a preset that is
 * edited is a new one, and its files are changed once more. Tabularr can lose every row, because a
 * lost row costs one more change of a file, after which the row is there again.
 *
 * A row belongs to a way of leaving tracks, not to a file, so a removed file and an edited preset
 * leave theirs behind. {@see wasLeft()} sets `left_at` to the time of each run that finds a row, and
 * Prune History and Logs deletes the rows no run has found for as long as it keeps the history of
 * runs, through {@see deleteLeftBefore()}.
 */
final class TrackEditLeftStateRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Whether a run of the presets `$presetKey` left a file with the tracks `$stateKey`, which sets
     * the row's `left_at` to `$now`, so a row that runs keep finding is never pruned.
     *
     * @return Result<bool>
     */
    public function wasLeft(string $presetKey, string $stateKey, int $now): Result
    {
        $found = $this->runner->execute(
            'UPDATE "runtime"."task_track_edit_left_states" SET left_at = MAX(left_at, :now) WHERE preset_key = :preset_key AND state_key = :state_key',
            [':preset_key' => [$presetKey, SQLITE3_TEXT], ':state_key' => [$stateKey, SQLITE3_TEXT], ':now' => [$now, SQLITE3_INTEGER]],
            NameMark::fromStars('whether *Edit Tracks* left these tracks before'),
            LogCategory::forClass(self::class),
        );
        if ($found->isFailure()) {
            return $found;
        }

        return Result::successWithBool($found->getValue() > 0, NameMark::fromStars('*Edit Tracks* looked up the tracks it left.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes every row no run has left or found since `$cutoff`, a Unix time, and returns how many
     * it deleted.
     *
     * The table has no index on `left_at`, so the delete reads every row. It holds one row for each
     * way a chain of presets that never settles left a file's tracks, which stays small, and Prune
     * History and Logs runs it with the other maintenance tasks.
     *
     * @return Result<int>
     */
    public function deleteLeftBefore(int $cutoff): Result
    {
        return $this->runner->execute(
            'DELETE /* plan-audit-allow */ FROM "runtime"."task_track_edit_left_states" WHERE left_at < :cutoff',
            [':cutoff' => [$cutoff, SQLITE3_INTEGER]],
            NameMark::fromStars('delete the tracks *Edit Tracks* left long ago'),
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Remembers that a run of the presets `$presetKey` leaves a file with the tracks `$stateKey`.
     *
     * @return Result<null>
     */
    public function remember(string $presetKey, string $stateKey, int $now): Result
    {
        $written = $this->runner->execute(
            'INSERT INTO "runtime"."task_track_edit_left_states" (preset_key, state_key, left_at) VALUES (:preset_key, :state_key, :now)
             ON CONFLICT(preset_key, state_key) DO UPDATE SET left_at = excluded.left_at',
            [':preset_key' => [$presetKey, SQLITE3_TEXT], ':state_key' => [$stateKey, SQLITE3_TEXT], ':now' => [$now, SQLITE3_INTEGER]],
            NameMark::fromStars('remember the tracks *Edit Tracks* left'),
            LogCategory::forClass(self::class),
        );
        if ($written->isFailure()) {
            return $written;
        }

        return Result::success(NameMark::fromStars('The tracks *Edit Tracks* left are remembered.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
