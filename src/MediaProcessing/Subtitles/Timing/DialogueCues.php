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
 * width space among it, read as one space. A cue that describes a sound or holds lyrics is
 * left out, because one subtitle has them where another of the same video does not, and so is
 * a cue with no visible text. Edit Tracks keeps these keys for every track it extracted, which
 * is why a comparison can pair a subtitle file with a track without reading the track again.
 */
final class DialogueCues
{
    /** The music notes a cue of only notes is written with. */
    private const array NOTES = ['♩', '♪', '♫', '♬'];

    /** The most notes a cue of only notes is recognized by, which covers every such cue in the corpus. */
    private const int MOST_NOTES = 3;

    /** @var array<string, true>|null the keys of every text of only music notes, made once */
    private static ?array $noteKeys = null;

    /**
     * Whether a line's key is that of a cue of only music notes, such as `♪` or `♪ ♪`, which a
     * subtitle for the hearing impaired shows through a song or a scene with no words. The key is
     * a hash, so it is compared with the keys of every text of one to {@see MOST_NOTES} notes, with
     * or without a space between them. Such a cue counts as a spoken line everywhere else, and only
     * the stretches of missing lines leave it out of the subtitle they count against.
     */
    public static function isLoneNotes(string $key): bool
    {
        if (self::$noteKeys === null) {
            $texts = [''];
            $keys = [];
            for ($count = 1; $count <= self::MOST_NOTES; $count++) {
                $longer = [];
                foreach ($texts as $text) {
                    foreach (self::NOTES as $note) {
                        foreach ($text === '' ? [''] : ['', ' '] as $gap) {
                            $longer[] = $text . $gap . $note;
                        }
                    }
                }
                foreach ($longer as $text) {
                    $keys[hash('sha256', $text)] = true;
                }
                $texts = $longer;
            }
            self::$noteKeys = $keys;
        }

        return isset(self::$noteKeys[$key]);
    }

    /** The key of a cue's spoken text, or empty when the cue is no spoken line. */
    public static function textKey(Cue $cue): string
    {
        if ($cue->soundDescription || $cue->lyrics) {
            return '';
        }
        $visible = self::visibleText($cue->text);

        return $visible === '' ? '' : hash('sha256', $visible);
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
