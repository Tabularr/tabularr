<?php

declare(strict_types=1);

namespace App\MediaInfo\Database;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundValues;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * The subtitle tracks MediaInfo listed of many files at once, read from the library, so a task can
 * tell what a file holds before it opens it, such as whether a run's every file waits for a model
 * that is not installed.
 */
class StoredSubtitleTracks
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The format and the language of each subtitle track of the live file at each of `$paths`, keyed
     * by the path in the spelling given, as MediaInfo named them, with an empty language for a track
     * that names none. A path with no live file or no subtitle track is left out.
     *
     * @param list<string> $paths
     * @return Result<array<string, list<array{format: string, language: string}>>>
     */
    public function byPaths(array $paths): Result
    {
        /** @var array<string, list<string>> $givenByNormalized */
        $givenByNormalized = [];
        foreach ($paths as $path) {
            $normalized = PathNormalizer::normalize($path);
            if ($normalized !== '') {
                $givenByNormalized[$normalized][] = $path;
            }
        }

        $tracks = [];
        foreach (array_chunk(array_keys($givenByNormalized), SettingsRegistry::PATH_SCOPE_CHUNK_MAX_ENTRIES) as $chunk) {
            $in = SqlBoundValues::of(array_values($chunk), new SqlPlaceholderAllocator(), SQLITE3_TEXT);
            $rows = $this->runner->fetchAll(
                'SELECT mf.file_path, mt.format, mt.language
                 FROM media_files mf
                 JOIN mediainfo_text_tracks mt ON mt.media_file_id = mf.id
                 WHERE mf.file_path IN (' . $in->sql . ') AND mf.deleted_at IS NULL
                 ORDER BY mf.file_path, mt.stream_order',
                $in->bindings,
                'StoredSubtitleTracks::byPaths',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return Result::databaseFailure('Could not read the stored subtitle tracks')->withCause($rows);
            }
            foreach ($rows->getValue() as $row) {
                $track = ['format' => RowCast::string($row['format'] ?? null), 'language' => trim(RowCast::nullableString($row['language'] ?? null) ?? '')];
                foreach ($givenByNormalized[RowCast::string($row['file_path'] ?? null)] ?? [] as $given) {
                    $tracks[$given][] = $track;
                }
            }
        }

        return Result::successWithArray($tracks);
    }
}
