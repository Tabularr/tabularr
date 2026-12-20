<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cues;

/**
 * One cue of a subtitle as a person left it in the Edit step: its start and end, its text as the
 * file writes it with each line on a line of its own, and the identity of the cue it came from,
 * or an empty string for a cue the person inserted. An ASS cue takes its style and its other
 * fields from the cue it came from, and an inserted one from the cue before it.
 */
final readonly class EditedCue
{
    public function __construct(
        public int $startMs,
        public int $endMs,
        public string $text,
        public string $from = '',
    ) {}

    /**
     * Whether the cue shows any text. A cue of spaces alone has none, and the Edit step warns of it by
     * the same rule, which is the one the browser's `trim()` follows.
     */
    public function hasText(): bool
    {
        return !self::isBlank($this->text);
    }

    /** Whether a cue's text shows nothing, because it is empty or holds only spaces. */
    public static function isBlank(string $text): bool
    {
        return mb_trim($text, JoinedCueText::SPACES) === '';
    }

    /** @return array{start: int, end: int, text: string, from: string} the cue as a plan writes it */
    public function toArray(): array
    {
        return ['start' => $this->startMs, 'end' => $this->endMs, 'text' => $this->text, 'from' => $this->from];
    }
}
