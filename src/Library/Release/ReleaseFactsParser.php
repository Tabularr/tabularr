<?php

declare(strict_types=1);

namespace App\Library\Release;

use App\Config\SettingsRegistry;
use App\Library\Extensions\FileTypeService;

/** Parses typed release facts from a filename. */
final class ReleaseFactsParser
{
    /**
     * The version a stored row was read with. A raise that stops reading a value adds the old
     * reading to {@see retiredReadings()}, or Re-read Release Facts keeps the stored value, because
     * it cannot tell it from one a rename carried.
     */
    public const int VERSION = 6;

    /**
     * A bare `WEB` is a web-dl to Sonarr when a resolution or a streaming service sits
     * beside it. The negative lookahead is what keeps `AMZN.WEBRip` out of it.
     *
     * @var array<string, string>
     */
    private const array SOURCE_PATTERNS = [
        'webdl'  => '/\bWEB[ ._-]?DL\b|\d+0p[-. ]WEB[-. ]|(?:AMZN|NF|DSNP|HULU|ATVP|PCOK|HMAX)[. -]WEB[. -](?!Rip)/i',
        'webrip' => '/\bWEB[ ._-]?RIP\b/i',
        'bluray' => '/\b(?:BLU[ ._-]?RAY|BDRIP|BRRIP)\b/i',
        'hdtv'   => '/\bHDTV\b/i',
        'remux'  => '/\bREMUX\b/i',
        'dvd'    => '/\bDVD(?:[ ._-]?R)?\b/i',
        'sdtv'   => '/\bSDTV\b/i',
        'rawhd'  => '/\bRAW[ ._-]?HD\b/i',
    ];

    /**
     * The name of each source, as Sonarr and Radarr spell it in a quality name.
     *
     * @var array<string, string>
     */
    public const array SOURCE_NAMES = [
        'webdl'  => 'WEBDL',
        'webrip' => 'WEBRip',
        'bluray' => 'Bluray',
        'hdtv'   => 'HDTV',
        'remux'  => 'Remux',
        'dvd'    => 'DVD',
        'sdtv'   => 'SDTV',
        'rawhd'  => 'Raw-HD',
    ];

    /** The `p` form of a resolution. */
    private const string PICTURE_LINES_PATTERN = '/(?<!\d)(480|576|720|1080|2160)p(?!\w)/i';

    /**
     * Tokens that are never a group name.
     *
     * The candidate is split on `.` and `-` and every segment is checked, because the
     * tail of `WEB-DL.H264` is `DL.H264` and only the segments give it away.
     *
     * @var array<string, true>
     */
    private const array RELEASE_GROUP_BLOCKLIST = [
        '480p' => true, '576p' => true, '720p' => true, '1080p' => true, '2160p' => true,
        'x264' => true, 'x265' => true, 'h264' => true, 'h265' => true, 'avc' => true,
        'h.264' => true, 'h.265' => true, 'hevc' => true, 'webdl' => true,
        'webrip' => true, 'web' => true, 'dl' => true, 'rip' => true, 'r' => true,
        'hd' => true, 'bluray' => true, 'ray' => true, 'brrip' => true, 'bdrip' => true,
        'hdtv' => true, 'remux' => true, 'dvd' => true, 'sdtv' => true, 'rawhd' => true,
        'proper' => true, 'repack' => true, '4k' => true, 'uhd' => true,
        'ddp' => true, 'dd' => true, 'aac' => true, 'eac3' => true, 'ac3' => true,
        'dts' => true, 'truehd' => true, 'atmos' => true, 'flac' => true, 'opus' => true,
        'hdr' => true, 'hdr10' => true, 'dv' => true, 'sdr' => true,
        '10bit' => true, '8bit' => true, '12bit' => true,
    ];

    /**
     * Radarr's edition suffixes, each as one alternation branch.
     *
     * Every branch is a phrase a release actually carries. There is no bare `edition` or
     * `ed` branch: `The.Ed.Sullivan.Show` is a title, not an edition.
     *
     * @var list<string>
     */
    private const array EDITION_PATTERNS = [
        "Director'?s?[ ._-]+Cut",
        'Extended[ ._-]+Edition',
        'Extended[ ._-]+Cut',
        'Theatrical[ ._-]+Cut',
        'Theatrical[ ._-]+Edition',
        'Ultimate[ ._-]+Edition',
        'Ultimate[ ._-]+Cut',
        'Final[ ._-]+Cut',
        'Special[ ._-]+Edition',
        'Anniversary[ ._-]+Edition',
        "Collector'?s?[ ._-]+Edition",
        'Criterion[ ._-]+Collection',
        'Unrated',
        'Uncut',
        'Remastered',
        'IMAX',
        'Criterion',
        'Despecialized',
        'Hybrid',
        'Recut',
        'Signature',
    ];

    /**
     * `$pictureResolution` stands in for a resolution the name leaves out, and only where the
     * name gives a source, so a bare `WEB-DL` of a 1080p picture reads `WEBDL-1080p`.
     *
     * A music file is named after its track, not its release, so `Merry-Go-Round.mp3` has no
     * release group and `Proper Heartbreak.mp3` is no Proper.
     *
     * @param list<string> $streamingServices
     */
    public function parse(
        string $filename,
        array $streamingServices = SettingsRegistry::RELEASE_STREAMING_SERVICES,
        ?int $pictureResolution = null,
    ): ReleaseFacts {
        if (FileTypeService::isPrimaryAudioExtension(pathinfo($filename, PATHINFO_EXTENSION))) {
            return ReleaseFacts::empty();
        }
        $stem = pathinfo(basename($filename), PATHINFO_FILENAME);
        $source = $this->source($stem);
        $resolution = $this->resolution($stem, $source) ?? ($source !== null ? $pictureResolution : null);

        return new ReleaseFacts(
            $source,
            $resolution,
            $this->qualityName($source, $resolution, $stem),
            $this->streamingService($stem, $streamingServices),
            $this->releaseGroup($stem),
            $this->edition($stem),
            preg_match('/(?:^|[ ._\-\[\(])PROPER(?:$|[ ._\-\]\)])/i', $stem) === 1,
            preg_match('/(?:^|[ ._\-\[\(])REPACK(?:$|[ ._\-\]\)])/i', $stem) === 1,
            $this->version($stem),
        );
    }

    /**
     * The values earlier versions read from a name and this one reads as something else, by field.
     * A row that holds one is wrong, where any other value its name lacks came with a rename.
     *
     * Version 1 read the episode title after a tag block as the group, and only the last part of
     * a hyphenated group. Versions 1 and 2 read `4K` and `UHD` as a group and gave them no
     * resolution, so a quality name there was the source alone. Versions 1 to 5 read the episode
     * title of Sonarr's default naming, `Show - S02E04 - Return [HDTV-1080p]`, as the group,
     * because the quality tag after it counted as the source the spaced form needs.
     *
     * @return array<string, list<string>>
     */
    public function retiredReadings(string $filename): array
    {
        $stem = pathinfo(basename($filename), PATHINFO_FILENAME);
        $source = $this->source($stem);
        $resolution = $this->resolution($stem, $source);
        $quality = $this->qualityName($source, $resolution, $stem);
        $label = self::SOURCE_NAMES[$source ?? ''] ?? null;

        return array_filter([
            'release_group' => $this->retiredGroups($stem),
            'quality_name' => $label !== null && $label !== $quality && preg_match(self::PICTURE_LINES_PATTERN, $stem) !== 1 ? [$label] : [],
        ]);
    }

    /** @return list<string> */
    private function retiredGroups(string $stem): array
    {
        $tail = self::withoutTrailingTag($stem);
        $groups = [];
        if (preg_match('/\s-\s+([A-Za-z0-9][A-Za-z0-9.]*)$/', $tail, $matches, PREG_OFFSET_CAPTURE) === 1
            && $this->hasSourceOrResolution($stem)
            && (preg_match('/\]\s+-\s/', $tail) === 1 || !$this->hasSourceOrResolution(substr($tail, 0, $matches[0][1])))) {
            $groups[] = self::firstToken($matches[1][0]);
        }
        $candidate = $this->groupCandidate($stem);
        if ($candidate === null) {
            return $groups;
        }
        $refused = self::refusedSegments($candidate);
        if ($refused === [] && preg_match('/\s-[A-Za-z0-9][A-Za-z0-9.-]*-([A-Za-z0-9][A-Za-z0-9.]*)$/', $tail, $matches) === 1) {
            $groups[] = self::firstToken($matches[1]);
        }
        if ($refused !== [] && array_diff($refused, ['4k', 'uhd']) === []) {
            $groups[] = self::firstToken($candidate);
        }

        return $groups;
    }

    private function source(string $stem): ?string
    {
        foreach (self::SOURCE_PATTERNS as $source => $pattern) {
            if (preg_match($pattern, $stem) === 1) {
                return $source;
            }
        }

        return null;
    }

    /**
     * The resolution a quality name gives a picture of this size, or null when neither side is
     * known. Either side reaching a step counts, so a cropped 1920x800 picture is 1080, and each
     * step sits a little under its standard size, so a 1916x1076 picture is 1080 as well.
     */
    public static function pictureResolution(?int $width, ?int $height): ?int
    {
        $width ??= 0;
        $height ??= 0;
        if ($width <= 0 && $height <= 0) {
            return null;
        }
        foreach ([[3200, 2100, 2160], [1800, 1000, 1080], [1200, 700, 720], [1000, 560, 576]] as [$minWidth, $minHeight, $resolution]) {
            if ($width >= $minWidth || $height >= $minHeight) {
                return $resolution;
            }
        }

        return 480;
    }

    /**
     * The vertical resolution from a `p` form, else `4K` or `UHD` as 2160, else the source.
     * Sonarr and Radarr rate DVD and SDTV as 480, and `[DVD]` and `[SDTV]` carry no `p` form.
     */
    private function resolution(string $stem, ?string $source): ?int
    {
        if (preg_match(self::PICTURE_LINES_PATTERN, $stem, $matches) === 1) {
            return (int) $matches[1];
        }
        if (preg_match('/(?<![A-Za-z0-9])(?:4K|UHD)(?![A-Za-z0-9])/i', $stem) === 1) {
            return 2160;
        }

        return in_array($source, ['dvd', 'sdtv'], true) ? 480 : null;
    }

    private function qualityName(?string $source, ?int $resolution, string $stem): ?string
    {
        if ($source === null) {
            return null;
        }

        $label = self::SOURCE_NAMES[$source] ?? null;
        if ($label === null || $resolution === null || in_array($source, ['dvd', 'sdtv'], true)) {
            return $label;
        }
        // A disc remux carries both tokens and the bluray pattern is checked first.
        // Sonarr and Radarr both call this one `Bluray-1080p Remux`.
        if ($source === 'bluray' && preg_match(self::SOURCE_PATTERNS['remux'], $stem) === 1) {
            return $label . '-' . $resolution . 'p Remux';
        }

        return $label . '-' . $resolution . 'p';
    }

    /**
     * The first of `$services` the name carries. A code that is also a word, such as `now`,
     * counts only where it stands as a tag, which {@see standsAsATag()} decides.
     *
     * @param list<string> $services
     */
    private function streamingService(string $stem, array $services): ?string
    {
        foreach ($services as $service) {
            if ($service === '') {
                continue;
            }
            $code = strtolower($service);
            $pattern = '/(?<![A-Za-z0-9])' . preg_quote($service, '/') . '(?![A-Za-z0-9])/i';
            if (!in_array($code, SettingsRegistry::RELEASE_STREAMING_SERVICE_WORDS, true)) {
                if (preg_match($pattern, $stem) === 1) {
                    return $code;
                }
                continue;
            }
            if (preg_match_all($pattern, $stem, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[0] as [$text, $offset]) {
                    if (self::standsAsATag($stem, $offset, strlen($text))) {
                        return $code;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Whether the text at `$offset` stands as a tag: set off by spaces or brackets inside square
     * brackets, as in `[CMv2 MAX]`, or just before the WEB source, as in `.MAX.WEB-DL`. A word of
     * an episode title stands outside the brackets, and a language list such as `[EN+IT]` joins
     * its codes with plus signs.
     */
    private static function standsAsATag(string $stem, int $offset, int $length): bool
    {
        if (preg_match('/\G[ ._\-]+WEB/i', $stem, $unused, 0, $offset + $length) === 1) {
            return true;
        }
        $before = $offset > 0 ? $stem[$offset - 1] : '';
        $after = $stem[$offset + $length] ?? '';
        if (!in_array($before, ['[', ' '], true) || !in_array($after, [']', ' '], true)) {
            return false;
        }
        $head = substr($stem, 0, $offset);
        $opened = strrpos($head, '[');
        if ($opened === false || $opened < (int) strrpos($head, ']')) {
            return false;
        }
        $tail = substr($stem, $offset + $length);
        $closed = strpos($tail, ']');

        return $closed !== false && $closed < (strpos($tail, '[') === false ? PHP_INT_MAX : strpos($tail, '['));
    }

    /**
     * The release group, or null when the tail of the name is a codec or a source tag.
     *
     * A tracker tag such as `[rarbg]` is stripped before the `-GROUP` form is read, the
     * way Sonarr's ReleaseGroupRegex ignores it. The spaced `- LAZY` form needs a source
     * or a resolution before it, or every `Show - S01E01 - Pilot` in a Plex library, and every
     * `Show - S02E04 - Return [HDTV-1080p]` of Sonarr's default naming, whose quality tag
     * follows the title, stores its episode title as the group. Nor is it read after a bracketed tag
     * block, as in `Show - S01E04 - 004 - [HDTV-1080p][x265] - Reunion`, where a naming
     * format puts the episode title after the tags; a group there is joined, as `]-GROUP`.
     *
     * A group set off by a space, as in `- Crisis in Port -Team-subs`, is read whole with its
     * own hyphens, as Sonarr names it. A scene name joins its group with no space, as in
     * `WEB-DL-LAZY`, so there only the last segment is the group.
     */
    private function releaseGroup(string $stem): ?string
    {
        $candidate = $this->groupCandidate($stem);
        if ($candidate === null) {
            return null;
        }
        if (self::refusedSegments($candidate) !== []) {
            return self::groupAfterACodec($candidate);
        }

        // A group is one token. What survives with a dot still in it is a run of tags
        // the blocklist does not name, so only its first token can be the group.
        return self::firstToken($candidate);
    }

    /** The group of a candidate such as `x265-GROUP`, which some releases write for `GROUP`. */
    private static function groupAfterACodec(string $candidate): ?string
    {
        return preg_match('/^(?:[xh]26[45]|hevc|avc|(?:8|10|12)bit)-([A-Za-z0-9]+)$/i', $candidate, $matches) === 1
            && self::refusedSegments($matches[1]) === [] ? $matches[1] : null;
    }

    private function groupCandidate(string $stem): ?string
    {
        $tail = self::withoutTrailingTag($stem);
        if (preg_match('/\s-([A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?)$/', $tail, $matches) === 1
            || preg_match('/-([A-Za-z0-9][A-Za-z0-9.]*)$/', $tail, $matches) === 1) {
            return $matches[1];
        }
        if (preg_match('/\s-\s+([A-Za-z0-9][A-Za-z0-9.]*)$/', $tail, $matches, PREG_OFFSET_CAPTURE) === 1
            && $this->hasSourceOrResolution(substr($tail, 0, $matches[0][1]))
            && preg_match('/\]\s+-\s/', $tail) !== 1) {
            return $matches[1][0];
        }
        if (preg_match('/^\s*\[\s*([A-Za-z0-9][A-Za-z0-9.-]*)\s*\]/', $stem, $matches) === 1
            || preg_match('/\[\s*([A-Za-z0-9][A-Za-z0-9.-]*)\s*\]\s*$/', $stem, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    private static function withoutTrailingTag(string $stem): string
    {
        return (string) preg_replace('/\s*\[[A-Za-z0-9._-]+\]\s*$/', '', $stem);
    }

    /**
     * The parts of a group candidate that the blocklist names, in lower case.
     *
     * @return list<string>
     */
    private static function refusedSegments(string $candidate): array
    {
        return array_values(array_filter(
            array_map(strtolower(...), preg_split('/[.-]/', $candidate) ?: []),
            static fn(string $segment): bool => isset(self::RELEASE_GROUP_BLOCKLIST[$segment]),
        ));
    }

    private static function firstToken(string $candidate): string
    {
        return explode('.', $candidate, 2)[0];
    }

    private function hasSourceOrResolution(string $stem): bool
    {
        $source = $this->source($stem);

        return $source !== null || $this->resolution($stem, $source) !== null;
    }

    private function edition(string $stem): ?string
    {
        if (preg_match('/\{edition-([^}]+)\}/i', $stem, $matches) === 1) {
            return trim($matches[1]);
        }
        $pattern = '/(?<![A-Za-z0-9])(' . implode('|', self::EDITION_PATTERNS) . ')(?![A-Za-z0-9])/i';
        if (preg_match($pattern, $stem, $matches) === 1) {
            return self::editionLabel($matches[1]);
        }

        return null;
    }

    /** `Extended.Edition` reads as `Extended Edition`, and `imax` as `IMAX`. */
    private static function editionLabel(string $raw): string
    {
        $spaced = trim((string) preg_replace('/[ ._-]+/', ' ', $raw));
        $words = [];
        foreach (explode(' ', $spaced) as $word) {
            if ($word === '') {
                continue;
            }
            $words[] = strtoupper($word) === 'IMAX' ? 'IMAX' : ucfirst(strtolower($word));
        }

        return implode(' ', $words);
    }

    /**
     * The `v2` of a re-encoded anime release.
     *
     * The common forms glue the version to the episode number, `01v2`, which is why a
     * digit before `v` is a match rather than a reason to refuse one.
     */
    private function version(string $stem): ?string
    {
        $pattern = '/(?:(?<=\d)v(\d+)|\[v(\d+)\]|(?<![A-Za-z0-9])v(\d+))(?![A-Za-z0-9])/i';
        if (preg_match($pattern, $stem, $matches) !== 1) {
            return null;
        }
        foreach ([1, 2, 3] as $group) {
            if (($matches[$group] ?? '') !== '') {
                return 'v' . $matches[$group];
            }
        }

        return null;
    }
}
