<?php

declare(strict_types=1);

namespace Site\Brand;

/**
 * Builds a zip archive in memory from named contents, with no extension and no file written.
 *
 * Each entry is deflated with zlib, which every PHP build the site supports carries, so the
 * release step needs neither the zip extension nor the kit's Python build. The archive keeps
 * to the original format, with no ZIP64 records, so it holds less than 4 GB.
 */
final class ZipBuilder
{
    private const int VERSION = 20;

    /**
     * @param array<string, string> $entries Each entry's contents, by its path in the archive.
     * @param int $time The Unix time every entry is dated, read as UTC.
     */
    public static function build(array $entries, int $time): string
    {
        [$dosTime, $dosDate] = self::dosTime($time);
        $body    = '';
        $central = '';
        foreach ($entries as $name => $contents) {
            // An entry deflate cannot shrink, such as a PNG, is stored as it is.
            $deflated = gzdeflate($contents, 9);
            $shrinks  = is_string($deflated) && strlen($deflated) < strlen($contents);
            $packed   = $shrinks ? $deflated : $contents;
            $method   = $shrinks ? 8 : 0;
            $fields   = pack(
                'vvvvVVVv',
                0,
                $method,
                $dosTime,
                $dosDate,
                crc32($contents),
                strlen($packed),
                strlen($contents),
                strlen($name),
            );

            $central .= pack('Vvv', 0x02014b50, self::VERSION, self::VERSION) . $fields
                . pack('vvvvVV', 0, 0, 0, 0, 0, strlen($body)) . $name;
            $body .= pack('Vv', 0x04034b50, self::VERSION) . $fields . pack('v', 0) . $name . $packed;
        }

        return $body . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), strlen($central), strlen($body), 0);
    }

    /**
     * The MS-DOS time and date fields of a Unix time, which count from 1980 in steps of two seconds.
     *
     * @return array{0: int, 1: int}
     */
    private static function dosTime(int $time): array
    {
        $parts = array_map('intval', explode(' ', gmdate('Y n j G i s', max($time, 315532800))));

        return [
            ($parts[3] << 11) | ($parts[4] << 5) | intdiv($parts[5], 2),
            (($parts[0] - 1980) << 9) | ($parts[1] << 5) | $parts[2],
        ];
    }
}
