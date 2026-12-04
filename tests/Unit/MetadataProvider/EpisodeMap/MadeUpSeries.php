<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\MetadataProvider\EpisodeMap\FileEpisode;
use App\MetadataProvider\Models\MetadataProviderEpisode;

/**
 * A made-up series of any size for the episode matcher, the same on every run, with what a long
 * daily series holds: specials numbered otherwise on each side, double episodes by parts and by
 * joined names, a season whose files follow the DVD order while Sonarr names the aired one, days
 * with two episodes, shifted and missing dates, runtimes of single and double length, server and
 * converted ids that are right and wrong, a person's answers, missing files, and files numbered
 * past the provider's last episode.
 *
 * The shape picks what the files carry: `aired` has the manager's names and dates and the file
 * names, `absolute` numbers both sides in one absolute order, `bare` has the episode's name only
 * in the file name and no date, and `unlike` names each file in another language than the provider.
 * Two shapes hold a daily show in one season: `daily` names no episode and tells them by their
 * dates alone, and `repeated` gives every episode the same name.
 */
final class MadeUpSeries
{
    /** The shapes {@see build()} takes. */
    public const array SHAPES = ['aired', 'absolute', 'bare', 'unlike', 'daily', 'repeated'];

    private const array WORDS = [
        'Amber', 'Birch', 'Cedar', 'Dune', 'Ember', 'Fjord', 'Grove', 'Heath', 'Islet', 'Juniper', 'Kelp', 'Larch',
        'Moss', 'Nettle', 'Oak', 'Pine', 'Quartz', 'Reed', 'Sage', 'Thorn', 'Umber', 'Vale', 'Willow', 'Yarrow',
    ];

    private const array OTHER_WORDS = [
        'Ambra', 'Betulla', 'Cedro', 'Duna', 'Brace', 'Fiordo', 'Boschetto', 'Brughiera', 'Isolotto', 'Ginepro', 'Alga', 'Larice',
        'Muschio', 'Ortica', 'Quercia', 'Pino', 'Quarzo', 'Canna', 'Salvia', 'Spina', 'Ombra', 'Valle', 'Salice', 'Achillea',
    ];

    /** Episodes of one season, which a daily series reaches in a year. */
    private const int SEASON = 250;

    private int $seed;

    private function __construct(int $seed)
    {
        $this->seed = $seed;
    }

    /**
     * @return array{files: list<FileEpisode>, targets: list<MetadataProviderEpisode>, absolute: bool, answers: array<int, list<string>>}
     */
    public static function build(int $episodes, string $shape): array
    {
        return (new self($episodes * 31 + strlen($shape)))->series($episodes, $shape);
    }

    /**
     * @return array{files: list<FileEpisode>, targets: list<MetadataProviderEpisode>, absolute: bool, answers: array<int, list<string>>}
     */
    private function series(int $count, string $shape): array
    {
        if ($shape === 'daily' || $shape === 'repeated') {
            return $this->oneSeason($count, $shape === 'repeated' ? 'Highlights' : '');
        }
        $absolute = $shape === 'absolute';
        $targets = [];
        $files = [];
        $answers = [];
        $start = 946684800;
        $day = 0;
        $dvd = $count >= 60 ? 2 : 0;
        $dvdOrder = $this->permutation(24);
        for ($i = 1; $i <= $count; $i++) {
            $season = intdiv($i - 1, self::SEASON) + 1;
            $number = ($i - 1) % self::SEASON + 1;
            // Every 40th day has two episodes, so a date alone tells neither.
            $day += $i % 40 === 0 ? 0 : 1;
            $date = gmdate('Y-m-d', $start + 86400 * $day);
            $name = $this->name($i);
            $duration = $i % 97 === 0 ? 2640.0 : ($i % 13 === 0 ? 1800.0 : 1320.0);
            $targetDate = $i % 53 === 0 ? null : $date;
            $targetName = $name;
            if ($i % 61 === 0) {
                // A double episode the provider lists as two parts and the library holds in one file.
                $targetName = $name . ' (1)';
            } elseif ($i % 61 === 1 && $i > 1) {
                $targetName = $this->name($i - 1) . ' (2)';
            }
            if ($season === $dvd && $number <= 24) {
                $targetName = $this->name($season * 1000 + $dvdOrder[$number - 1]);
            }
            $targets[] = new MetadataProviderEpisode($season, $number, $absolute ? $i : null, 'p' . $i, $targetName, $targetDate, $i % 17 === 0 ? null : $duration);
            if ($i % 19 === 0 || ($i % 61 === 1 && $i > 1)) {
                // The library misses this one, or the double episode's second part is in the file before.
                continue;
            }
            $entryId = $season * 100000 + $number;
            $fileName = 'Some Show - S' . sprintf('%02d', $season) . 'E' . sprintf('%03d', $number);
            $managerName = $name;
            $managerDate = $i % 29 === 0 ? null : ($season % 3 === 0 ? gmdate('Y-m-d', $start + 86400 * ($day + 1)) : $date);
            $seconds = $duration + $this->next(200) / 10 - 10;
            if ($i % 61 === 0) {
                $fileName .= '-E' . sprintf('%03d', $number + 1);
                $seconds = 2 * $duration + $this->next(100) / 10;
            }
            if ($season === $dvd && $number <= 24) {
                // Sonarr names the aired episode of the number, and the file the DVD episode it holds.
                $managerName = $this->name($season * 1000 + $number);
                $fileName .= ' - ' . $this->name($season * 1000 + $dvdOrder[$number - 1]);
            } elseif ($i % 41 === 0) {
                $managerName = $name . ' / ' . $this->name($i + 1);
                $fileName .= ' - ' . $managerName;
            } elseif ($i % 7 !== 0) {
                $fileName .= ' - ' . $name . ($i % 11 === 0 ? ' 1080p WEB-DL x264-GRP' : '');
            }
            if ($i % 23 === 0) {
                // Sonarr spells the name otherwise.
                $managerName = str_replace(' ', ', ', $managerName) . '!';
            }
            if ($shape === 'unlike') {
                $managerName = $this->otherName($i);
                $fileName = 'Some Show - S' . sprintf('%02d', $season) . 'E' . sprintf('%03d', $number) . ' - ' . $managerName;
            }
            if ($shape === 'bare') {
                $managerName = '';
                $managerDate = null;
            }
            $serverIds = $i % 31 === 0 ? ['p' . $i] : ($i % 157 === 0 ? ['p' . ($i + 3)] : []);
            $converted = $i % 43 === 0 ? 'p' . $i : ($i % 211 === 0 ? 'p' . ($i + 1) : '');
            $files[] = new FileEpisode($entryId, $season, $number, $absolute && $i % 37 !== 0 ? $i : null, $managerName, $managerDate, $i % 47 === 0 ? null : $seconds, [$entryId], $fileName . '.mkv', $serverIds, $converted);
            if ($i % 501 === 0) {
                $answers[$entryId] = $i % 1002 === 0 ? [] : ['p' . ($i + 2), 'gone-' . $i];
            }
        }
        // Files numbered past the provider's last episode.
        $last = intdiv($count - 1, self::SEASON) + 1;
        foreach ([1, 2, 3] as $past) {
            $number = ($count - 1) % self::SEASON + 1 + $past;
            $files[] = new FileEpisode($last * 100000 + $number, $last, $number, $absolute ? $count + $past : null, $shape === 'bare' ? '' : 'Beyond ' . $past, null, 1320.0, [$last * 100000 + $number], 'Some Show - S' . sprintf('%02d', $last) . 'E' . sprintf('%03d', $number) . '.mkv');
        }
        $this->specials(max(3, intdiv($count, 50)), $shape, $targets, $files);

        return ['files' => $files, 'targets' => $targets, 'absolute' => $absolute, 'answers' => $answers];
    }

    /**
     * Specials, which the two sides number each in their own way: half share their names, a fifth
     * of those with a date, and the rest are named otherwise on each side.
     *
     * @param list<MetadataProviderEpisode> $targets
     * @param list<FileEpisode> $files
     */
    private function specials(int $count, string $shape, array &$targets, array &$files): void
    {
        $order = $this->permutation($count);
        for ($s = 1; $s <= $count; $s++) {
            $name = 'Behind ' . $this->name(500000 + $s);
            $date = $s % 5 === 0 ? gmdate('Y-m-d', 946684800 + 86400 * (3 * $s)) : null;
            $targets[] = new MetadataProviderEpisode(0, $s, null, 's' . $s, $name, $date, 600.0);
            $at = $order[$s - 1];
            if ($s % 9 === 0) {
                continue;
            }
            $fileName = $s % 2 === 0 ? 'Behind ' . $this->name(500000 + $at) : 'Bonus ' . $this->name(700000 + $at);
            $fileDate = $at % 5 === 0 ? gmdate('Y-m-d', 946684800 + 86400 * (3 * $at)) : null;
            $files[] = new FileEpisode(900000 + $s, 0, $s, null, $shape === 'bare' ? '' : $fileName, $shape === 'bare' ? null : $fileDate, 600.0 + $s % 7, [900000 + $s], 'Some Show - S00E' . sprintf('%02d', $s) . ($s % 3 === 0 ? ' - ' . $fileName : '') . '.mkv');
        }
    }

    /**
     * A daily show in one season, with four episodes on three days, so a date alone tells only some,
     * an episode now and then that the library misses, and files without a date.
     *
     * @return array{files: list<FileEpisode>, targets: list<MetadataProviderEpisode>, absolute: bool, answers: array<int, list<string>>}
     */
    private function oneSeason(int $count, string $name): array
    {
        $files = [];
        $targets = [];
        for ($i = 1; $i <= $count; $i++) {
            $date = gmdate('Y-m-d', 946684800 + 86400 * intdiv($i * 3, 4));
            $targets[] = new MetadataProviderEpisode(1, $i, null, 'p' . $i, $name, $i % 101 === 0 ? null : $date, $i % 89 === 0 ? 2640.0 : 1320.0);
            if ($i % 11 === 0) {
                continue;
            }
            $files[] = new FileEpisode($i, 1, $i, null, $name, $i % 5 === 0 ? null : $date, 1320.0 + $this->next(300) / 10, [$i], sprintf('Some Show - S01E%05d.mkv', $i), $i % 67 === 0 ? ['p' . $i] : []);
        }

        return ['files' => $files, 'targets' => $targets, 'absolute' => false, 'answers' => []];
    }

    /** A name of four words, which no other episode of the series shares. */
    private function name(int $i): string
    {
        $w = self::WORDS;
        $c = count($w);

        return 'The ' . $w[$i % $c] . ' ' . $w[intdiv($i, $c) % $c] . ' ' . $w[intdiv($i, $c * $c) % $c] . ' ' . $w[intdiv($i, $c * $c * $c) % $c];
    }

    /** The same episode's name in another language, which shares no word with {@see name()}. */
    private function otherName(int $i): string
    {
        $w = self::OTHER_WORDS;
        $c = count($w);

        return 'Il ' . $w[$i % $c] . ' ' . $w[intdiv($i, $c) % $c] . ' ' . $w[intdiv($i, $c * $c) % $c] . ' ' . $w[intdiv($i, $c * $c * $c) % $c];
    }

    /** @return list<int> 1 to $count in an order of their own. */
    private function permutation(int $count): array
    {
        $order = range(1, $count);
        for ($k = $count - 1; $k > 0; $k--) {
            $j = $this->next($k + 1);
            [$order[$k], $order[$j]] = [$order[$j], $order[$k]];
        }

        return array_values($order);
    }

    /** A number from 0 below $below, from a generator that gives the same numbers on every machine. */
    private function next(int $below): int
    {
        $this->seed = ($this->seed * 1103515245 + 12345) % 2147483648;

        return intdiv($this->seed, 65536) % $below;
    }
}
