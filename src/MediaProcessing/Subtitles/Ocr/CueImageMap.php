<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * What a page needs to know of every image of a track before it asks for one: when each cue shows, how
 * large its image is, where its lines of text stand, and which bytes of the track it is drawn from.
 *
 * It is written once, beside the copy of the track, because every cue has to be read for it, and a request
 * for the images of a few cues then reads those cues alone.
 *
 * @phpstan-import-type CueLine from CueLines
 * @phpstan-type MappedCue array{start: int, end: int, width: int, height: int, from: int, to: int, own: bool, lines: list<CueLine>}
 */
final readonly class CueImageMap
{
    /** The version of what the map holds. A map of another version is made again from the copy of the track. */
    private const int VERSION = 1;

    /** A picture whose only line is this many usual lines high holds a drawing or a sign rather than text. */
    private const float NO_TEXT = 2.6;

    /** About how many cues tell the height of the usual line of a track. */
    private const int SAMPLE = 200;

    /**
     * @param string $file The name of the copy of the track, whose ending says how it is read.
     * @param int $letter How high a capital letter of the usual line stands, in pixels of the track.
     * @param int $header How many bytes at the start of the copy a part of it needs before it.
     * @param list<MappedCue> $cues
     */
    public function __construct(
        public string $file,
        public int $letter,
        public int $header,
        public array $cues,
    ) {}

    /**
     * The map of a track's cues, each with its look, as {@see CuePictures::looks()} has them read, or with its colors.
     *
     * @param list<PictureCue> $cues
     */
    public static function of(string $file, array $cues, int $header = 0): self
    {
        $looks = array_map(static fn(PictureCue $cue): CueLook => $cue->look ?? CueLook::of($cue), $cues);
        $heights = [];
        $every = max(1, intdiv(count($cues), self::SAMPLE));
        foreach ($looks as $index => $look) {
            foreach ($index % $every === 0 ? CueLines::runs($look->rows()) : [] as [$from, $to]) {
                $heights[] = $to - $from;
            }
        }
        $usual = CueLines::usualHeight($heights);
        $mapped = [];
        $letters = [];
        foreach ($cues as $index => $cue) {
            $rows = $looks[$index]->rows();
            $runs = CueLines::runs($rows);
            $isDrawing = count($runs) === 1 && $runs[0][1] - $runs[0][0] > self::NO_TEXT * $usual;
            $lines = !$looks[$index]->hasInk() || $isDrawing ? [] : CueLines::of($rows, $runs, $usual);
            foreach ($lines as $line) {
                $letters[] = $line['base'] - $line['top'];
            }
            $mapped[] = [
                'start' => $cue->startMs,
                'end' => $cue->endMs,
                'width' => $cue->width,
                'height' => $cue->height,
                'from' => $cue->from,
                'to' => $cue->to,
                'own' => $lines === [],
                'lines' => $lines,
            ];
        }
        sort($letters);

        return new self($file, $letters === [] ? 0 : $letters[intdiv(count($letters), 2)], $header, $mapped);
    }

    /** The key {@see OcrReading::trackKeyOf()} names the track by, once it was read in this language. */
    public function trackKey(string $language): string
    {
        return OcrReading::trackKeyOfPictures(array_map(static fn(array $cue): array => [$cue['start'], $cue['width'], $cue['height']], $this->cues), $language);
    }

    public function toJson(): ?string
    {
        return Json::encodeValue([
            'version' => self::VERSION,
            'file' => $this->file,
            'letter' => $this->letter,
            'header' => $this->header,
            'cues' => array_map(static fn(array $cue): array => [
                $cue['start'], $cue['end'], $cue['width'], $cue['height'], $cue['from'], $cue['to'],
                array_map(static fn(array $line): array => array_values($line), $cue['lines']),
            ], $this->cues),
        ]);
    }

    /** The map {@see toJson()} wrote, or null for one of another version or one that cannot be read. */
    public static function fromJson(string $json): ?self
    {
        $data = Json::decodeValue($json, $problem);
        if (!is_array($data) || ($data['version'] ?? null) !== self::VERSION || !is_array($data['cues'] ?? null)) {
            return null;
        }
        $cues = [];
        foreach ($data['cues'] as $cue) {
            if (!is_array($cue) || !is_array($cue[6] ?? null)) {
                return null;
            }
            $lines = [];
            foreach ($cue[6] as $line) {
                if (is_array($line) && count($line) === 5) {
                    $lines[] = ['top' => Cast::toInt($line[0]), 'bottom' => Cast::toInt($line[1]), 'left' => Cast::toInt($line[2]), 'right' => Cast::toInt($line[3]), 'base' => Cast::toInt($line[4])];
                }
            }
            $cues[] = [
                'start' => Cast::toInt($cue[0]), 'end' => Cast::toInt($cue[1]), 'width' => Cast::toInt($cue[2]), 'height' => Cast::toInt($cue[3]),
                'from' => Cast::toInt($cue[4]), 'to' => Cast::toInt($cue[5]), 'own' => $lines === [], 'lines' => $lines,
            ];
        }

        return new self(Cast::toString($data['file'] ?? ''), Cast::toInt($data['letter'] ?? 0), Cast::toInt($data['header'] ?? 0), $cues);
    }
}
