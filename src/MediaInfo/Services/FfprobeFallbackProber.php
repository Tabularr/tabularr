<?php

declare(strict_types=1);

namespace App\MediaInfo\Services;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\FfprobeJsonParser;
use App\MediaInfo\Worker\FfprobeCommandRunner;

/**
 * Second opinion for a file mediainfo answered about but could not read.
 *
 * The seam is one method, so {@see MediaInfoService} gains a fallback without gaining a
 * second tool pipeline. It runs, decodes, parses and judges, with every step returning a
 * `Result` and one success condition and one failure condition for the caller to branch on.
 *
 * An ffprobe record that also describes nothing is a failure here rather than a success
 * carrying an empty record. That collapses four outcomes into one branch: ffprobe refused
 * the file, exiting 1 on a `.txt`; ffprobe timed out; ffprobe is not installed; and ffprobe
 * parsed fine and found no content. The caller does one thing with all four, which is to
 * mark the file unreadable so neither prober is asked again; see
 * {@see \App\MediaInfo\Models\MediaInfoGeneral::UNREADABLE_MISC_KEY}. Without the collapse
 * the caller would re-implement the emptiness test it applied to mediainfo's output a step
 * earlier.
 *
 * Cost is bounded by the caller. This runs only after a fresh mediainfo probe produced
 * nothing, so a healthy library never invokes it. See docs/APP_COMPONENTS.md "The ffprobe
 * fallback".
 *
 * Not final, matching {@see MediaInfoService},
 * {@see \App\MediaInfo\Parsing\MediaInfoJsonParser} and
 * {@see \App\MediaInfo\Database\MediaInfoRepository}. The tests that matter assert this is
 * invoked once for an unusable probe and never for a healthy one, and PHPUnit cannot double
 * a final class.
 */
class FfprobeFallbackProber
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly FfprobeCommandRunner $commandRunner,
        private readonly FfprobeJsonParser $jsonParser,
    ) {}

    /**
     * @return Result<MediaInfoRecord> Success carries a record with real content, and
     *         failure means no prober could describe this file.
     */
    public function probe(string $filePath, int $mediaFileId, int $sourceMtime, int $sourceSize): Result
    {
        $this->logger->verbose(sprintf(
            'mediainfo read nothing for media_file_id=%d; trying ffprobe: %s',
            $mediaFileId,
            LogText::path($filePath),
        ), LogCategory::forClass(self::class));

        $runResult = $this->commandRunner->run($filePath)->log($this->resultHandler, __METHOD__);
        if ($runResult->isFailure()) {
            return $runResult;
        }

        $decoded = Json::decodeValue($runResult->getValue(), $jsonError, true, 512, JSON_BIGINT_AS_STRING);
        if ($jsonError !== null) {
            return Result::invalidJsonFailure(
                'Unparseable ffprobe output for ' . LogText::path($filePath) . ': ' . $jsonError,
            )->withCategory(LogCategory::forClass(self::class));
        }

        if (!is_array($decoded)) {
            return Result::invalidMetadataFailure(
                'ffprobe output was not a JSON object for: ' . LogText::path($filePath),
            )->withCategory(LogCategory::forClass(self::class));
        }
        /** @var array<string, mixed> $decoded */

        $record = $this->jsonParser->parse($decoded, $mediaFileId, $sourceMtime, $sourceSize);

        if ($record->describesNoContent()) {
            return Result::invalidMetadataFailure(
                'ffprobe read no content either for: ' . LogText::path($filePath),
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $general = $record->general;
        $this->logger->verbose(sprintf(
            'Recovered media_file_id=%d with ffprobe: format=%s duration=%s',
            $mediaFileId,
            $general === null ? 'unknown' : ($general->format ?? 'unknown'),
            $general === null || $general->duration === null ? 'unknown' : (string) $general->duration,
        ), LogCategory::forClass(self::class));

        return Result::successWithObject($record);
    }
}
