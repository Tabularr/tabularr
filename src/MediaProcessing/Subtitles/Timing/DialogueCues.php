<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;

/**
 * The spoken lines of a subtitle as the timing comparison and Edit Tracks' dialogue check read
 * them: each cue's start and end with a key of its text, which two subtitles in one language
 * share for the same line.
 *
 * The key is the SHA-256 of the cue's text lowercased with every run of white space, a zero
 * width space among it, read as one space. A cue that describes a sound on every line or holds a
 * music note is left out, because a subtitle for the hearing impaired has them where nobody
 * talks and another subtitle of the same video does not, and so is a cue with no word in it,
 * such as an ellipsis. Every count of a subtitle's lines reads them: the timing comparison, the
 * check against the speech, May be forced, and Lines missing. Edit Tracks keeps these keys for every track it extracted, which
 * is why a comparison can pair a subtitle file with a track without reading the track again.
 */
final class DialogueCues
{
    /** The key of a cue's spoken text, or empty when the cue is no spoken line. */
    public static function textKey(Cue $cue): string
    {
        if ($cue->soundDescription || $cue->lyrics) {
            return '';
        }
        $visible = self::visibleText($cue->text);

        return preg_match('/[\p{L}\p{N}]/u', $visible) === 1 ? hash('sha256', $visible) : '';
    }

    /** A cue's text as the key reads it, lowercased with its white space collapsed. */
    public static function visibleText(string $text): string
    {
        return trim((string) preg_replace('/[\s\x{200B}]+/u', ' ', mb_strtolower($text)));
    }

    /**
     * The spoken lines of a cue list, in the order they start.
     *
     * @return list<array{start: int, end: int, text: string}>
     */
    public static function of(CueList $cues): array
    {
        $lines = [];
        foreach ($cues->cues as $cue) {
            $key = self::textKey($cue);
            if ($key !== '') {
                $lines[] = ['start' => $cue->startMs, 'end' => $cue->endMs, 'text' => $key];
            }
        }
        usort($lines, static fn(array $a, array $b): int => [$a['start'], $a['end'], $a['text']] <=> [$b['start'], $b['end'], $b['text']]);

        return $lines;
    }
}
