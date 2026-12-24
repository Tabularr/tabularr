<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Tools\Provisioning\OcrModel;
use App\Tools\Provisioning\OcrModels;

/**
 * Turns an image-based subtitle into text: {@see PgsReader} draws each cue of a Blu-ray's PGS file,
 * {@see VobSubReader} each cue of a DVD's `.idx` and `.sub` files, and {@see DvbSubReader} each cue
 * of a television recording's DVB track copied into a transport stream, {@see TesseractReader}
 * reads it with a language model Tabularr downloaded, and {@see OcrRepairs} repairs what Tesseract
 * misreads. The task that converts a track writes the cues as SRT, and the task that sets the
 * language of an undetermined track reads a sample of its cues with every installed model at once.
 *
 * Every whole track it reads is kept in {@see OcrReadingStore}, with the text before and after the repairs
 * and how sure Tesseract was of each word, for the person who checks the text. A reading that could not be
 * kept is logged and costs the task nothing.
 *
 * The class is not final so a test of a task that reads pictures can answer a reading without
 * Tesseract. Nothing in `src/` extends it.
 */
class PictureSubtitleOcr
{
    public function __construct(
        private readonly PgsReader $pgsReader,
        private readonly VobSubReader $vobSubReader,
        private readonly DvbSubReader $dvbSubReader,
        private readonly TesseractReader $tesseract,
        private readonly ResultHandler $resultHandler,
        private readonly OcrReadingStore $readings,
    ) {}

    /**
     * The cues of a PGS file, of a VobSub `.idx` file and the `.sub` file beside it, or of a DVB
     * track's `.ts` file, each with the text Tesseract read and the repairs made, and the number of
     * cues it read no text in, which are left out.
     *
     * @param null|callable(int, int): void $onRead Cues read so far, and the cues of the file.
     * @param null|string $video The video the track was copied out of, which a refusal of the room
     *     for the pictures names, or the file itself when null.
     * @return Result<array{cues: list<array{0: int, 1: int, 2: string}>, unread: int}>
     */
    public function read(string $path, OcrModel $model, ?callable $onRead = null, ?string $video = null): Result
    {
        $cues = $this->cues($path);
        if ($cues instanceof Result) {
            return $cues;
        }
        $total = count($cues);
        $read = $this->tesseract->readCues($cues, $model->code, OcrModels::directory(), $video ?? $path, $onRead === null ? null : static function (int $done) use ($onRead, $total): void {
            $onRead($done, $total);
        })->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $texts = $read->getValue();
        $out = [];
        $kept = [];
        $unread = 0;
        foreach ($cues as $index => $cue) {
            $asRead = $texts[$index] ?? new TesseractCue('');
            $text = self::cueText($asRead->text, $cue, $model->code, self::isDvb($path));
            $kept[] = ['start' => $cue->startMs, 'end' => $cue->endMs, 'read' => $asRead->text, 'repaired' => $text, 'words' => $asRead->words];
            if (trim($text) === '') {
                $unread++;
                continue;
            }
            $out[] = [$cue->startMs, $cue->endMs, $text];
        }

        if ($out !== []) {
            $this->readings->save(new OcrReading(OcrReading::trackKeyOf($cues, $model->code), $model->code, $kept))->log($this->resultHandler, __METHOD__);
        }

        return Result::successWithArray(['cues' => $out, 'unread' => $unread], 'Read ' . count($out) . ' cues.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The text of a cue: what Tesseract read with the repairs made, or "..." for a cue whose picture
     * holds only three dots, which Tesseract reads as no text, as a broadcaster writes a pause alone.
     * Any other cue Tesseract read no text in has none, such as a blank page, a fade, or noise.
     */
    public static function cueText(string $read, PictureCue $cue, string $language, bool $dvb): string
    {
        $text = OcrRepairs::repair($read, $language, $dvb);

        return trim($text) === '' && self::holdsOnlyDots($cue) ? '...' : $text;
    }

    /**
     * The text of `$count` cues spread evenly over the file, read with every model given at once,
     * for a reader of the language. Tesseract reads each word with the model that reads it best,
     * so the text comes out in the language of the picture whichever of the models it is.
     *
     * @param non-empty-list<OcrModel> $models
     * @param null|string $video The video the track was copied out of, as {@see read()} takes it.
     * @return Result<array{text: string, cues: int, texts: list<string>}> The text of every cue
     *     read, one cue a line, how many cues were read, and each cue's text.
     */
    public function sample(string $path, array $models, int $count, ?string $video = null): Result
    {
        $cues = $this->cues($path);
        if ($cues instanceof Result) {
            return $cues;
        }
        $chosen = self::spread($cues, $count);
        $languages = implode('+', array_map(static fn(OcrModel $model): string => $model->code, $models));
        $read = $this->tesseract->read($chosen, $languages, OcrModels::directory(), $video ?? $path)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }

        $texts = array_values(array_map(static fn(mixed $text): string => is_string($text) ? $text : '', $read->getValue()));

        return Result::successWithArray(['text' => implode("\n", $texts), 'cues' => count($chosen), 'texts' => $texts], '', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The cues as an SRT file, numbered from 1.
     *
     * @param list<array{0: int, 1: int, 2: string}> $cues
     */
    public static function srt(array $cues): string
    {
        $blocks = [];
        foreach ($cues as $index => [$start, $end, $text]) {
            $blocks[] = ($index + 1) . "\n" . self::time($start) . ' --> ' . self::time(max($end, $start + 1)) . "\n" . $text . "\n";
        }

        return implode("\n", $blocks);
    }

    /**
     * Whether the picture holds three dots and nothing else: three marks of light on black, each as
     * wide as it is tall and filled, of one size, on one line, and spaced evenly by no more than
     * three dots' widths. A blank page holds no mark, a fade holds no mark half as bright as the
     * brightest, and noise holds marks of many sizes on many lines.
     */
    private static function holdsOnlyDots(PictureCue $cue): bool
    {
        $gray = $cue->gray();
        $width = $cue->width;
        if ($width < 1 || $cue->height < 1 || strlen($gray) < $width * $cue->height) {
            return false;
        }
        $brightest = 0;
        foreach (count_chars($gray, 1) as $value => $count) {
            $brightest = max($brightest, $value);
        }
        if ($brightest < 64) {
            return false;
        }
        $marks = self::marks($gray, $width, $cue->height, intdiv($brightest, 2));
        if ($marks === null || count($marks) !== 3) {
            return false;
        }
        usort($marks, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $sizes = [];
        foreach ($marks as [$left, $top, $right, $bottom, $area]) {
            $w = $right - $left + 1;
            $h = $bottom - $top + 1;
            if ($w < 2 || $h < 2 || $h > 60 || max($w, $h) > 2 * min($w, $h) || $area < 0.45 * $w * $h) {
                return false;
            }
            $sizes[] = [$w, $h, ($top + $bottom) / 2];
        }
        $widths = array_column($sizes, 0);
        $heights = array_column($sizes, 1);
        $middles = array_column($sizes, 2);
        $height = array_sum($heights) / 3;
        if (max($widths) > 1.6 * min($widths) || max($heights) > 1.6 * min($heights) || max($middles) - min($middles) > 0.5 * $height) {
            return false;
        }
        $gaps = [$marks[1][0] - $marks[0][2] - 1, $marks[2][0] - $marks[1][2] - 1];
        $dot = array_sum($widths) / 3;

        return min($gaps) >= 1 && max($gaps) <= 3 * $dot && max($gaps) - min($gaps) <= max(2.0, $dot);
    }

    /**
     * The marks of a picture, each the bounding box and the pixel count of the pixels brighter than
     * `$floor` that touch one another, or null past four marks, which no picture of dots holds.
     *
     * @return list<array{0: int, 1: int, 2: int, 3: int, 4: int}>|null
     */
    private static function marks(string $gray, int $width, int $height, int $floor): ?array
    {
        $seen = [];
        $marks = [];
        $size = $width * $height;
        for ($at = 0; $at < $size; $at++) {
            if (isset($seen[$at]) || ord($gray[$at]) <= $floor) {
                continue;
            }
            if (count($marks) === 4) {
                return null;
            }
            $seen[$at] = true;
            $stack = [$at];
            $box = [$width, $height, -1, -1, 0];
            while ($stack !== []) {
                $here = array_pop($stack);
                $x = $here % $width;
                $y = intdiv($here, $width);
                $box = [min($box[0], $x), min($box[1], $y), max($box[2], $x), max($box[3], $y), $box[4] + 1];
                for ($dy = -1; $dy <= 1; $dy++) {
                    for ($dx = -1; $dx <= 1; $dx++) {
                        $nx = $x + $dx;
                        $ny = $y + $dy;
                        $next = $ny * $width + $nx;
                        if ($nx < 0 || $ny < 0 || $nx >= $width || $ny >= $height || isset($seen[$next]) || ord($gray[$next]) <= $floor) {
                            continue;
                        }
                        $seen[$next] = true;
                        $stack[] = $next;
                    }
                }
            }
            $marks[] = $box;
        }

        return $marks;
    }

    /** Whether the file is a DVB track's transport stream, as {@see \App\MediaProcessing\Subtitles\Extraction\PictureSubtitleExtractor} writes it. */
    private static function isDvb(string $path): bool
    {
        return strtolower(FileExtension::of($path)) === 'ts';
    }

    /**
     * The cues of a PGS file, of a VobSub `.idx` file with the `.sub` file mkvextract writes
     * beside it, or of a DVB track's transport stream.
     *
     * @return list<PictureCue>|Result<never>
     */
    private function cues(string $path): array|Result
    {
        $bytes = @file_get_contents(WindowsLongPath::forPhp($path));
        if ($bytes === false) {
            return Result::fileSystemFailure('Could not read the extracted image-based subtitle.')->withCategory(LogCategory::forClass(self::class));
        }
        if (strtolower(FileExtension::of($path)) === 'idx') {
            $sub = @file_get_contents(WindowsLongPath::forPhp(substr($path, 0, -3) . 'sub'));
            if ($sub === false) {
                return Result::fileSystemFailure('Could not read the extracted image-based subtitle.')->withCategory(LogCategory::forClass(self::class));
            }
            $cues = $this->vobSubReader->read($bytes, $sub);
        } elseif (self::isDvb($path)) {
            $cues = $this->dvbSubReader->read($bytes);
        } else {
            $cues = $this->pgsReader->read($bytes);
        }
        if (is_string($cues)) {
            return Result::parsingFailure('Could not read the image-based subtitle, because ' . $cues . '.')->withCategory(LogCategory::forClass(self::class));
        }

        return $cues;
    }

    /**
     * Up to `$count` cues, as far apart as the list allows, so a sample is not all from one scene.
     *
     * @param list<PictureCue> $cues
     * @return list<PictureCue>
     */
    private static function spread(array $cues, int $count): array
    {
        if (count($cues) <= $count) {
            return $cues;
        }
        $chosen = [];
        for ($i = 0; $i < $count; $i++) {
            $chosen[] = $cues[intdiv($i * count($cues), $count)];
        }

        return $chosen;
    }

    private static function time(int $ms): string
    {
        return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }
}
