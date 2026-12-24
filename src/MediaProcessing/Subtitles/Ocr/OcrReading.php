<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * What Tesseract read of one image-based subtitle track: for each cue its times, the text as Tesseract
 * read it, the text with Tabularr's repairs, and its words with their confidence and place.
 *
 * A cue Tesseract read no text in is part of it, because the reading is that of the track, while the
 * subtitle a task writes of the track leaves such a cue out.
 *
 * @phpstan-import-type OcrWord from TesseractCue
 * @phpstan-type ReadCue array{start: int, end: int, read: string, repaired: string, words: list<OcrWord>}
 */
final readonly class OcrReading
{
    /** How many starts stand for a reading where a subtitle looks for its own among all that are kept. */
    private const int STARTS_KEPT = 12;

    /** The share of a subtitle's cues that have to start with a cue of its reading, and of those that have to hold its words. */
    private const float SAME_STARTS = 0.6;
    private const float SAME_WORDS = 0.5;

    /**
     * @param string $trackKey Names the track by its pictures, as {@see trackKeyOf()} makes it.
     * @param string $language Tesseract's code of the model the track was read with, such as `eng`.
     * @param list<ReadCue> $cues
     */
    public function __construct(
        public string $trackKey,
        public string $language,
        public array $cues,
    ) {}

    /**
     * What names a track wherever its video is and whatever it is called: when each of its pictures starts
     * and how large it is, with the language it was read in. Two tracks of one disc start their cues at the
     * same times in two languages, but the pictures of their texts differ in size.
     *
     * @param list<PictureCue> $cues
     */
    public static function trackKeyOf(array $cues, string $language): string
    {
        return self::trackKeyOfPictures(array_map(static fn(PictureCue $cue): array => [$cue->startMs, $cue->width, $cue->height], $cues), $language);
    }

    /**
     * What {@see trackKeyOf()} gives, from the start, the width, and the height of each picture.
     *
     * @param list<array{0: int, 1: int, 2: int}> $pictures
     */
    public static function trackKeyOfPictures(array $pictures, string $language): string
    {
        return sha1($language . "\n" . implode(';', array_map(static fn(array $picture): string => $picture[0] . ':' . $picture[1] . 'x' . $picture[2], $pictures)));
    }

    /**
     * The starts that stand for a list of cues: the ones whose hash is smallest. Two lists that share most
     * of their cues share most of these too, whichever cues a person took out or put in, so a subtitle
     * finds its reading by a few numbers of an index rather than by comparing itself with every reading.
     *
     * @param list<int> $starts
     * @return list<int>
     */
    public static function keptStarts(array $starts): array
    {
        $byHash = [];
        foreach (array_unique($starts) as $start) {
            $byHash[$start] = crc32((string) $start);
        }
        asort($byHash);

        return array_slice(array_keys($byHash), 0, self::STARTS_KEPT);
    }

    /**
     * How well the cues of a subtitle are those of this reading, from 0 for a subtitle that did not come
     * from the track to 1 for the text exactly as it was read. A subtitle has to start most of its cues with
     * a cue of the reading, and most of those have to hold its words, because the tracks of two languages
     * on one disc start their cues at the same times.
     *
     * @param list<array{start: int, text: string}> $cues
     */
    public function likeness(array $cues): float
    {
        $byStart = [];
        foreach ($this->cues as $cue) {
            if (trim($cue['repaired']) !== '') {
                $byStart[$cue['start']] = $cue['repaired'];
            }
        }
        $same = 0;
        $words = 0.0;
        foreach ($cues as $cue) {
            if (isset($byStart[$cue['start']])) {
                $same++;
                $words += self::sharedWords($cue['text'], $byStart[$cue['start']]);
            }
        }
        if ($same === 0 || $same < self::SAME_STARTS * count($cues) || $words < self::SAME_WORDS * $same) {
            return 0.0;
        }

        return ($same / count($cues)) * ($words / $same);
    }

    /** The share of the words of the longer of two texts that the other holds too, whatever their case and marks. */
    private static function sharedWords(string $one, string $other): float
    {
        if ($one === $other) {
            return 1.0;
        }
        [$left, $right] = array_map(static function (string $text): array {
            preg_match_all('/[\p{L}\p{M}\p{N}]+/u', mb_strtolower((string) preg_replace('/<[^>]*>|\{[^}]*\}/', '', $text)), $found);

            return array_count_values($found[0]);
        }, [$one, $other]);
        $longer = max(array_sum($left), array_sum($right));
        if ($longer === 0) {
            return 0.0;
        }
        $shared = 0;
        foreach ($left as $word => $count) {
            $shared += min($count, $right[$word] ?? 0);
        }

        return $shared / $longer;
    }

    /** The cues as they are stored, compressed, or null when they cannot be written as JSON. */
    public function packed(): ?string
    {
        $rows = array_map(static fn(array $cue): array => [$cue['start'], $cue['end'], $cue['read'], $cue['repaired'] === $cue['read'] ? null : $cue['repaired'], $cue['words']], $this->cues);
        $json = Json::encodeStored($rows);
        $packed = $json === null ? false : gzcompress($json, 6);

        return $packed === false ? null : $packed;
    }

    /** The reading {@see packed()} stored, or null for bytes it did not write. */
    public static function fromPacked(string $trackKey, string $language, string $packed): ?self
    {
        $json = @gzuncompress($packed);
        $rows = $json === false ? null : Json::decodeStored($json, $problem);
        if (!is_array($rows)) {
            return null;
        }
        $cues = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                return null;
            }
            $words = [];
            foreach (is_array($row[4] ?? null) ? $row[4] : [] as $word) {
                if (is_array($word) && count($word) === 7) {
                    $words[] = [Cast::toString($word[0]), Cast::toInt($word[1]), Cast::toInt($word[2]), Cast::toInt($word[3]), Cast::toInt($word[4]), Cast::toInt($word[5]), Cast::toInt($word[6])];
                }
            }
            $read = Cast::toString($row[2] ?? '');
            $cues[] = [
                'start' => Cast::toInt($row[0] ?? 0),
                'end' => Cast::toInt($row[1] ?? 0),
                'read' => $read,
                'repaired' => ($row[3] ?? null) === null ? $read : Cast::toString($row[3]),
                'words' => $words,
            ];
        }

        return new self($trackKey, $language, $cues);
    }
}
