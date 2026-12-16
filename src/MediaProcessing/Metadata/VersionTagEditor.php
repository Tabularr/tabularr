<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata;

/**
 * Stamps, bumps, and sorts the install's version tag in a media filename.
 *
 * Pure string logic: the caller supplies a {@see VersionTagStyle}. This class
 * does not import Tasks or Servarr, and it never talks to disk.
 *
 * {@see getNewVersionPath()} is the mutating entry: it bumps an existing tag or inserts a
 * new one. {@see normalizeExistingTag()} only re-sorts an existing tag's bracket
 * alphabetically, which Rename from MediaInfo uses so a later Sonarr or Radarr rename does
 * not reshuffle the tokens.
 */
class VersionTagEditor
{
    private const string QUALITY_SOURCE = '/\b(SDTV|WEB-?(?:DL|Rip)|WEBDL|Blu-?ray|HDTV|Remux|DVD(?:-R)?|Raw-HD|2160p|1080p|720p|480p|576p)\b/i';

    private const string DOTTED_QUALITY = '/\.(2160p|1080p|720p|480p|576p|WEB-?DL|WEBRip|WEBDL|Blu-?Ray|HDTV|Remux)\b/i';

    private const string CODEC_TOKEN = '/^(x26[45]|h\.?26[45]|hevc|avc|av1|10bit|8bit|hdr10\+?|hdr|dv|sdr|atmos|dts(?:-hd)?(?:\s*ma)?|truehd|aac|opus|flac|ac3|eac3|ddp|e-?ac-?3|\d+\.\d+)$/i';

    private const string RELEASE_GROUP = '/(\s?-)([A-Za-z][A-Za-z0-9]+)$/';

    private const string EPISODE = '/(?:^|[. _-])S\d{1,2}E\d{1,3}(?:[E._-]\d{1,3})?(?:[. _-]|$)/i';

    public function getNewVersionPath(string $realPath, VersionTagStyle $style): string
    {
        if (!$style->enabled || $style->prefix === '') {
            return $realPath;
        }

        $stem = pathinfo($realPath, PATHINFO_FILENAME);
        $match = $this->findTag($stem, $style);
        $newStem = $match !== null
            ? $this->bumpExisting($stem, $style, $match)
            : $this->insertNew($stem, $style);

        if ($newStem === $stem) {
            return $realPath;
        }

        return $this->rebuildPath($realPath, $newStem);
    }

    /**
     * Re-sort an existing tag's bracket alphabetically without bumping. This runs even
     * when the feature is off, so a metadata rename does not leave a known tag in an order
     * Sonarr would reshuffle.
     */
    public function normalizeExistingTag(string $realPath, VersionTagStyle $style): string
    {
        if ($style->prefix === '') {
            return $realPath;
        }

        $stem = pathinfo($realPath, PATHINFO_FILENAME);
        $match = $this->findTag($stem, $style);
        if ($match === null) {
            return $realPath;
        }

        $token = $style->token($match['n']);
        $newStem = $this->hoistInBracket($stem, $match['offset'], $token);
        if ($newStem === $stem && $match['token'] === $token) {
            return $realPath;
        }

        if ($newStem === $stem) {
            $newStem = $this->replaceAt($stem, $match['offset'], $match['token'], $token);
        }

        return $this->rebuildPath($realPath, $newStem);
    }

    /**
     * @return array{token: string, n: int, offset: int}|null
     */
    private function findTag(string $stem, VersionTagStyle $style): ?array
    {
        if (preg_match($style->tagPattern(), $stem, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return [
            'token'  => $m[0][0],
            'n'      => (int) $m[1][0],
            'offset' => $m[0][1],
        ];
    }

    /**
     * @param array{token: string, n: int, offset: int} $match
     */
    private function bumpExisting(string $stem, VersionTagStyle $style, array $match): string
    {
        $newToken = $style->token($match['n'] + 1);
        $hoisted = $this->hoistInBracket($stem, $match['offset'], $newToken);
        if ($hoisted !== $stem) {
            return $hoisted;
        }

        return $this->replaceAt($stem, $match['offset'], $match['token'], $newToken);
    }

    private function insertNew(string $stem, VersionTagStyle $style): string
    {
        $placement = $style->placement === VersionTagPlacement::Automatic
            ? VersionTagPlacement::fromLayout($this->layoutFor($stem, $style))
            : $style->placement;

        return match ($placement) {
            VersionTagPlacement::Automatic,
            VersionTagPlacement::CustomFormats      => $this->insertCustomFormats($stem, $style),
            VersionTagPlacement::BeforeQuality      => $this->insertBeforeQuality($stem, $style),
            VersionTagPlacement::AfterQuality       => $this->insertAfterQuality($stem, $style),
            VersionTagPlacement::BeforeReleaseGroup => $this->insertBeforeReleaseGroup($stem, $style),
            VersionTagPlacement::End                => $this->appendStandalone($stem, $style),
        };
    }

    private function insertCustomFormats(string $stem, VersionTagStyle $style): string
    {
        $layout = $this->layoutFor($stem, $style);
        $slot = $this->customFormatsSlot($layout);
        if ($slot === null) {
            return $this->insertBeforeQuality($stem, $style);
        }

        $quality = $this->findQualityRange($stem);
        if ($quality === null) {
            return $this->insertAtFirstBracket($stem, $style);
        }

        if ($slot === 'before_quality') {
            $adjacent = $this->bracketImmediatelyBefore($stem, $quality['start']);
            if ($adjacent !== null && $this->isMergeableCustomFormatsBracket($adjacent['content'])) {
                return $this->mergeTokenIntoBracket($stem, $adjacent, $style->token(1));
            }

            return $this->insertStandaloneAt($stem, $quality['start'], $style);
        }

        $adjacent = $this->bracketImmediatelyAfter($stem, $quality['end']);
        if ($adjacent !== null && $this->isMergeableCustomFormatsBracket($adjacent['content'])) {
            return $this->mergeTokenIntoBracket($stem, $adjacent, $style->token(1));
        }

        return $this->insertStandaloneAt($stem, $quality['end'], $style);
    }

    private function insertBeforeQuality(string $stem, VersionTagStyle $style): string
    {
        $quality = $this->findQualityRange($stem);
        if ($quality !== null) {
            return $this->insertStandaloneAt($stem, $quality['start'], $style);
        }

        return $this->insertAtFirstBracket($stem, $style);
    }

    private function insertAfterQuality(string $stem, VersionTagStyle $style): string
    {
        $quality = $this->findQualityRange($stem);
        if ($quality !== null) {
            return $this->insertStandaloneAt($stem, $quality['end'], $style);
        }

        return $this->insertAtFirstBracket($stem, $style);
    }

    private function insertBeforeReleaseGroup(string $stem, VersionTagStyle $style): string
    {
        if (preg_match(self::RELEASE_GROUP, $stem, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return $this->appendStandalone($stem, $style);
        }

        return $this->insertStandaloneAt($stem, $m[1][1], $style);
    }

    private function insertAtFirstBracket(string $stem, VersionTagStyle $style): string
    {
        $brackets = $this->extractBracketRanges($stem);
        if ($brackets === []) {
            return $stem;
        }

        return $this->insertStandaloneAt($stem, $brackets[0]['start'], $style);
    }

    private function appendStandalone(string $stem, VersionTagStyle $style): string
    {
        return $this->insertStandaloneAt($stem, strlen($stem), $style);
    }

    private function insertStandaloneAt(string $stem, int $offset, VersionTagStyle $style): string
    {
        $wrap = $this->resolvedWrap($stem, $style);
        $stamp = $style->token(1);
        [$left, $right] = $wrap->sides();
        $before = substr($stem, 0, $offset);
        $after = substr($stem, $offset);

        // Joiner-style wraps, dot or space, do not dangle at the ends or against a release
        // group.
        if ($before === '' && ($left === '.' || $left === ' ')) {
            $left = '';
        }
        if (($right === '.' || $right === ' ') && ($after === '' || $after[0] === '-')) {
            $right = '';
        }

        if ($left !== '' && $before !== '' && str_ends_with($before, $left)) {
            $before = substr($before, 0, -strlen($left));
        }
        if ($right !== '' && $after !== '' && str_starts_with($after, $right)) {
            $after = substr($after, strlen($right));
        }

        // `.CMv1.` attaches on dots; a leftover space would produce " (2009) .CMv1[".
        if ($left === '.') {
            $before = rtrim($before, ' ');
        }
        if ($right === '.') {
            $after = ltrim($after, ' ');
        }

        $piece = $left . $stamp . $right;

        if (($left === '[' || $left === '(') && $before !== '' && !$this->endsWithSeparator($before)) {
            $before .= $this->preferredSeparator($before, $after);
        }
        if (($right === ']' || $right === ')') && $after !== '' && !$this->startsWithSeparator($after)) {
            $after = $this->preferredSeparator($before, $after) . $after;
        }

        return $before . $piece . $after;
    }

    /**
     * Scene and torrent names are dot-separated, and TRaSH names are space-separated. The
     * joiner comes from whichever the neighborhood already uses more of.
     */
    private function preferredSeparator(string $before, string $after): string
    {
        $window = substr($before, -24) . substr($after, 0, 24);
        $dots = substr_count($window, '.');
        $spaces = substr_count($window, ' ');

        return $dots > $spaces ? '.' : ' ';
    }

    private function endsWithSeparator(string $value): bool
    {
        $last = $value[strlen($value) - 1];

        return $last === ' ' || $last === '.' || $last === '[' || $last === ']';
    }

    private function startsWithSeparator(string $value): bool
    {
        $first = $value[0];

        return $first === ' ' || $first === '.' || $first === '[' || $first === ']' || $first === '-';
    }

    private function resolvedWrap(string $stem, VersionTagStyle $style): VersionTagWrap
    {
        if ($style->wrap !== VersionTagWrap::Automatic) {
            return $style->wrap;
        }

        return VersionTagWrap::fromLayout($this->layoutFor($stem, $style));
    }

    private function layoutFor(string $stem, VersionTagStyle $style): string
    {
        return $style->fileLayout ?? (preg_match(self::EPISODE, $stem) === 1 ? $style->episodeLayout : $style->movieLayout);
    }

    /**
     * Where the layout puts Custom Formats relative to Quality, or null when the layout
     * has no Custom Formats token, in which case the caller falls back to quality.
     */
    private function customFormatsSlot(string $layout): ?string
    {
        if ($layout === '') {
            return null;
        }

        $cfPos = stripos($layout, 'Custom Formats');
        if ($cfPos === false) {
            return null;
        }

        $qPos = stripos($layout, 'Quality');
        if ($qPos === false) {
            return 'before_quality';
        }

        return $cfPos < $qPos ? 'before_quality' : 'after_quality';
    }

    /**
     * @return array{start: int, end: int, content: string}|null
     */
    private function findQualityRange(string $stem): ?array
    {
        foreach ($this->extractBracketRanges($stem) as $bracket) {
            if (preg_match(self::QUALITY_SOURCE, $bracket['content']) === 1) {
                return $bracket;
            }
        }

        if (preg_match(self::DOTTED_QUALITY, $stem, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return [
            'start'   => $m[0][1],
            'end'     => $m[0][1] + strlen($m[0][0]),
            'content' => $m[0][0],
        ];
    }

    /**
     * @return array{start: int, end: int, content: string}|null
     */
    private function bracketImmediatelyBefore(string $stem, int $at): ?array
    {
        $candidate = null;
        foreach ($this->extractBracketRanges($stem) as $bracket) {
            if ($bracket['end'] > $at) {
                break;
            }
            $candidate = $bracket;
        }
        if ($candidate === null) {
            return null;
        }

        $between = substr($stem, $candidate['end'], $at - $candidate['end']);
        return trim($between) === '' ? $candidate : null;
    }

    /**
     * @return array{start: int, end: int, content: string}|null
     */
    private function bracketImmediatelyAfter(string $stem, int $at): ?array
    {
        foreach ($this->extractBracketRanges($stem) as $bracket) {
            if ($bracket['start'] < $at) {
                continue;
            }
            $between = substr($stem, $at, $bracket['start'] - $at);
            return trim($between) === '' ? $bracket : null;
        }

        return null;
    }

    private function isMergeableCustomFormatsBracket(string $content): bool
    {
        if (preg_match(self::QUALITY_SOURCE, $content) === 1) {
            return false;
        }

        $tokens = preg_split('/\s+/', trim($content));
        if (!is_array($tokens) || $tokens === [] || $tokens === ['']) {
            return false;
        }

        foreach ($tokens as $token) {
            if (preg_match(self::CODEC_TOKEN, $token) !== 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{start: int, end: int, content: string} $bracket
     */
    private function mergeTokenIntoBracket(string $stem, array $bracket, string $stamp): string
    {
        $tokens = preg_split('/\s+/', trim($bracket['content'])) ?: [];
        $prefix = preg_replace('/v\d+$/i', '', $stamp) ?? $stamp;
        $skip = '/^' . preg_quote($prefix, '/') . 'v\d+$/i';
        $kept = [];
        foreach ($tokens as $existing) {
            if ($existing === '' || preg_match($skip, $existing) === 1) {
                continue;
            }
            $kept[] = $existing;
        }
        $kept[] = $stamp;
        usort($kept, static fn(string $a, string $b): int => strcasecmp($a, $b));
        $newContent = implode(' ', $kept);

        return substr($stem, 0, $bracket['start'])
            . '[' . $newContent . ']'
            . substr($stem, $bracket['end']);
    }

    private function hoistInBracket(string $stem, int $offset, string $stamp): string
    {
        foreach ($this->extractBracketRanges($stem) as $bracket) {
            if ($offset < $bracket['start'] || $offset >= $bracket['end']) {
                continue;
            }

            return $this->mergeTokenIntoBracket($stem, $bracket, $stamp);
        }

        return $stem;
    }

    private function replaceAt(string $stem, int $offset, string $from, string $to): string
    {
        return substr($stem, 0, $offset) . $to . substr($stem, $offset + strlen($from));
    }

    /** @return list<array{start: int, end: int, content: string}> */
    private function extractBracketRanges(string $text): array
    {
        preg_match_all('/\[([^\]]*)]/', $text, $matches, PREG_OFFSET_CAPTURE);
        if ($matches[0] === []) {
            return [];
        }

        $result = [];
        foreach ($matches[0] as $i => $fullMatch) {
            $result[] = [
                'start'   => $fullMatch[1],
                'end'     => $fullMatch[1] + strlen($fullMatch[0]),
                'content' => trim($matches[1][$i][0]),
            ];
        }

        return $result;
    }

    private function rebuildPath(string $realPath, string $newStem): string
    {
        $dir = dirname($realPath);
        $ext = pathinfo($realPath, PATHINFO_EXTENSION);
        $base = ($dir === '.' || $dir === '') ? $newStem : $dir . '/' . $newStem;

        return $ext === '' ? $base : $base . '.' . $ext;
    }
}
