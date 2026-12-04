<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaItemKind;

/**
 * Finds the file a search hit stands for in the Tracks Preset Builder's sample file picker.
 *
 * A file qualifies when it is live, in a container Edit Tracks edits, and has MediaInfo, so
 * the result panel can always compile it. Of several, the first by path wins, which puts a
 * show's first episode first. A film's extras come after its feature, so the sample is the film.
 */
class TrackPresetSampleFileRepository
{
    /** A live file in a container Edit Tracks edits, with MediaInfo. */
    private const string QUALIFIES = "mf.deleted_at IS NULL
          AND mf.file_extension IN ('mkv', 'mp4', 'm4v')
          AND EXISTS (SELECT 1 FROM mediainfo_general_tracks g WHERE g.media_file_id = mf.id)";

    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        private readonly LoggerInterface $logger,
        SqliteRunnerFactory $runnerFactory,
    ) {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $this->logger, SqliteRetryPolicy::defaultRead());
    }

    /** @return array{id: int, path: string}|null The first qualifying file of a title, a feature before an extra. */
    public function firstFileOfTitle(int $mediaTitleId): ?array
    {
        $fetch = $this->runner->fetchOne(
            'SELECT mf.id, mf.file_path FROM media_items mi
             CROSS JOIN media_files mf ON mf.media_item_id = mi.id
             WHERE mi.media_title_id = :id AND ' . self::QUALIFIES . '
             ORDER BY mi.kind = :extra_kind, mf.file_path',
            [':id' => [$mediaTitleId, SQLITE3_INTEGER], ':extra_kind' => [MediaItemKind::EXTRA, SQLITE3_TEXT]],
            'firstFileOfTitle',
            LogCategory::forClass(self::class),
        );

        return $fetch->isFailure() ? null : $this->file($fetch->getValue());
    }

    /** @return array{id: int, path: string}|null The first qualifying file of an episode or another entry. */
    public function firstFileOfEntry(int $mediaEntryId): ?array
    {
        $fetch = $this->runner->fetchOne(
            'SELECT mf.id, mf.file_path FROM media_entry_items mei
             CROSS JOIN media_files mf ON mf.media_item_id = mei.media_item_id
             WHERE mei.media_entry_id = :id AND ' . self::QUALIFIES . '
             ORDER BY mf.file_path',
            [':id' => [$mediaEntryId, SQLITE3_INTEGER]],
            'firstFileOfEntry',
            LogCategory::forClass(self::class),
        );

        return $fetch->isFailure() ? null : $this->file($fetch->getValue());
    }

    /** @return array{id: int, path: string}|null The file at this path, when it qualifies. */
    public function fileAtPath(string $path): ?array
    {
        $fetch = $this->runner->fetchOne(
            'SELECT mf.id, mf.file_path FROM media_files mf WHERE mf.file_path = :path AND ' . self::QUALIFIES,
            [':path' => [$path, SQLITE3_TEXT]],
            'fileAtPath',
            LogCategory::forClass(self::class),
        );

        return $fetch->isFailure() ? null : $this->file($fetch->getValue());
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array{id: int, path: string}|null
     */
    private function file(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }

        return ['id' => RowCast::int($row['id'] ?? null), 'path' => RowCast::string($row['file_path'] ?? null)];
    }
}
