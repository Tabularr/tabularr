<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * Reads what the library knows of a video that may be a release's sample: the length its MediaInfo
 * gave, and whether a media manager or a media server lists the file as one of theirs.
 *
 * {@see ReleaseSampleRule} counts a video a sample only when both say it is one, because a video
 * that Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby lists is one they use, whatever its name
 * says, and its length tells a sample from an episode or a movie.
 */
class SampleVideoFacts
{
    /** One read for both facts, each from the index of its table on the file. */
    private const string SQL = <<<'SQL'
        SELECT (SELECT duration FROM mediainfo_general_tracks WHERE media_file_id = :read) AS duration,
               (EXISTS (SELECT 1 FROM mediamanager_files WHERE media_file_id = :manager)
                OR EXISTS (SELECT 1 FROM mediaserver_files WHERE media_file_id = :server)) AS listed
        SQL;

    /** The live library row of a path, for a video the caller knows only by its path. */
    private const string ID_SQL = 'SELECT id FROM media_files WHERE file_path = :path AND deleted_at IS NULL';

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, SqliteRunnerFactory $sqliteRunnerFactory, LoggerInterface $logger)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The video's length in seconds, null when MediaInfo has not read it, and whether a connected
     * app lists it.
     *
     * @return Result<array{seconds: ?float, listed: bool}>
     */
    public function of(int $mediaFileId): Result
    {
        return $this->ofRow($mediaFileId);
    }

    /**
     * The same facts of the live video at the path, as {@see of()} gives them. A path with no live row
     * has no length and is listed by no app.
     *
     * @return Result<array{seconds: ?float, listed: bool}>
     */
    public function ofPath(string $path): Result
    {
        $row = $this->runner->fetchOne(self::ID_SQL, [':path' => [PathNormalizer::normalize($path), SQLITE3_TEXT]], 'sample video row', LogCategory::forClass(self::class));
        if ($row->isFailure()) {
            return $row;
        }

        return $this->ofRow(Cast::toInt(($row->getValue() ?? [])['id'] ?? 0));
    }

    /** @return Result<array{seconds: ?float, listed: bool}> */
    private function ofRow(int $mediaFileId): Result
    {
        $row = $this->runner->fetchOne(self::SQL, [
            ':read'    => [$mediaFileId, SQLITE3_INTEGER],
            ':manager' => [$mediaFileId, SQLITE3_INTEGER],
            ':server'  => [$mediaFileId, SQLITE3_INTEGER],
        ], 'sample video facts', LogCategory::forClass(self::class));
        if ($row->isFailure()) {
            return $row;
        }
        $values = $row->getValue() ?? [];
        $seconds = $values['duration'] ?? null;

        return Result::successWithArray([
            'seconds' => $seconds === null ? null : Cast::toFloat($seconds),
            'listed'  => Cast::toBool($values['listed'] ?? false),
        ]);
    }
}
