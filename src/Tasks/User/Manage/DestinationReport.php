<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Core\Files\LongNamePolicy;
use App\Core\Utils\PathNormalizer;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;

/** Names a destination relative to its library and keeps the full path in Details. */
final class DestinationReport
{
    /** @param list<string> $roots */
    public static function of(string $verb, string $newPath, array $roots, FileReportTagTone $tone = FileReportTagTone::Added, ?string $requestedPath = null): FileReport
    {
        $folder = PathNormalizer::normalize(dirname($newPath));
        $name = basename($folder);
        usort($roots, static fn(string $left, string $right): int => strlen($right) <=> strlen($left));
        foreach ($roots as $root) {
            if (PathNormalizer::isAncestorOrEqualOnDisk($root, $folder)) {
                $name = ltrim(substr($folder, strlen(rtrim(PathNormalizer::normalize($root), '/'))), '/') ?: basename($folder);
                break;
            }
        }

        $report = FileReport::summary($verb . ' to ' . $name)
            ->withDetail(FileReportDetail::tags('Destination', [['text' => basename($newPath), 'title' => $newPath]], $tone))
            ->withDetail(FileReportDetail::output($newPath));
        return self::withShortenedName($report, $requestedPath, $newPath);
    }

    /** Adds both names when the policy changes the requested name. */
    public static function withShortenedName(FileReport $report, ?string $requestedPath, string $newPath): FileReport
    {
        if ($requestedPath !== null && $requestedPath !== $newPath) {
            $report = $report->withDetail(FileReportDetail::text(sprintf(
                'Name shortened to fit %s: %s became %s',
                LongNamePolicy::SETTINGS_REFERENCE,
                basename($requestedPath),
                basename($newPath),
            )));
        }
        return $report;
    }
}
