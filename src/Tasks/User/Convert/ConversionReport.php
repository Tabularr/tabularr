<?php

declare(strict_types=1);

namespace App\Tasks\User\Convert;

use App\Core\Files\TempDirectoryNames;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ByteFormatter;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;

/**
 * What a container conversion or remux did, for the task monitor: the container change and
 * the size before and after. The size sentence says that it states the sizes, so Staged Files,
 * whose row shows them, leaves it out.
 *
 * The sizes are measured before the install replaces the source, so a task reads them with
 * {@see self::sizeOf()} first and hands them over.
 */
final class ConversionReport
{
    public static function of(string $sourcePath, string $outputPath, ?int $sizeBefore, ?int $sizeAfter): FileReport
    {
        $from = strtoupper(pathinfo($sourcePath, PATHINFO_EXTENSION));
        $to = strtoupper(TempDirectoryNames::extensionOf($outputPath));
        $report = FileReport::summary($from === $to || $from === '' ? 'Remuxed ' . $to : 'Converted ' . $from . ' to ' . $to);

        if ($sizeBefore === null || $sizeAfter === null || $sizeBefore <= 0) {
            return $report;
        }

        $bytes = new ByteFormatter();
        $change = (int) round(abs($sizeAfter - $sizeBefore) / $sizeBefore * 100);
        $direction = match (true) {
            $change === 0              => 'about the same size',
            $sizeAfter < $sizeBefore   => $change . '% smaller',
            default                    => $change . '% larger',
        };

        return $report->withDetail(FileReportDetail::sizes(
            $bytes->format($sizeBefore) . ' to ' . $bytes->format($sizeAfter) . ', ' . $direction,
        ));
    }

    /** The container and source size a dry run would convert or remux. */
    public static function wouldConvert(string $sourcePath, string $targetExtension): FileReport
    {
        $from = strtoupper(pathinfo($sourcePath, PATHINFO_EXTENSION));
        $to = strtoupper($targetExtension);
        $report = FileReport::summary($from === $to || $from === '' ? 'Would remux ' . $to : 'Would convert ' . $from . ' to ' . $to);
        $size = self::sizeOf($sourcePath);
        return $size === null ? $report : $report->withDetail(FileReportDetail::text('Source size: ' . (new ByteFormatter())->format($size)));
    }

    /** A file's size in bytes, or null when it cannot be read. */
    public static function sizeOf(string $path): ?int
    {
        $size = is_file(WindowsLongPath::forPhp($path)) ? @filesize(WindowsLongPath::forPhp($path)) : false;
        return $size === false ? null : $size;
    }
}
