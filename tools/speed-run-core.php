<?php

declare(strict_types=1);

/**
 * The pure half of `tools/speed-run.php`: a run's figures from its timed samples, the requests
 * that got slower than the run before it, the headers each request is asked with, and the title
 * whose page it times.
 *
 * Every method takes arrays and returns arrays, so `SpeedRunTest` runs the code the command runs
 * without a server. docs/TABLE_BENCHMARK.md "The timed speed run" is the guide.
 */

/** Turns each request's samples into its cold and warm time. */
final class SpeedRunFigures
{
    /**
     * The first sample of each request is its cold time, because it is the first request after a
     * restart and a dropped disk cache, and the median of the rest is its warm time.
     *
     * @param array<string, list<float>> $samples
     * @return array<string, array{cold_ms: float, warm_ms: float, samples: int}>
     */
    public static function of(array $samples): array
    {
        $figures = [];
        foreach ($samples as $request => $times) {
            if ($times === []) {
                continue;
            }
            $warm = array_slice($times, 1);
            sort($warm);
            $count = count($warm);
            $median = $count === 0 ? 0.0 : ($count % 2 === 1 ? $warm[intdiv($count, 2)] : ($warm[$count / 2 - 1] + $warm[$count / 2]) / 2);
            $figures[$request] = ['cold_ms' => round($times[0], 1), 'warm_ms' => round($median, 1), 'samples' => count($times)];
        }

        return $figures;
    }
}

/** Compares a run with the run saved before it. */
final class SpeedRunCompare
{
    /** A request is named when it takes more than this share longer than before. */
    public const float SLOWER_SHARE = 0.20;

    /** A change smaller than this many milliseconds is noise, whatever share of the time it is. */
    public const float NOISE_MS = 5.0;

    /**
     * The requests of `$after` whose cold or warm time is more than a fifth longer than in
     * `$before`, by more than the noise. A request only one of the two runs timed is not compared.
     *
     * @param array<string, array{cold_ms: float, warm_ms: float}> $before
     * @param array<string, array{cold_ms: float, warm_ms: float}> $after
     * @return list<array{request: string, when: string, before_ms: float, after_ms: float, change: float}>
     */
    public static function slower(array $before, array $after): array
    {
        $slower = [];
        foreach ($after as $request => $figures) {
            if (!isset($before[$request])) {
                continue;
            }
            foreach (['cold', 'warm'] as $when) {
                $was = (float) $before[$request][$when . '_ms'];
                $now = (float) $figures[$when . '_ms'];
                if ($was <= 0.0 || $now - $was <= self::NOISE_MS || $now <= $was * (1 + self::SLOWER_SHARE)) {
                    continue;
                }
                $slower[] = ['request' => (string) $request, 'when' => $when, 'before_ms' => $was, 'after_ms' => $now, 'change' => round($now / $was - 1, 2)];
            }
        }

        return $slower;
    }

    /**
     * The newest saved run before `$current`, by the time in its name, or null when there is none.
     *
     * @param list<string> $files
     */
    public static function previous(array $files, string $current): ?string
    {
        $runs = array_values(array_filter($files, static fn(string $file): bool => preg_match('/^speed-run-\d{8}T\d{6}Z\.json$/', $file) === 1 && strcmp($file, $current) < 0));
        sort($runs);

        return $runs === [] ? null : $runs[count($runs) - 1];
    }
}

/** The headers each request is asked with, as the browser sends them for it. */
final class SpeedRunHeaders
{
    /**
     * A page a person opens is asked for as a browser's address bar asks, with no JSON in its
     * Accept header, because the app answers a request that accepts JSON as the grid's own request
     * and counts a Folder view before it answers, where a page lists its folders first. A block, a
     * search, and a top bar part are asked for as the page's scripts ask.
     */
    public static function of(string $path): string
    {
        if (str_starts_with($path, '/ui/') || str_starts_with($path, '/partials/')) {
            return "Accept: text/html,application/json\r\nX-Requested-With: XMLHttpRequest\r\n";
        }

        return "Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8\r\n";
    }
}

/** Finds the title whose page the run times. */
final class SpeedRunTitle
{
    /**
     * The first title the Media Table lists, read from the body of its first Flat view block, whose
     * rows name their file's title as `attrs.title_id` and give 0 for a file with no title. Null
     * when the body is no block or lists no title, so the run stops rather than time another page.
     */
    public static function first(string $body): ?string
    {
        $block = json_decode($body, true);
        $rows = is_array($block) && is_array($block['data'] ?? null) && is_array($block['data']['rows'] ?? null) ? $block['data']['rows'] : [];
        foreach ($rows as $row) {
            $title = is_array($row) && is_array($row['attrs'] ?? null) ? ($row['attrs']['title_id'] ?? null) : null;
            if (is_int($title) && $title > 0) {
                return (string) $title;
            }
        }

        return null;
    }
}
