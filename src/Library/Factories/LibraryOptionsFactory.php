<?php

declare(strict_types=1);

namespace App\Library\Factories;

use App\Config\Cli\RunOptions;
use App\Library\ValueObjects\LibraryScanOptions;

class LibraryOptionsFactory
{
    /**
     * The first episode and every later one a name gives, in each of the six multi-episode styles
     * Sonarr writes: Extend `S01E04-05-06`, Duplicate `S01E04 - S01E05` or `S01E04.S01E05`, Repeat
     * `S01E04E05`, Scene `S01E04-E05-E06`, Range `S01E04-06`, and Prefixed Range `S01E04-E06`. The
     * last episode the chain names is the end of the range, because a file's episodes follow one
     * another. A bare number after a hyphen is an episode only when no letter or digit follows it,
     * so `S01E04-1080p`, `S01E04-10bit`, and `S01E04-x265` name one episode, and a Duplicate link
     * names the same season, so `S01E04-S02E05` is no range. A season may be year-based, as in
     * S2009E01, so 1 to 4 season digits are allowed.
     */
    private const string DEFAULT_EPISODE_RANGE_PATTERN = '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})'
        . '(?:(?:-?E|\s*-\s*S\k<season>E|[._ ]S\k<season>E|-(?=\d{1,4}(?![\da-z])))(?P<end>\d{1,4})(?!\d))+/i';

    public function __construct(private readonly RunOptions $runOptions) {}

    public function create(): LibraryScanOptions
    {
        $defines = $this->parseDefines($this->runOptions->getDefines());

        $episodeRangePattern = trim((string) ($defines['library.episode-range-pattern'] ?? self::DEFAULT_EPISODE_RANGE_PATTERN));
        if ($episodeRangePattern === '') {
            $episodeRangePattern = self::DEFAULT_EPISODE_RANGE_PATTERN;
        }

        return new LibraryScanOptions($episodeRangePattern);
    }

    /** @param string[] $defines
     * @return array<string, string>
     */
    private function parseDefines(array $defines): array
    {
        $parsed = [];

        foreach ($defines as $define) {
            if (!is_string($define) || !str_contains($define, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $define, 2);
            $key = trim($key);
            if ($key === '') {
                continue;
            }

            $parsed[$key] = trim($value);
        }

        return $parsed;
    }
}
