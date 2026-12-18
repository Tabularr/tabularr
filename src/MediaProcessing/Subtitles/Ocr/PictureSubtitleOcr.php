<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Ocr;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Tools\Provisioning\OcrModel;
use App\Tools\Provisioning\OcrModels;

/**
 * Turns a picture subtitle into text: {@see PgsReader} draws each cue of a Blu-ray's PGS file,
 * {@see VobSubReader} each cue of a DVD's `.idx` and `.sub` files, and {@see DvbSubReader} each cue
 * of a television recording's DVB track copied into a transport stream, {@see TesseractReader}
 * reads it with a language model Tabularr downloaded, and {@see OcrRepairs} repairs what Tesseract
 * misreads. The task that converts a track writes the cues as SRT, and the task that sets the
 * language of an undetermined track reads a sample of its cues with every installed model at once.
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
    ) {}

    /**
     * The cues of a PGS file, of a VobSub `.idx` file and the `.sub` file beside it, or of a DVB
     * track's `.ts` file, each with the text Tesseract read and the repairs made, and the number of
     * cues it read no text in, which are left out.
     *
     * @param null|callable(int, int): void $onRead Cues read so far, and the cues of the file.
     * @return Result<array{cues: list<array{0: int, 1: int, 2: string}>, unread: int}>
     */
    public function read(string $path, OcrModel $model, ?callable $onRead = null): Result
    {
        $cues = $this->cues($path);
        if ($cues instanceof Result) {
            return $cues;
        }
        $total = count($cues);
        $read = $this->tesseract->read($cues, $model->code, OcrModels::directory(), $onRead === null ? null : static function (int $done) use ($onRead, $total): void {
            $onRead($done, $total);
        })->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $texts = $read->getValue();
        $out = [];
        $unread = 0;
        foreach ($cues as $index => $cue) {
            $text = OcrRepairs::repair($texts[$index] ?? '', $model->code, self::isDvb($path));
            if (trim($text) === '') {
                $unread++;
                continue;
            }
            $out[] = [$cue->startMs, $cue->endMs, $text];
        }

        return Result::successWithArray(['cues' => $out, 'unread' => $unread], 'Read ' . count($out) . ' cues.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The text of `$count` cues spread evenly over the file, read with every model given at once,
     * for a reader of the language. Tesseract reads each word with the model that reads it best,
     * so the text comes out in the language of the picture whichever of the models it is.
     *
     * @param non-empty-list<OcrModel> $models
     * @return Result<array{text: string, cues: int, texts: list<string>}> The text of every cue
     *     read, one cue a line, how many cues were read, and each cue's text.
     */
    public function sample(string $path, array $models, int $count): Result
    {
        $cues = $this->cues($path);
        if ($cues instanceof Result) {
            return $cues;
        }
        $chosen = self::spread($cues, $count);
        $languages = implode('+', array_map(static fn(OcrModel $model): string => $model->code, $models));
        $read = $this->tesseract->read($chosen, $languages, OcrModels::directory())->log($this->resultHandler, __METHOD__);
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

    /** Whether the file is a DVB track's transport stream, as {@see \App\MediaProcessing\Subtitles\Extraction\PictureSubtitleExtractor} writes it. */
    private static function isDvb(string $path): bool
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'ts';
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
            return Result::fileSystemFailure('Could not read the extracted picture subtitle.')->withCategory(LogCategory::forClass(self::class));
        }
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'idx') {
            $sub = @file_get_contents(WindowsLongPath::forPhp(substr($path, 0, -3) . 'sub'));
            if ($sub === false) {
                return Result::fileSystemFailure('Could not read the extracted picture subtitle.')->withCategory(LogCategory::forClass(self::class));
            }
            $cues = $this->vobSubReader->read($bytes, $sub);
        } elseif (self::isDvb($path)) {
            $cues = $this->dvbSubReader->read($bytes);
        } else {
            $cues = $this->pgsReader->read($bytes);
        }
        if (is_string($cues)) {
            return Result::parsingFailure('Could not read the picture subtitle, because ' . $cues . '.')->withCategory(LogCategory::forClass(self::class));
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
