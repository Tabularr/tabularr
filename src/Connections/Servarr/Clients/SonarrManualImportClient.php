<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Registry\ConnectionFailure;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Reads what Sonarr's Manual Import knows of the files of one series, `GET /manualimport?seriesId=`,
 * which lists every video in the series' folder with the episodes Sonarr has it on and the quality,
 * languages, and release group a Manual Import command must carry for it. Sonarr's Manage Episodes
 * reads the same list before it moves a file to another episode.
 */
class SonarrManualImportClient extends AbstractServarrClient
{
    /**
     * Every file Manual Import lists for the series, each as Sonarr answers it.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function files(ServarrContext $context, int $seriesId): Result
    {
        $url = $context->getApiPrefix() . '/manualimport?seriesId=' . $seriesId . '&filterExistingFiles=false';
        $listed = $this->fetchJsonList($context, $url, 'Error reading the files of series ' . $seriesId . ' for Manual Import');
        if ($listed instanceof ConnectionFailure) {
            return Result::commandFailure(LogText::name($context->getConnectionName()) . ' did not list the files of the series.', LogLevel::Debug)
                ->withFailureReason($listed)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $files = [];
        foreach ($listed as $file) {
            if (is_array($file)) {
                /** @var array<string, mixed> $file */
                $files[] = $file;
            }
        }

        return Result::successWithArray($files, 'Manual Import files read.', LogLevel::Debug);
    }
}
