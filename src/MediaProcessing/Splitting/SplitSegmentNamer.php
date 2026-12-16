<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Utils\Cast;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\PathNormalizer;
use App\Library\Rename\ArrNameFormatter;
use App\Library\Rename\FilenameTemplateEngine;

/**
 * Names the files a split produces, one per episode it is handed.
 *
 * It reads no episode out of a filename. {@see SplitEpisodeResolver} decides which episodes a
 * file holds, from the identity chain the scan wrote and from `EpisodeParser` when there is
 * none, so one parse decides what a name means. A second parser here read `SxxExx-Eyy` alone,
 * and no library path's episode notations reached it.
 *
 * A segment keeps the source name and writes its ordinal block afresh, and an absolute range
 * right after it, so each part carries its own episode and absolute number. The text before that
 * block is the prefix, and the text after it carries the tag block, the episode titles and the
 * release group.
 */
final class SplitSegmentNamer
{
    /**
     * The ordinal block in a stem, which is the one part a segment replaces.
     *
     * The alternatives are the notations `EpisodeParser` reads, in its order, so the block cut
     * here is the block the parse read. The leftmost position wins, which is what matches
     * `S01E01` whole rather than the `E01` inside it.
     */
    /**
     * An absolute-number range right after the ordinal block, as in `S01E13-E14 - 013-014`.
     *
     * Only a range counts. A lone number there may as well open a title such as `101 Dalmatians`.
     */
    private const string RE_ABSOLUTE = '/^(\s+-\s+)(\d{2,4})(?:-\d{2,4})+(?=\s|$)/';

    private const string RE_ORDINAL = '/S\d{1,4}E\d{1,4}(?:(?:-E?|E)\d{1,4})*'
        . '|(?<![\dx])\d{1,2}x\d{1,3}(?:-\d{1,2}x\d{1,3})*'
        . '|\bEp?\d{1,3}\b'
        . '|(?<= - )\d{1,2}(?=\s|$)/i';

    /**
     * An episode block that names two or more episodes, as in `S01E01-E02`, `S01E01E02`,
     * `S01E01-02`, or `1x01-1x02`. These are the multi-episode forms of {@see RE_ORDINAL}, so a
     * name that holds one also gives each part its name.
     */
    private const string RE_MULTI_EPISODE = '/S\d{1,4}E\d{1,4}(?:(?:-E?|E)\d{1,4})+(?!\d)'
        . '|(?<![\dx])\d{1,2}x\d{1,3}(?:-\d{1,2}x\d{1,3})+(?!\d)/i';

    /**
     * A last title that ends in " - " and a text that names a version of the video, as Radarr's
     * edition names do, with "Extended" and "Uncensored" on their own as well. The title before it
     * is group 1 and the version is group 2.
     */
    private const string RE_VERSION_TAIL = "/^(.*\\S)\\s+-\\s+((?:Director'?s?|Extended|Theatrical|Ultimate|Final|Special|Anniversary|Collector'?s?|Uncut|Unrated|Uncensored|Remastered|IMAX|Recut)(?:\\s+(?:Cut|Edition|Version))?)$/i";

    /** Whether the file's name holds an episode block that names two or more episodes. Only the basename is read. */
    public static function hasMultiEpisodeFormat(string $filePath): bool
    {
        return preg_match(self::RE_MULTI_EPISODE, PathNormalizer::baseName($filePath)) === 1;
    }

    /**
     * The name each split segment gets, in episode order.
     *
     * @param string $filePath Any path. Only the basename is read.
     * @param int $season The season every segment carries.
     * @param list<int> $episodes The episode numbers, in the order the segments are cut.
     * @param list<string> $storedTitles The title stored for each episode, in the same order.
     *        A stored title wins over the file name, which a media manager may have shortened
     *        with "...", and an empty one leaves that part the title the file name gives it.
     * @param list<int|null> $storedAbsolutes The absolute number stored for each episode. A name
     *        carrying an absolute range gives each part its own number, the stored one when there
     *        is one and the range's first number counted on when not.
     * @return list<array{season: string, number: string, title: string, prefix: string, middle: string, releaseGroup: string, absolute: string}>|null
     *         Null when the name carries no ordinal block to write over, which leaves no way to
     *         name the output and is a refusal rather than a guess.
     */
    public function segmentsFor(string $filePath, int $season, array $episodes, array $storedTitles = [], array $storedAbsolutes = []): ?array
    {
        $stem = pathinfo(basename($filePath), PATHINFO_FILENAME);
        if (preg_match(self::RE_ORDINAL, $stem, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $block = Cast::toString($match[0][0]);
        $offset = Cast::toInt($match[0][1]);
        $prefix = substr($stem, 0, $offset);
        $remainder = substr($stem, $offset + strlen($block));
        $absolute = null;
        if (preg_match(self::RE_ABSOLUTE, $remainder, $absMatch) === 1) {
            $absolute = ['separator' => $absMatch[1], 'first' => (int) $absMatch[2], 'width' => strlen($absMatch[2])];
            $remainder = substr($remainder, strlen($absMatch[0]));
        }
        $parsed = $this->readRemainder($remainder, count($episodes));
        [$titles, $trailing] = self::trailingPart($parsed['titles'], $storedTitles);
        $width = $this->ordinalWidth($block);

        $segments = [];
        foreach (array_values($episodes) as $index => $episode) {
            $title = $this->titleFor($storedTitles[$index] ?? '', $titles[$index] ?? '');
            $segments[] = [
                ...EpisodeCode::fileNameParts($season, $episode, $width),
                'title'        => $title === '' ? $title : $title . $trailing,
                'prefix'       => $prefix,
                'middle'       => $parsed['middle'],
                'releaseGroup' => $parsed['releaseGroup'],
                'absolute'     => $absolute === null ? '' : $absolute['separator'] . str_pad(
                    (string) ($storedAbsolutes[$index] ?? $absolute['first'] + $index),
                    $absolute['width'],
                    '0',
                    STR_PAD_LEFT,
                ),
            ];
        }

        return $segments;
    }

    /**
     * The titles read from the name with a trailing part taken off the last one, and that part,
     * such as " - Extended", which every segment then carries after its own title. A name joins
     * the episode titles and then adds what belongs to the whole file, so without this the last
     * part alone kept it, and a look-alike file without it gave its first part the same name.
     *
     * Sonarr writes a colon in a title as " - ", so a dash in the last title is the title's own
     * unless something says otherwise. A stored title of the last episode says where its title
     * ends, so whatever the name adds after it is the trailing part. With no stored title, only a
     * text that names a version of the video, such as "Extended" or "Director's Cut", is taken
     * off. A name with fewer titles than episodes has none, because its one title may be the
     * whole of it.
     *
     * @param list<string> $titles The titles read from the name, one per episode.
     * @param list<string> $storedTitles
     * @return array{list<string>, string}
     */
    private static function trailingPart(array $titles, array $storedTitles): array
    {
        $last = count($titles) - 1;
        if ($last < 1 || in_array('', $titles, true)) {
            return [$titles, ''];
        }
        $named = $titles[$last];
        $storedTitle = trim($storedTitles[$last] ?? '');
        // A name holds the title as Sonarr ends it, or with its last marks as an older name has it.
        $spellings = array_filter([self::cleaned($storedTitle), FilenameTemplateEngine::cleanFileName($storedTitle)], static fn(string $title): bool => $title !== '');
        foreach ($spellings as $stored) {
            $tail = substr($named, strlen($stored));
            if (strncasecmp($named, $stored, strlen($stored)) === 0 && preg_match('/^\s+-\s+\S/', $tail) === 1) {
                return [[...array_slice($titles, 0, $last), substr($named, 0, strlen($stored))], ' - ' . ltrim(ltrim($tail), '- ')];
            }
        }
        if ($spellings !== []) {
            return [$titles, ''];
        }
        if (preg_match(self::RE_VERSION_TAIL, $named, $match) !== 1) {
            return [$titles, ''];
        }
        return [[...array_slice($titles, 0, $last), $match[1]], ' - ' . $match[2]];
    }

    /** The stored title, cleaned for a file name, or the file name's title when none is stored. */
    private function titleFor(string $stored, string $fromFileName): string
    {
        $cleaned = self::cleaned($stored);

        return $cleaned !== '' ? $cleaned : $fromFileName;
    }

    /** A stored title as a template writes it into a file name, so a rename leaves the segment's name alone. */
    private static function cleaned(string $stored): string
    {
        return FilenameTemplateEngine::cleanFileName(ArrNameFormatter::episodeTitle(trim($stored)));
    }

    /**
     * How many digits a segment's episode number is padded to, from the source's own first
     * episode ordinal and never fewer than two.
     *
     * A file named `S01E001-E002` keeps its three digits, so the segments sort beside their
     * siblings rather than beside a two-digit run of the same show.
     */
    private function ordinalWidth(string $block): int
    {
        if (preg_match('/(?:S\d{1,4})?E?(\d+)/i', $block, $match) !== 1) {
            return 2;
        }

        return max(2, strlen($match[1]));
    }

    /** @param array<string, mixed> $ep */
    public function epToString(array $ep): string
    {
        $prefix = Cast::toString($ep['prefix'] ?? '');
        $middle = Cast::toString($ep['middle'] ?? ' ');
        $releaseGroup = Cast::toString($ep['releaseGroup'] ?? '');
        $title = Cast::toString($ep['title'] ?? '');

        // A blank title drops the dash-style middle separators and keeps bracketed tag blocks.
        if (trim($title) === '') {
            $hasBracketedTags = (bool) preg_match('/\[[^\]]+\]/', $middle . $releaseGroup);

            if ($hasBracketedTags) {
                // Keep the middle (so tag blocks remain) but avoid producing " -  -RG" when both
                // middle ends with a dash separator and releaseGroup starts with a dash.
                $middle = $middle === '' ? ' ' : $middle;

                // Remove a trailing title-separator dash when title is blank:
                // " - [tags] - " -> " - [tags]"
                $middle = preg_replace('/\s*-\s*$/', '', rtrim($middle)) ?? rtrim($middle);

                if ($releaseGroup !== '') {
                    $rgTrim = ltrim($releaseGroup);

                    // Keep exactly one leading separator before RG.
                    // "-NTS" => " -NTS", "NTS" => " -NTS"
                    if (str_starts_with($rgTrim, '-')) {
                        $releaseGroup = ' ' . $rgTrim;
                    } else {
                        $releaseGroup = ' -' . $rgTrim;
                    }
                }
            } else {
                // No bracketed tags: remove the middle separators and keep the release group with spacing.
                $middle = '';
                $releaseGroup = $releaseGroup !== '' ? ' ' . ltrim($releaseGroup) : '';
            }
        } else {
            // Title present: ensure a separator exists, a single space when there is none.
            $middle = $middle === '' ? ' ' : $middle;
            // Keep releaseGroup as it stands, since it usually includes the leading dash.
        }

        return rtrim($prefix . Cast::toString($ep['season'] ?? '') . Cast::toString($ep['number'] ?? '') . Cast::toString($ep['absolute'] ?? '') . $middle . $title . $releaseGroup);
    }

    /**
     * Splits what follows the ordinal block into a middle separator, one title per episode and
     * a release group.
     *
     * Example remainder:
     *   " - [HDTV-1080p][EAC3 5.1][x265] - Pups Make a Splash and Pups Fall Festival -LAZY"
     *
     * Returns:
     *    [
     *      'middle' => ' - [HDTV-1080p][EAC3 5.1][x265] - ',
     *      'titles' => ['Pups Make a Splash', 'Pups Fall Festival'],
     *      'releaseGroup' => ' -LAZY',
     *    ]
     *
     * It always answers. A remainder naming no title gives every segment a blank one, which
     * {@see epToString()} renders as the ordinal alone. A name with nothing after its ordinal is
     * still a name, and refusing it here would refuse the split.
     *
     * @return array{middle: string, titles: list<string>, releaseGroup: string}
     */
    private function readRemainder(string $remainder, int $episodeCount): array
    {
        $remainder = rtrim($remainder);

        // The last " -..." in the remainder, whitespace then a dash then a non-space, is the
        // release group.
        $body = $remainder;
        $releaseGroup = '';
        if (preg_match('/^(.*?)(\s+-\S.*)$/', $remainder, $m) === 1) {
            $body = rtrim($m[1]);
            $releaseGroup = $m[2];
        }

        // " - [tags][tags] - Titles", then " - Titles", then " Titles". The most specific
        // match wins, so a tag block stays in the middle rather than becoming the first
        // episode's title.
        foreach ([
            '/^(\s*-\s*(?:\[[^]]+]\s*)*-\s*)(.+)$/',
            '/^(\s*-\s*)(.+)$/',
            '/^(\s+)(.+)$/',
        ] as $pattern) {
            if (preg_match($pattern, $body, $m) === 1) {
                return [
                    'middle'       => $m[1],
                    'titles'       => $this->splitTitles($m[2], $episodeCount),
                    'releaseGroup' => $releaseGroup,
                ];
            }
        }

        return [
            'middle'       => '',
            'titles'       => $this->splitTitles($body, $episodeCount),
            'releaseGroup' => $releaseGroup,
        ];
    }

    /**
     * One title per episode, from titles joined with " + ", as Sonarr's Episode Title token joins
     * them, or with " and ", as its Episode CleanTitle token does. A plus sign is read as the join,
     * because a title rarely holds one, unless it gives more pieces than episodes and " and " gives
     * a title for each.
     *
     * @return list<string> Exactly $episodeCount entries, padded with blanks.
     */
    private function splitTitles(string $titlesPart, int $episodeCount): array
    {
        $byPlus = preg_split('/\s+\+\s+/', trim($titlesPart)) ?: [];
        $byWord = preg_split('/\s+and\s+/i', trim($titlesPart)) ?: [];
        $isPlus = count($byPlus) > 1 && (count($byPlus) <= $episodeCount || count($byWord) < $episodeCount);
        $parts = $isPlus ? $byPlus : $byWord;

        $parts = array_values(array_filter(
            array_map('trim', $parts),
            static fn(string $title): bool => $title !== '',
        ));

        $count = count($parts);

        if ($count === 0) {
            return array_fill(0, $episodeCount, '');
        }

        // Fewer titles than episodes fills from the front and leaves the rest blank, which is
        // what one title over a two-episode file means.
        if ($count < $episodeCount) {
            return array_merge($parts, array_fill(0, $episodeCount - $count, ''));
        }

        if ($count === $episodeCount) {
            return $parts;
        }

        // Too many pieces: the last (episodeCount - 1) separators are the boundaries.
        $firstTitlePartCount = $count - $episodeCount + 1;

        return array_merge(
            [implode($isPlus ? ' + ' : ' and ', array_slice($parts, 0, $firstTitlePartCount))],
            array_slice($parts, $firstTitlePartCount),
        );
    }
}
