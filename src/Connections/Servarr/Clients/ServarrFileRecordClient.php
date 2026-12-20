<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Registry\ConnectionFailure;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * Reads and writes what Sonarr, Radarr, and Lidarr record for the files of one title, past every cache,
 * because a rename on the disk changes it between two reads of one run.
 *
 * Nothing here asks for a library scan or a metadata refresh.
 */
class ServarrFileRecordClient extends AbstractServarrClient
{
    /**
     * The files of one series, movie, or album, as the app answers them.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function files(ServarrContext $context, int $titleId): Result
    {
        $by = match ($context->getType()) {
            'sonarr' => 'seriesId',
            'radarr' => 'movieId',
            default  => 'albumId',
        };

        return $this->rows($context, $context->getFileApiPath() . '?' . $by . '=' . $titleId, 'Error reading the files of title ' . $titleId);
    }

    /**
     * The episodes of one series, or the tracks of one album, each with the ID of its file.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function entries(ServarrContext $context, int $titleId): Result
    {
        return $this->rows($context, ($context->isLidarr() ? '/track?albumId=' : '/episode?seriesId=') . $titleId, 'Error reading what title ' . $titleId . ' holds');
    }

    /**
     * The records of the title's files that Sonarr or Radarr dropped, as its history holds them, the newest
     * first. It is empty for Lidarr, whose history says nothing of a file its library scan dropped, and where the history
     * could not be read though the app answers, because nothing else depends on it.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function dropped(ServarrContext $context, int $titleId): Result
    {
        $path = match ($context->getType()) {
            'sonarr' => '/history/series?eventType=episodeFileDeleted&seriesId=' . $titleId,
            'radarr' => '/history/movie?eventType=movieFileDeleted&movieId=' . $titleId,
            default  => '',
        };
        $answer = $path === '' ? [] : $this->fetchJsonList($context, $context->getApiPrefix() . $path, 'Error reading the history of title ' . $titleId, LogLevel::Warning);
        if ($answer instanceof ConnectionFailure) {
            if ($answer->gaveNothing()) {
                return $this->silent($context);
            }
            $answer = [];
        }
        $rows = array_map(Cast::toStringKeyedArray(...), array_values(array_filter($answer, is_array(...))));
        usort($rows, static fn(array $a, array $b): int => Cast::toString($b['date'] ?? '') <=> Cast::toString($a['date'] ?? ''));

        return Result::successWithArray($rows, 'Read ' . count($rows) . ' dropped records.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What Sonarr or Radarr reads in a file name, `GET /parse`, which looks at no file.
     *
     * @return Result<array<string, mixed>>
     */
    public function parse(ServarrContext $context, string $name): Result
    {
        $read = $this->getJsonArray($context, $context->getApiPrefix() . '/parse?title=' . rawurlencode($name), 'Error reading a file name');
        if ($read === null) {
            return $this->silent($context);
        }

        return Result::successWithArray(Cast::toStringKeyedArray($read), 'A file name is read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes the details of the files, each with its record's ID, in one request, or for Lidarr, whose
     * editor gives every file of a request the same values, in one for each group of files.
     *
     * @param non-empty-list<array<string, mixed>> $files
     * @return Result<null>
     */
    public function write(ServarrContext $context, array $files): Result
    {
        if (!$context->isLidarr()) {
            return $this->put($context, $context->getFileApiPath() . '/bulk', $files);
        }
        $groups = [];
        foreach ($files as $file) {
            $values = ['quality' => $file['quality'] ?? null, 'releaseGroup' => $file['releaseGroup'] ?? ''];
            $key = serialize($values);
            $groups[$key] ??= ['trackFileIds' => []] + $values;
            $groups[$key]['trackFileIds'][] = Cast::toInt($file['id'] ?? 0);
        }
        foreach ($groups as $group) {
            $written = $this->put($context, $context->getFileEditorEndpoint(), $group);
            if ($written->isFailure()) {
                return $written;
            }
        }

        return Result::success();
    }

    /**
     * @param array<array-key, mixed> $body
     * @return Result<null>
     */
    private function put(ServarrContext $context, string $path, array $body): Result
    {
        $url = $context->getApiPrefix() . $path;
        $response = $this->httpClient->put($url, ['X-Api-Key: ' . $context->getApiKey()], $body, ['log_failure' => false]);
        if ($response['ok']) {
            return Result::success();
        }
        $failure = $this->requestFailed($context, LogLevel::Warning, 'PUT', $url, $response);

        return $failure->gaveNothing() ? $this->silent($context) : Result::commandFailure(LogText::name($context->label()) . ' did not take the details of the files', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<list<array<string, mixed>>> */
    private function rows(ServarrContext $context, string $path, string $errorContext): Result
    {
        $answer = $this->fetchJsonList($context, $context->getApiPrefix() . $path, $errorContext, LogLevel::Warning);
        if ($answer instanceof ConnectionFailure) {
            return $this->silent($context);
        }
        $rows = [];
        foreach ($answer as $row) {
            if (is_array($row)) {
                $rows[] = Cast::toStringKeyedArray($row);
            }
        }

        return Result::successWithArray($rows, 'Read ' . count($rows) . ' records.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> The client has logged the request already. */
    private function silent(ServarrContext $context): Result
    {
        return Result::dependencyFailure(LogText::name($context->label()) . ' did not answer', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
