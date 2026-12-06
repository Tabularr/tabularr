<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Library\ValueObjects\EpisodeParseResult;

class EpisodeParser
{
    /**
     * The most episodes one filename may claim through a range before the range is refused.
     *
     * The range pattern is user-configurable through `library.episode-range-pattern`,
     * and the expansion below is a `for` loop that materializes every ordinal between the two
     * captures. A pattern widened to `\d{1,9}` turns `S01E1-E99999999` into a
     * hundred-million-element array and the scan dies of memory exhaustion, and even the
     * shipped `\d{1,4}` lets `S01E0001-E9999` mint 9,999 episode entries for a single file.
     * Neither describes a real filename, because a multi-episode file carries a handful of
     * episodes and a double-length season opener two.
     *
     * Past this cap the range is refused rather than narrowed or truncated, because a
     * truncated range is a different fabrication, and the plain `SxxExx` match below takes
     * over with the one episode the name names.
     */
    private const int MAX_RANGE_EPISODES = 100;

    /**
     * The `SxxExx` token and every later episode joined to it in a multi-episode style Sonarr
     * writes, so an absolute number is read from what follows the last episode of
     * `S01E01E02E03 - 001-003` rather than from `E02E03`. The links are those the default range
     * pattern of {@see \App\Library\Factories\LibraryOptionsFactory} reads.
     */
    private const string EPISODE_TOKEN = '/S(?P<season>\d{1,4})E\d{1,4}'
        . '(?:(?:-?E|\s*-\s*S\k<season>E|[._ ]S\k<season>E|-(?=\d{1,4}(?![\da-z])))\d{1,4}(?!\d))*/i';

    public function __construct(private readonly string $rangePattern, private readonly LoggerInterface $logger) {}

    /**
     * @param string $notations One of {@see SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT}
     *        or `..._EXTENDED`, which the owning library path decides. Strict is the default
     *        and is byte for byte what this method did before the extended notations existed.
     * @param int|null $seasonFromFolder The season folder's number, which every extended
     *        notation needs because none of them names a season. Null means there is no season
     *        folder, and a file with no season folder parses to nothing under those notations
     *        rather than being assigned a season nothing states.
     * @param bool $quiet Whether a refused range goes unsaid, for a caller that reads again a name
     *        the scan already read when it found the file, so the warning is said once per file
     *        and not on every scan.
     */
    public function parse(
        string $filename,
        string $notations = SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_STRICT,
        ?int $seasonFromFolder = null,
        bool $quiet = false,
    ): EpisodeParseResult {
        $this->logger->debug('Parsing episode info from filename: ' . LogText::name($filename), LogCategory::forClass(self::class));

        $season = null;
        $episodes = [];

        if (@preg_match($this->rangePattern, $filename, $match) === 1) {
            $season = isset($match['season']) ? (int) $match['season'] : null;
            $start = isset($match['start']) ? (int) $match['start'] : null;
            $end = isset($match['end']) ? (int) $match['end'] : null;

            if ($start !== null && $end !== null && $end >= $start
                && $end - $start >= self::MAX_RANGE_EPISODES) {
                $this->logger->{$quiet ? 'debug' : 'warning'}(sprintf(
                    'Refusing episode range E%d–E%d (%d episodes, cap %d) in: %s',
                    $start,
                    $end,
                    $end - $start + 1,
                    self::MAX_RANGE_EPISODES,
                    $filename,
                ), LogCategory::forClass(self::class));
                $start = null;
            }

            if ($start !== null && $end !== null && $end >= $start) {
                for ($i = $start; $i <= $end; $i++) {
                    $episodes[] = $i;
                }
                $this->logger->debug(sprintf(
                    'Range match → S%02d E%02d–E%02d (%s episodes)',
                    $season ?? 0,
                    $start,
                    $end,
                    CountFormatter::format(count($episodes)),
                ), LogCategory::forClass(self::class));
            }
        }

        // A season may be year-based, as in S2009E01, so 1 to 4 season digits are allowed.
        if (empty($episodes) && preg_match('/S(?P<season>\d{1,4})E(?P<episode>\d{1,4})/i', $filename, $match) === 1) {
            $season = (int) $match['season'];
            $episodes[] = (int) $match['episode'];
            $this->logger->debug(sprintf('Single episode match → S%02dE%02d', $season, $episodes[0]), LogCategory::forClass(self::class));
        }

        if (empty($episodes) && $notations === SettingsRegistry::LIBRARY_EPISODE_NOTATIONS_EXTENDED) {
            [$season, $episodes] = $this->parseExtended($filename, $seasonFromFolder);
        }

        if (empty($episodes)) {
            $this->logger->debug('No episode pattern matched for: ' . LogText::name($filename), LogCategory::forClass(self::class));
        }

        $episodes = array_values(array_unique($episodes));
        $absoluteNumbers = $this->parseAbsoluteNumbers($filename, $episodes);

        return new EpisodeParseResult($season, $episodes, $absoluteNumbers);
    }

    /**
     * Reads anime absolute ordinals without promoting them to season-relative episodes.
     *
     * A name that holds no episode gives its absolute numbers under either notation and with or without
     * a season folder, because they never become an episode number: such a file joins only the episodes
     * Sonarr gave those numbers, see {@see AbsoluteEpisodeName}.
     *
     * @param list<int> $episodes
     * @return list<int>
     */
    private function parseAbsoluteNumbers(string $filename, array $episodes): array
    {
        $stem = pathinfo($filename, PATHINFO_FILENAME);

        if ($episodes === []) {
            return AbsoluteEpisodeName::in($stem, true);
        }

        if (preg_match(
            self::EPISODE_TOKEN,
            $stem,
            $episodeMatch,
            PREG_OFFSET_CAPTURE,
        ) !== 1) {
            return [];
        }

        $matchedToken = $episodeMatch[0][0];
        $matchedOffset = $episodeMatch[0][1];

        return AbsoluteEpisodeName::in(substr($stem, $matchedOffset + strlen($matchedToken)));
    }

    /**
     * The notations a library path reads only when it asks for them, tried in a fixed order
     * after `SxxExx` and the range pattern have found nothing.
     *
     * The order is the design. `1x01` names its own season and is tried first, because it is
     * the only one of the three that needs nothing from the folder. `E01` and `Ep01` come
     * next, and ` - 01 - ` last, because it is the loosest and would otherwise read a number
     * one of the others would have read better.
     *
     * Everything else stays unparsed on purpose: an absolute number, a bare `101` and
     * a date each need a season or a volume the name does not carry, so reading one writes an
     * episode number nobody stated. That is fabrication, and an empty column is better. An
     * absolute number is kept apart as one, and joins only an episode Sonarr numbers so.
     *
     * @return array{0: int|null, 1: list<int>}
     */
    private function parseExtended(string $filename, ?int $seasonFromFolder): array
    {
        // `1x01`, the one notation that carries its own season. Two digits at most for the
        // season, so a resolution such as `1920x1080` is not a season and an episode.
        if (preg_match('/(?<![\dx])(?<season>\d{1,2})x(?<episode>\d{1,3})(?![\dx])/i', $filename, $match) === 1) {
            $this->logger->debug(sprintf('Extended match 1x01 → S%02dE%02d', (int) $match['season'], (int) $match['episode']), LogCategory::forClass(self::class));

            return [(int) $match['season'], [(int) $match['episode']]];
        }

        // Everything below names an episode and no season, so without a season folder there is
        // no season to give it and the file stays unparsed.
        if ($seasonFromFolder === null) {
            return [null, []];
        }

        // `E01` and `Ep01`, on a word boundary so the `E` of `WEBDL` and the `EAC3` of a
        // quality tag are not episode ordinals.
        if (preg_match('/\bEp?(?<episode>\d{1,3})\b/i', $filename, $match) === 1) {
            $this->logger->debug(sprintf('Extended match E01 → S%02dE%02d', $seasonFromFolder, (int) $match['episode']), LogCategory::forClass(self::class));

            return [$seasonFromFolder, [(int) $match['episode']]];
        }

        // ` - 01 `, the anime shape, where the number is delimited by a spaced hyphen before
        // and whitespace or the end of the name after.
        //
        // One or two digits, never three, and that is the whole guard against the fabrication
        // this notation is capable of. `56 Days - 104.mkv` is a title with an absolute number
        // in it, and a three-digit form here would read it as episode 104 of season 1, which
        // is a number nobody wrote. `56 Days - 010.mkv` is refused for the same reason.
        if (preg_match('/ - (?<episode>\d{1,2})(?=\s|$)/', pathinfo($filename, PATHINFO_FILENAME), $match) === 1) {
            $this->logger->debug(sprintf('Extended match - 01 - → S%02dE%02d', $seasonFromFolder, (int) $match['episode']), LogCategory::forClass(self::class));

            return [$seasonFromFolder, [(int) $match['episode']]];
        }

        return [null, []];
    }
}
