<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\CueTime;

/**
 * A WebVTT file that Fix Subtitle Files fixes as its cues alone and writes back as WebVTT.
 *
 * The fixer reads and writes SRT cues, and its cue pattern would take a WebVTT cue identifier or a
 * NOTE block for text of the cue before it. So {@see cuesAsSrt()} hands it the cues alone, and
 * {@see withCues()} writes the fixed cues back with what the file held beyond them: its header and
 * the lines below it, its STYLE, REGION, and NOTE blocks, and the identifier and the settings of
 * each cue the fix kept. A STYLE, REGION, or NOTE block above the first cue stays above it, and a
 * NOTE between two cues stays before the cue that followed it, found by that cue's start time,
 * because the fix can merge, split, and move cues. A fixed cue takes the settings of the cue it
 * overlaps most, and the identifier of a cue only when it kept that cue's start and end times,
 * because an identifier names one cue and two cues of a split cannot share it.
 */
final readonly class WebVttWriteBack
{
    /** The line that opens a WebVTT file, with what may follow it on the same line. */
    private const string HEADER = '/\AWEBVTT(?:[ \t]|\n|\z)/';

    /** A block that is no cue: a comment, a style sheet, or a region. */
    private const string NOT_A_CUE = '/\A(?:NOTE|STYLE|REGION)(?:[ \t\n]|\z)/';

    /** A character reference, which WebVTT text writes for an ampersand and the signs of a tag. */
    private const string REFERENCE = '&(?:[A-Za-z][A-Za-z0-9]*|#[0-9]+|#[xX][0-9A-Fa-f]+);';

    /** A tag WebVTT text holds, such as <i>, </b>, <c.yellow>, <v Joe>, or a time inside a cue. */
    private const string TAG = '<\/?(?:[A-Za-z][^<>\n]*|\d[\d:.]*)>';

    /**
     * @param string $header The header block, from WEBVTT to the first blank line.
     * @param list<array{before: ?int, text: string}> $blocks The STYLE, REGION, and NOTE blocks and
     *        any other block that is no cue, each with the start time of the cue that followed it,
     *        or 0 for a block above the first cue and null for one below the last.
     * @param list<array{id: string, startMs: int, endMs: int, settings: string, text: string}> $cues
     */
    private function __construct(
        private string $header,
        private array $blocks,
        private array $cues,
    ) {}

    /**
     * The file read as WebVTT, or null when its text does not open with WEBVTT. A file named
     * `.vtt` is read as WebVTT whether its text opens with WEBVTT or not, and gets the header it
     * lacks, because a player reads no WebVTT file without it.
     */
    public static function of(string $utf8, bool $namedVtt = false): ?self
    {
        $text = str_replace(["\r\n", "\r"], "\n", preg_replace('/\A\xEF\xBB\xBF/', '', $utf8) ?? $utf8);
        if (preg_match(self::HEADER, $text) !== 1) {
            if (!$namedVtt) {
                return null;
            }
            $text = "WEBVTT\n\n" . $text;
        }
        $parts = preg_split('/\n[ \t]*\n/', trim($text, "\n")) ?: [];
        $header = (string) array_shift($parts);
        $pending = [];
        $blocks = [];
        $cues = [];
        foreach ($parts as $part) {
            $part = trim($part, "\n");
            if ($part === '') {
                continue;
            }
            $cue = preg_match(self::NOT_A_CUE, $part) === 1 ? null : self::cueOf($part);
            if ($cue === null) {
                $pending[] = $part;
                continue;
            }
            foreach ($pending as $block) {
                $blocks[] = ['before' => $cues === [] ? 0 : $cue['startMs'], 'text' => $block];
            }
            $pending = [];
            $cues[] = $cue;
        }
        foreach ($pending as $block) {
            $blocks[] = ['before' => $cues === [] ? 0 : null, 'text' => $block];
        }

        return new self($header, $blocks, $cues);
    }

    /** The cues as SRT text, numbered from 1, which the fixer reads. */
    public function cuesAsSrt(): string
    {
        $out = [];
        foreach ($this->cues as $index => $cue) {
            $out[] = ($index + 1) . "\n" . self::srtTime($cue['startMs']) . ' --> ' . self::srtTime($cue['endMs']) . "\n" . self::unescaped($cue['text']);
        }

        return $out === [] ? '' : implode("\n\n", $out) . "\n";
    }

    /** The file written again as WebVTT around the fixed SRT cues, with line feeds. */
    public function withCues(string $fixedSrt): string
    {
        $matched = preg_match_all(SrtFile::CUE_PATTERN, $fixedSrt, $found, PREG_SET_ORDER);
        $out = [$this->header];
        $blocks = $this->blocks;
        $usedIds = [];
        foreach ($matched === false ? [] : $found as $match) {
            $startMs = CueTime::toMs($match[1]);
            $endMs = CueTime::toMs($match[2]);
            foreach ($blocks as $key => $block) {
                if ($block['before'] !== null && ($block['before'] === 0 || $block['before'] <= $startMs)) {
                    $out[] = $block['text'];
                    unset($blocks[$key]);
                }
            }
            $source = $this->sourceOf($startMs, $endMs);
            $id = '';
            if ($source !== null && $source['startMs'] === $startMs && $source['endMs'] === $endMs && $source['id'] !== '' && !isset($usedIds[$source['id']])) {
                $id = $source['id'];
                $usedIds[$id] = true;
            }
            $settings = $source === null || $source['settings'] === '' ? '' : ' ' . $source['settings'];
            $out[] = ($id === '' ? '' : $id . "\n") . self::vttTime($startMs) . ' --> ' . self::vttTime($endMs) . $settings . "\n" . self::escaped(trim($match[3]));
        }
        foreach ($blocks as $block) {
            $out[] = $block['text'];
        }

        return implode("\n\n", $out) . "\n";
    }

    /**
     * The cue of the file that a fixed cue came from: the one it overlaps most, or the one that
     * starts where it starts when it has no length.
     *
     * @return array{id: string, startMs: int, endMs: int, settings: string, text: string}|null
     */
    private function sourceOf(int $startMs, int $endMs): ?array
    {
        $best = null;
        $bestOverlap = 0;
        foreach ($this->cues as $cue) {
            if ($cue['startMs'] === $startMs && $cue['endMs'] === $endMs) {
                return $cue;
            }
            $overlap = min($endMs, $cue['endMs']) - max($startMs, $cue['startMs']);
            if ($overlap > $bestOverlap) {
                $best = $cue;
                $bestOverlap = $overlap;
            }
        }

        return $best;
    }

    /** @return array{id: string, startMs: int, endMs: int, settings: string, text: string}|null */
    private static function cueOf(string $block): ?array
    {
        $lines = explode("\n", $block);
        foreach ([0, 1] as $row) {
            if (!isset($lines[$row]) || preg_match('/\A[ \t]*' . CueTime::TIMES . '[ \t]*(.*)\z/', $lines[$row], $time) !== 1) {
                continue;
            }

            return [
                'id' => $row === 1 ? $lines[0] : '',
                'startMs' => CueTime::toMs($time[1]),
                'endMs' => CueTime::toMs($time[2]),
                'settings' => trim($time[3]),
                'text' => implode("\n", array_slice($lines, $row + 1)),
            ];
        }

        return null;
    }

    /** The text as the fixer reads it: the ampersand and the signs of a tag written as themselves. */
    private static function unescaped(string $text): string
    {
        return str_replace(['&lt;', '&gt;', '&nbsp;', '&lrm;', '&rlm;', '&amp;'], ['<', '>', "\u{00A0}", "\u{200E}", "\u{200F}", '&'], $text);
    }

    /** The text as WebVTT writes it: an ampersand and a sign that opens no tag as references. */
    private static function escaped(string $text): string
    {
        $text = preg_replace('/&(?!' . substr(self::REFERENCE, 1) . ')/', '&amp;', $text) ?? $text;
        $text = preg_replace('/<(?!' . substr(self::TAG, 1) . ')/', '&lt;', $text) ?? $text;

        return str_replace('-->', '--&gt;', $text);
    }

    private static function srtTime(int $ms): string
    {
        return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }

    private static function vttTime(int $ms): string
    {
        return sprintf('%02d:%02d:%02d.%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }
}
