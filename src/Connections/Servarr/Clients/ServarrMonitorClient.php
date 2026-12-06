<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaManager\Models\MonitorTarget;

/**
 * Reads and sets the monitored flag that decides whether Sonarr, Radarr or Lidarr searches
 * for an item.
 *
 * Nothing here is cached, because a monitor decision acts on the state the application
 * holds at that moment. Every method returns a Result, so a read that failed is never taken
 * for an item with no files.
 */
class ServarrMonitorClient extends AbstractServarrClient
{
    /**
     * Sonarr's episode files for one series, from GET /episodefile?seriesId={id}.
     *
     * @return Result<list<array{id: int, path: string}>>
     */
    public function episodeFiles(ServarrContext $context, int $seriesId): Result
    {
        return $this->fileList($context, '/episodefile?seriesId=' . $seriesId, 'series ' . $seriesId);
    }

    /**
     * Sonarr's episodes for one series, from GET /episode?seriesId={id}. An episode with no
     * file carries `episodeFileId` 0.
     *
     * @return Result<list<array{id: int, episodeFileId: int, monitored: bool}>>
     */
    public function episodes(ServarrContext $context, int $seriesId): Result
    {
        $rows = $this->getJsonList(
            $context,
            $context->getApiPrefix() . '/episode?seriesId=' . $seriesId,
            'Could not read the episodes of series ' . $seriesId,
        );
        if ($rows === null) {
            return Result::dependencyFailure('Sonarr did not answer with the episodes of series ' . $seriesId . '.');
        }

        $episodes = [];
        foreach ($rows as $row) {
            if (!is_array($row) || Cast::toInt($row['id'] ?? 0) < 1) {
                continue;
            }
            $episodes[] = [
                'id' => Cast::toInt($row['id']),
                'episodeFileId' => Cast::toInt($row['episodeFileId'] ?? 0),
                'monitored' => Cast::toBool($row['monitored'] ?? false),
            ];
        }

        return Result::successWithArray($episodes);
    }

    /**
     * Radarr's monitored flag and file for one movie, from GET /movie/{id}. A movie with no
     * file answers `fileId` 0 and an empty `filePath`.
     *
     * @return Result<array{monitored: bool, fileId: int, filePath: string}>
     */
    public function movie(ServarrContext $context, int $movieId): Result
    {
        $row = $this->getJsonArray(
            $context,
            $context->getApiPrefix() . '/movie/' . $movieId,
            'Could not read movie ' . $movieId,
        );
        if ($row === null) {
            return Result::dependencyFailure('Radarr did not answer with movie ' . $movieId . '.');
        }

        $file = is_array($row['movieFile'] ?? null) ? $row['movieFile'] : [];

        return Result::successWithArray([
            'monitored' => Cast::toBool($row['monitored'] ?? false),
            'fileId' => Cast::toInt($file['id'] ?? 0),
            'filePath' => Cast::toString($file['path'] ?? ''),
        ]);
    }

    /**
     * Lidarr's track files for one album, from GET /trackfile?albumId={id}.
     *
     * @return Result<list<array{id: int, path: string}>>
     */
    public function albumTrackFiles(ServarrContext $context, int $albumId): Result
    {
        return $this->fileList($context, '/trackfile?albumId=' . $albumId, 'album ' . $albumId);
    }

    /**
     * Lidarr's monitored flag for one album, from GET /album/{id}.
     *
     * @return Result<bool>
     */
    public function albumMonitored(ServarrContext $context, int $albumId): Result
    {
        $row = $this->getJsonArray(
            $context,
            $context->getApiPrefix() . '/album/' . $albumId,
            'Could not read album ' . $albumId,
        );
        if ($row === null) {
            return Result::dependencyFailure('Lidarr did not answer with album ' . $albumId . '.');
        }

        return Result::successWithBool(Cast::toBool($row['monitored'] ?? false));
    }

    /**
     * The folder the app holds one episode's series, one movie, or one album's artist in, in the
     * app's own spelling, read now. A caller that monitors a recorded id again holds a path
     * against it, because the id may name another item since it was recorded.
     *
     * Sonarr answers an episode with its `seriesId` and Lidarr an album with its `artistId`, and
     * the folder is that series' or artist's `path`. A read that goes unanswered, an id the app
     * no longer holds, and a record of another id are all failures, so the caller sends nothing.
     *
     * @return Result<string>
     */
    public function folderOf(ServarrContext $context, MonitorTarget $target, int $id): Result
    {
        [$route, $parentKey, $parentRoute] = match ($target) {
            MonitorTarget::Episode => ['episode', 'seriesId', 'series'],
            MonitorTarget::Movie => ['movie', null, null],
            MonitorTarget::Album => ['album', 'artistId', 'artist'],
        };
        $name = ConnectionTypeCatalog::label($context->getType());
        $row = $this->getJsonArray($context, $context->getApiPrefix() . '/' . $route . '/' . $id, 'Could not read ' . $route . ' ' . $id);
        if ($row === null || Cast::toInt($row['id'] ?? 0) !== $id) {
            return Result::dependencyFailure(LogText::name($name) . ' did not answer with ' . $route . ' ' . $id . '.');
        }
        if ($parentKey !== null) {
            $parentId = Cast::toInt($row[$parentKey] ?? 0);
            $row = $parentId < 1 ? null : $this->getJsonArray($context, $context->getApiPrefix() . '/' . $parentRoute . '/' . $parentId, 'Could not read ' . $parentRoute . ' ' . $parentId);
            if ($row === null || Cast::toInt($row['id'] ?? 0) !== $parentId) {
                return Result::dependencyFailure(LogText::name($name) . ' did not answer with the ' . $parentRoute . ' of ' . $route . ' ' . $id . '.');
            }
        }
        $path = Cast::toString($row['path'] ?? '');

        return $path === ''
            ? Result::dependencyFailure(LogText::name($name) . ' did not say which folder holds ' . $route . ' ' . $id . '.')
            : Result::successWithString($path, '', LogLevel::Debug);
    }

    /**
     * Sets the monitored flag on the given items in one request.
     *
     * Sonarr takes PUT /episode/monitor, Radarr PUT /movie/editor and Lidarr PUT
     * /album/monitor. Each answers 2xx when the flag is set.
     *
     * @param list<int> $ids
     * @return Result<null>
     */
    public function setMonitored(ServarrContext $context, MonitorTarget $target, array $ids, bool $monitored): Result
    {
        if ($ids === []) {
            return Result::noOp('No item to change.');
        }

        [$path, $idsKey] = match ($target) {
            MonitorTarget::Episode => ['/episode/monitor', 'episodeIds'],
            MonitorTarget::Movie => ['/movie/editor', 'movieIds'],
            MonitorTarget::Album => ['/album/monitor', 'albumIds'],
        };

        $written = $this->writeJson(
            $context,
            'PUT',
            $context->getApiPrefix() . $path,
            [$idsKey => array_values($ids), 'monitored' => $monitored],
        );
        if ($written->isFailure()) {
            return Result::commandFailure(sprintf(
                '%s could not %s %s %s: %s',
                ConnectionTypeCatalog::label($context->getType()),
                $monitored ? 'monitor' : 'unmonitor',
                $target->value,
                implode(', ', $ids),
                $written->getMessage(),
            ))->withCause($written);
        }

        return Result::success(sprintf(
            '%s %s %s %s.',
            ConnectionTypeCatalog::label($context->getType()),
            $monitored ? 'monitors' : 'no longer monitors',
            $target->value,
            implode(', ', $ids),
        ), LogLevel::Info);
    }

    /**
     * One file list read, kept to the id and path every caller matches on.
     *
     * @return Result<list<array{id: int, path: string}>>
     */
    private function fileList(ServarrContext $context, string $query, string $owner): Result
    {
        $rows = $this->getJsonList(
            $context,
            $context->getApiPrefix() . $query,
            'Could not read the files of ' . $owner,
        );
        if ($rows === null) {
            return Result::dependencyFailure(ConnectionTypeCatalog::label($context->getType()) . ' did not answer with the files of ' . $owner . '.');
        }

        $files = [];
        foreach ($rows as $row) {
            if (!is_array($row) || Cast::toInt($row['id'] ?? 0) < 1) {
                continue;
            }
            $files[] = ['id' => Cast::toInt($row['id']), 'path' => Cast::toString($row['path'] ?? '')];
        }

        return Result::successWithArray($files);
    }
}
