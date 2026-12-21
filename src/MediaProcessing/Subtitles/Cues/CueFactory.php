<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cues;

use App\MediaProcessing\Subtitles\Fixing\CueAnalyzer;

/**
 * Builds a {@see Cue} from a cue's timing and its text as the source wrote it.
 *
 * It reads the tags a player hides as styling, the SRT tags `<i>`, `<b>`, `<u>`, `<s>`, and
 * `<font>` and the WebVTT tags of a class, a voice, a language, ruby text, or a time, and ASS
 * override blocks, such as `{\i1}`, and ASS line breaks. Any other text between angle
 * brackets, such as `5 < 6 and 7 > 3` or `<Applause>`, is text a player shows, so the cue keeps
 * it. The sound description and lyrics flags come from {@see CueAnalyzer}, so a cue reads the
 * same here as it does to SubFixer.
 */
final readonly class CueFactory
{
    /** An ASS override block, or a tag a player hides as styling, as the doc of the class lists them. */
    private const string TAG_PATTERN = '/(\{[^}]*}|<\/?(?:[ibus]|font|c|v|lang|ruby|rt)(?:[\s.][^<>]*)?>|<\d{2}(?::\d{2}){1,2}\.\d{3}>)/i';

    /** An ASS italic switch inside an override block, such as `\i1`, but not `\iclip`. */
    private const string ASS_ITALIC_PATTERN = '/\\\\i([01]?)(?![a-z0-9])/i';

    public function __construct(
        private CueAnalyzer $analyzer,
    ) {}

    public function create(int $index, int $startMs, int $endMs, string $markup): Cue
    {
        $normalized = str_replace(['\\N', '\\n', '\\h'], ["\n", "\n", ' '], str_replace("\r\n", "\n", $markup));
        [$text, $italic] = $this->readText($normalized);

        return new Cue(
            index: $index,
            startMs: $startMs,
            endMs: $endMs,
            // A cue without a tag holds its text once.
            text: $text === $markup ? $markup : $text,
            markup: $markup,
            italic: $italic,
            soundDescription: $text !== '' && ($this->analyzer->isSdh($text) || $this->analyzer->isParenthesis($text)),
            lyrics: $this->analyzer->isLyric($text),
        );
    }

    /**
     * The visible text, and whether every visible character of it is italic.
     *
     * @return array{0: string, 1: bool}
     */
    private function readText(string $markup): array
    {
        $parts = preg_split(self::TAG_PATTERN, $markup, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return [$this->tidy($markup), false];
        }

        $text = '';
        $italicOn = false;
        $visible = 0;
        $visibleItalic = 0;
        foreach ($parts as $position => $part) {
            // PREG_SPLIT_DELIM_CAPTURE puts every captured tag at an odd position.
            if ($position % 2 === 1) {
                $italicOn = $this->italicAfter($part, $italicOn);
                continue;
            }

            $text .= $part;
            $count = strlen((string) preg_replace('/\s+/u', '', $part));
            $visible += $count;
            if ($italicOn) {
                $visibleItalic += $count;
            }
        }

        return [$this->tidy($text), $visible > 0 && $visibleItalic === $visible];
    }

    /** The italic state after one tag, which keeps the current state for any other tag. */
    private function italicAfter(string $tag, bool $current): bool
    {
        if ($tag[0] === '<') {
            $name = strtolower(trim($tag, '<> '));
            if ($name === 'i') {
                return true;
            }

            return $name === '/i' ? false : $current;
        }

        if (preg_match_all(self::ASS_ITALIC_PATTERN, $tag, $matches) === 0) {
            return $current;
        }

        return end($matches[1]) === '1';
    }

    /** One trimmed row per line, with blank leading and trailing rows dropped. */
    private function tidy(string $text): string
    {
        $rows = array_map(trim(...), explode("\n", $text));

        return trim(implode("\n", $rows), "\n");
    }
}
