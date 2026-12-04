<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\ScriptTaskApi;

/**
 * Formats a byte count as a size string, such as "0 B", "512 B", "1.50 KB" or "3.20 GB".
 *
 * Whole bytes are shown without decimals, and every larger unit uses two decimal places.
 * It is a stateless value object with no dependencies.
 */
#[ScriptTaskApi('The single authority for sizes.')]
final class ByteFormatter
{
    private const array UNITS = ['B', 'KB', 'MB', 'GB', 'TB'];

    public function format(int $bytes): string
    {
        return $this->formatWithPrecision($bytes, 2);
    }

    /** A compact whole-unit size for bounded stat tiles. */
    public function formatRounded(int $bytes): string
    {
        return $this->formatWithPrecision($bytes, 0);
    }

    /**
     * Always megabytes with two decimals, as "1024.00 MB", so a fixed-width column of sizes
     * reads in one unit.
     */
    public function formatMegabytes(int $bytes): string
    {
        return sprintf('%.2f MB', $bytes / 1048576);
    }

    /**
     * Whole units below a gigabyte and two decimals from one up, as "645 MB" and "1.86 GB".
     * The Staged Files page writes a size difference this way, so it fits beside its meter.
     */
    public function formatStaged(int $bytes): string
    {
        return $bytes >= 1024 ** 3 ? $this->format($bytes) : $this->formatRounded($bytes);
    }

    /**
     * Whole units below a gigabyte and one decimal from one up, as "645 MB" and "1.9 GB".
     * The top bar's memory chip shows a size this way, so the figure stays short and a
     * gigabyte figure still moves when memory does.
     */
    public function formatCompact(int $bytes): string
    {
        return $bytes >= 1024 ** 3 ? $this->formatWithPrecision($bytes, 1) : $this->formatRounded($bytes);
    }

    private function formatWithPrecision(int $bytes, int $precision): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }

        $power = min((int) floor(log($bytes, 1024)), count(self::UNITS) - 1);
        $value = $bytes / (1024 ** $power);

        return number_format($value, $power === 0 ? 0 : $precision) . ' ' . self::UNITS[$power];
    }
}
