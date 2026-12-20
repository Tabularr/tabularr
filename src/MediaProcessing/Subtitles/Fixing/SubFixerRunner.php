<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;

/**
 * Runs SubFixer over one subtitle and hands the result back.
 *
 * It writes no file. The caller compares the bytes, decides what to keep, and installs them
 * through the app's own writer. It holds no run state, so the container may share it: each
 * call builds its own {@see SubFixerPipeline} from the {@see SubFixerOptions} it is given.
 */
final class SubFixerRunner
{
    public function __construct(
        private readonly SubFixerPipelineFactory $pipelineFactory,
        private readonly ResultHandler           $resultHandler,
    ) {}

    /**
     * Fix one `.srt` and hand the result back instead of writing it.
     *
     * The console is captured, so a worker's output never carries the per-cue report. The
     * buffer is tight around `process()` and released in a `finally`, so a throw cannot leak
     * an output-buffering level into the next job.
     *
     * `ModifyTimes` calls `exit` on a cue with no duration, which would end the worker. It
     * cannot fire: `idealDuration()` clamps to MINIMUM_DURATION, `initLines()` calls
     * `setText()` on every parsed cue, and no plugin ahead of it builds a cue with
     * `createFromCue`.
     *
     * @param string $realPath The `.srt` to fix.
     * @param SubFixerOptions $options The run's options.
     * @param string|null $textBeforeClean The text of the subtitle's cues before the clean that ran first, one cue after another, which {@see LostMusicNotes} reads, or null when no clean ran.
     * @param string|null $standsFor The path of the subtitle `$realPath` is a working copy of, whose name the language rule of the OCR repairs reads, because a copy's name holds a unique segment where the language was. Null when `$realPath` is the subtitle itself.
     * @return Result<SubFixerFileOutcome>
     */
    public function fixFile(string $realPath, SubFixerOptions $options, ?string $textBeforeClean = null, ?string $standsFor = null): Result
    {
        if (!is_file(WindowsLongPath::forPhp($realPath))) {
            return Result::fileNotFoundFailure('Not a file: ' . LogText::path($realPath))->withCategory(LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
        }

        return $this->fixOne($realPath, null, $options, $textBeforeClean, $standsFor);
    }

    /**
     * Fix subtitle text held in memory, as {@see fixFile()} fixes the same bytes on disk.
     *
     * The Fix preview calls this. Nothing reads or writes `$sourcePath`, which names the
     * subtitle in the language rule of the OCR repairs. The outcome holds no report sections and
     * no console, because a preview shows neither.
     *
     * @param string|null $textBeforeClean The text of the subtitle's cues before the clean that ran first, as {@see fixFile()} takes it.
     * @return Result<SubFixerFileOutcome>
     */
    public function fixText(string $text, string $sourcePath, SubFixerOptions $options, ?string $textBeforeClean = null): Result
    {
        return $this->fixOne($sourcePath, $text, $options, $textBeforeClean, silent: true);
    }

    /** @return Result<SubFixerFileOutcome> */
    private function fixOne(string $realPath, ?string $sourceText, SubFixerOptions $options, ?string $textBeforeClean, ?string $standsFor = null, bool $silent = false): Result
    {
        $pipelineResult = $this->pipelineFactory->create($options, $silent);
        if ($pipelineResult->isFailure()) {
            return Result::dependencyFailure($pipelineResult->getMessage())
                ->withCause($pipelineResult)
                ->log($this->resultHandler, __METHOD__);
        }
        $pipeline = $pipelineResult->getValue();

        $srtFile = $this->pipelineFactory->createSrtFile($pipeline, $realPath, $sourceText, $textBeforeClean, $standsFor);

        ob_start();
        try {
            $srtFile->process();
        } finally {
            $console = (string) ob_get_clean();
        }
        $refusal = $srtFile->readRefusal();
        if ($refusal !== null) {
            return Result::parsingFailure($refusal)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        }

        return Result::successWithObject(
            new SubFixerFileOutcome(
                $srtFile->srtText,
                $silent ? [] : $pipeline->reports->sections(),
                $srtFile->fileStats->newTotalLines,
                $console,
                $srtFile->takeProvenance(),
            ),
            'Fixed ' . LogText::path($realPath),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
    }
}
