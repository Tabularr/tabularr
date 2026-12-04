<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;

/** Converts an SRT payload while preserving its encoding, byte order mark and line endings. */
final readonly class AssSrtTextConverter
{
    public function __construct(
        private CueListLoader $loader,
        private AssSrtConverter $converter,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * @param AssTagsKept $kept the tags written back as they are, none unless a caller asks
     * @return Result<AssSrtTextConversion>
     */
    public function convert(string $bytes, AssTagsKept $kept = new AssTagsKept()): Result
    {
        $encoding = SubtitleTextNormalizer::byteOrderMarkEncoding($bytes);
        $decoded = SubtitleTextNormalizer::byteOrderMarkToUtf8($bytes);
        $bom = '';
        if ($encoding !== null) {
            $bomLength = match ($encoding) {
                'UTF-8' => 3,
                'UTF-16BE', 'UTF-16LE' => 2,
                default => 4,
            };
            $bom = substr($bytes, 0, $bomLength);
        } elseif (($unmarked = SubtitleTextNormalizer::unmarkedUtf16Encoding($bytes)) !== null) {
            $encoding = $unmarked;
            $decoded = mb_convert_encoding($bytes, 'UTF-8', $unmarked) ?: $bytes;
        } elseif (!mb_check_encoding($bytes, 'UTF-8')) {
            $encoding = 'Windows-1252';
            $decoded = mb_convert_encoding($bytes, 'UTF-8', $encoding);
        }
        if (!str_contains($decoded, '{\\') && !preg_match('/\\\\[Nnh]/', $decoded)) {
            return Result::successWithObject(new AssSrtTextConversion($bytes, new AssSrtConversion(new CueList([]))));
        }
        if (str_starts_with(ltrim($decoded), '[Script Info]')) {
            return Result::invalidFileExtensionFailure('The file contains ASS rather than SRT cues');
        }
        $read = $this->loader->fromText($decoded, 'srt')->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::parsingFailure('Could not read the SRT cues')->withCause($read);
        }
        if ($read->getValue()->isEmpty()) {
            return Result::parsingFailure('The subtitle has no readable SRT cues');
        }
        $conversion = $this->converter->convert($read->getValue(), $kept);
        if (!$conversion->changed()) {
            return Result::successWithObject(new AssSrtTextConversion($bytes, $conversion));
        }
        $ending = str_contains($decoded, "\r\n") ? "\r\n" : (str_contains($decoded, "\r") ? "\r" : "\n");
        $chunks = [];
        foreach ($conversion->cues->cues as $cue) {
            $chunks[] = $cue->index . "\n" . self::time($cue->startMs) . ' --> ' . self::time($cue->endMs) . "\n" . $cue->markup;
        }
        $text = str_replace("\n", $ending, $chunks === [] ? '' : implode("\n\n", $chunks) . "\n\n");
        if ($encoding !== null && $encoding !== 'UTF-8') {
            $text = mb_convert_encoding($text, $encoding, 'UTF-8');
        }
        return Result::successWithObject(new AssSrtTextConversion($bom . $text, $conversion));
    }

    private static function time(int $ms): string
    {
        return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3600000), intdiv($ms, 60000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }
}
