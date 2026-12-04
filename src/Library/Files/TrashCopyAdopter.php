<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\TrashLocations;

/**
 * Records the backup copies only `media_file_events` still names, once, so a copy whose record
 * was lost with runtime.db comes back to Settings, Trash, Empty and retention.
 *
 * It walks events and never the trash, for the reason {@see \App\Tasks\Housekeeping\TrashRetentionSweeper}
 * states: a record the app wrote is proof the app put the file there. An entry is adopted when no
 * ledger records it, its path names one file under a recognized root, and that file exists. A bare
 * name from an old run names no one file, so it is left. An event names the file the run worked on,
 * so an adopted sidecar backup takes that file's path as `original_path`.
 *
 * A pass that met an unreachable root leaves the refresh owed, because a missing file there says
 * nothing. `trash.event_copies_adopted` records the first pass that could read every root. The
 * setting lives in the main database, so a restored backup from before it runs the pass again.
 */
class TrashCopyAdopter
{
    public const string DONE_SETTING = 'trash.event_copies_adopted';

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly TrashCopyRepository $copies,
        private readonly TrashLocations $locations,
        private readonly AppSettingsRepository $settings,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Runs the pass unless an earlier one finished it.
     *
     * @return Result<array{adopted: int, recorded: int, unnamed: int, missing: int, unreachable: int}>
     */
    public function run(): Result
    {
        $counts = ['adopted' => 0, 'recorded' => 0, 'unnamed' => 0, 'missing' => 0, 'unreachable' => 0];
        $done = $this->settings->getByKey(self::DONE_SETTING)->log($this->resultHandler, __METHOD__);
        if ($done->isFailure()) {
            return $done;
        }
        if (Cast::toBool(Cast::toStringKeyedArray($done->getValue())['value'] ?? false)) {
            return Result::successWithArray($counts, 'Trash copies were already adopted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array<string, bool> $roots */
        $roots = [];
        /** @var array<string, true> $seen */
        $seen = [];
        $after = 0;
        do {
            $batch = $this->runner->fetchAll(
                "SELECT e.id, e.media_file_id, e.job_id, e.details_json, e.created_at, mf.file_path,
                        COALESCE(NULLIF(TRIM(j.task_key), ''), NULLIF(TRIM(e.task_key), ''), '') AS task_key
                   FROM media_file_events e
                   LEFT JOIN jobs j ON j.id = e.job_id
                   LEFT JOIN media_files mf ON mf.id = e.media_file_id
                  WHERE e.id > :after AND e.details_json LIKE '%\"trash_files\"%'
                  ORDER BY e.id
                  LIMIT " . SettingsRegistry::TRASH_ADOPTION_EVENT_BATCH,
                [':after' => [$after, SQLITE3_INTEGER]],
                'events naming trash copies',
                LogCategory::forClass(self::class),
            );
            if ($batch->isFailure()) {
                return $batch;
            }
            $rows = $batch->getValue();
            foreach ($rows as $event) {
                $after = RowCast::int($event['id'] ?? 0);
                $adopted = $this->adoptFromEvent($event, $roots, $seen, $counts);
                if ($adopted->isFailure()) {
                    return $adopted;
                }
            }
        } while (count($rows) === SettingsRegistry::TRASH_ADOPTION_EVENT_BATCH);

        if ($counts['unreachable'] === 0) {
            $this->settings->upsertRaw(self::DONE_SETTING, '1')->log($this->resultHandler, __METHOD__);
        }

        return Result::successWithArray($counts, sprintf(
            'Adopted %d trash copies from the event log. Skipped %d a ledger records, %d with no exact path, %d no longer on disk, and %d under an unreachable trash root.',
            $counts['adopted'],
            $counts['recorded'],
            $counts['unnamed'],
            $counts['missing'],
            $counts['unreachable'],
        ), $counts['adopted'] > 0 ? LogLevel::Info : LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, bool> $roots
     * @param array<string, true> $seen
     * @param array{adopted: int, recorded: int, unnamed: int, missing: int, unreachable: int} $counts
     * @return Result<null>
     */
    private function adoptFromEvent(array $event, array &$roots, array &$seen, array &$counts): Result
    {
        $entries = Json::decodeStoredArrayOrEmpty(RowCast::string($event['details_json'] ?? ''))['trash_files'] ?? null;
        if (!is_array($entries)) {
            return Result::success();
        }

        $mediaFileId = RowCast::int($event['media_file_id'] ?? 0);
        $sourcePath = RowCast::string($event['file_path'] ?? '');
        foreach ($entries as $entry) {
            $recorded = is_array($entry) ? trim(Cast::toString($entry['filename'] ?? '')) : '';
            $absolute = $recorded === '' ? null : $this->locations->recordedPath($recorded);
            if (!is_array($entry) || $absolute === null) {
                $counts['unnamed']++;
                continue;
            }

            $isRecorded = $this->copies->isRecorded($mediaFileId, PathNormalizer::normalize($recorded), $absolute);
            if ($isRecorded->isFailure()) {
                return $isRecorded;
            }
            $key = PathNormalizer::onDiskKey($absolute);
            if ($isRecorded->getValue() === 1 || isset($seen[$key])) {
                $counts['recorded']++;
                continue;
            }

            if (!$this->rootAnswers($absolute, $roots)) {
                $counts['unreachable']++;
                continue;
            }
            if (!is_file(WindowsLongPath::forPhp($absolute))) {
                $counts['missing']++;
                continue;
            }

            $written = $this->copies->record(
                $mediaFileId,
                RowCast::int($event['job_id'] ?? 0),
                RowCast::string($event['task_key'] ?? ''),
                $sourcePath,
                [[...$entry, 'filename' => $absolute, 'original_path' => self::adoptedOriginalPath($entry, $sourcePath)]],
                RowCast::string($event['created_at'] ?? ''),
            );
            if ($written->isFailure()) {
                return $written;
            }
            $seen[$key] = true;
            $counts['adopted']++;
            $this->logger->info('Adopted a trash copy from the event log: ' . $absolute, LogCategory::forClass(self::class));
        }

        return Result::success();
    }

    /**
     * The path the copy's bytes sat at. Newer events recorded it. On an older event a sidecar
     * backup with no track is the file the run worked on, and any other copy never had a path.
     *
     * @param array<mixed> $entry
     */
    private static function adoptedOriginalPath(array $entry, string $sourcePath): ?string
    {
        $recorded = trim(Cast::toString($entry['original_path'] ?? ''));
        if ($recorded !== '') {
            return $recorded;
        }

        return ($entry['role'] ?? null) === TrashCopyRole::ORIGINAL_SUBTITLE && ($entry['track'] ?? null) === null && $sourcePath !== ''
            ? $sourcePath
            : null;
    }

    /**
     * Whether the root holding a path answers. A root is stat'ed once per pass.
     *
     * @param array<string, bool> $roots
     */
    private function rootAnswers(string $absolute, array &$roots): bool
    {
        $root = $this->locations->rootOf($absolute);
        if ($root === null) {
            return false;
        }
        $key = PathNormalizer::onDiskKey($root);

        return $roots[$key] ??= is_dir(WindowsLongPath::forPhp($root));
    }
}
