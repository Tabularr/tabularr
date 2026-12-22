<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cover;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Fixing\FixPreview;
use App\MediaProcessing\Subtitles\Fixing\FixPreviewGroup;

/**
 * Builds the cover script Cover Burned-In Subtitles writes for one SRT, in memory.
 *
 * The steps run in the task's order: the clean and the fix through {@see FixPreview} when
 * Fix Subtitles First is on, then {@see CoverTiming}, {@see CoverText} and {@see CoverAssWriter}. It
 * never reads or writes a file, so the task and a preview see the same bytes.
 *
 * Before is the source, Fixed is what the cover stage reads, and After is Fixed with cover
 * timing, cue for cue. `refused` is empty unless the task would write nothing: the fix would
 * leave an empty subtitle, or no subtitle has visible text to cover.
 *
 * @phpstan-type CoverPreviewData array{before: CueList, fixed: CueList, after: CueList, bridgedIndexes: list<int>, afterText: string, refused: string, cleanSkipped: string, fixGroups: list<FixPreviewGroup>}
 */
final readonly class CoverPreview
{
    /** The refusal for a subtitle with no visible text, which the task reports as no change. */
    public const string NOTHING_TO_COVER = 'The subtitle has no text to cover.';

    public function __construct(
        private FixPreview $fixPreview,
        private CueListLoader $cueLoader,
        private CoverTiming $timing,
        private CoverText $text,
        private CoverAssWriter $writer,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * @param array<string, mixed> $options The task's merged options, Fix and cover keys together.
     * @return Result<CoverPreviewData>
     */
    public function fromText(string $text, string $name, array $options): Result
    {
        if (strtolower(FileExtension::of($name)) !== 'srt') {
            return Result::invalidFileExtensionFailure('The subtitle must be an SRT file.')->withCategory(LogCategory::forClass(self::class));
        }

        $fixedText = $text;
        $cleanSkipped = '';
        $fixGroups = [];
        $before = null;
        if (CoverTaskOptions::fixFirst($options)) {
            $fixed = $this->fixPreview->fromText($text, $name, $options);
            if ($fixed->isFailure()) {
                return $fixed;
            }
            $fix = $fixed->getValue();
            if ($fix['refused'] !== '') {
                return Result::successWithArray(self::data($fix['before'], $fix['before'], $fix['before'], [], '', $fix['refused'], $fix['cleanSkipped'], []));
            }
            $fixedText = $fix['afterText'];
            $cleanSkipped = $fix['cleanSkipped'];
            $fixGroups = $fix['groups'];
            $before = $fix['before'];
            // The fixed cues are read again below, so the run's own go before the reader needs their memory.
            unset($fixed, $fix);
        }

        if ($before === null) {
            $read = $this->cueLoader->fromText($text, 'srt', $name);
            if ($read->isFailure()) {
                return $read;
            }
            $before = $read->getValue();
        }
        $cues = $before;
        if ($fixedText !== $text) {
            $read = $this->cueLoader->fromText($fixedText, 'srt', $name);
            if ($read->isFailure()) {
                return $read;
            }
            $cues = $read->getValue();
        }

        $timed = $this->timing->apply($cues, CoverTaskOptions::timing($options));
        $events = $this->text->events($timed->cues, CoverTaskOptions::text($options));
        if ($events === []) {
            return Result::successWithArray(self::data($before, $cues, $timed->cues, [], '', self::NOTHING_TO_COVER, $cleanSkipped, $fixGroups));
        }

        $script = $this->writer->write($events, CoverTaskOptions::style($options))->log($this->resultHandler, __METHOD__);
        if ($script->isFailure()) {
            return Result::invalidArgumentFailure('Could not write the cover script', LogLevel::Error)->withCategory(LogCategory::forClass(self::class))->withCause($script);
        }

        return Result::successWithArray(self::data(
            $before,
            $cues,
            $timed->cues,
            $timed->bridgedIndexes,
            $script->getValue(),
            '',
            $cleanSkipped,
            $fixGroups,
        ));
    }

    /**
     * @param list<int> $bridgedIndexes
     * @param list<FixPreviewGroup> $fixGroups
     * @return CoverPreviewData
     */
    private static function data(
        CueList $before,
        CueList $fixed,
        CueList $after,
        array $bridgedIndexes,
        string $afterText,
        string $refused,
        string $cleanSkipped,
        array $fixGroups,
    ): array {
        return [
            'before' => $before,
            'fixed' => $fixed,
            'after' => $after,
            'bridgedIndexes' => $bridgedIndexes,
            'afterText' => $afterText,
            'refused' => $refused,
            'cleanSkipped' => $cleanSkipped,
            'fixGroups' => $fixGroups,
        ];
    }
}
