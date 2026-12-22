<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Cues\CueListAdapter;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\LegacyEncoding;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLayout;
use App\MediaProcessing\Subtitles\SubtitleLine;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;

final readonly class CleanPreview
{
    public function __construct(
        private SubtitleParser $parser,
        private SubtitleTextNormalizer $normalizer,
        private SubtitleCleaner $cleaner,
        private CueListAdapter $cues,
        private ResultHandler $resultHandler,
        private TaskRunFileFactory $fileFactory,
    ) {}

    /**
     * Previews the same bytes the file cleaner writes for a changed subtitle. `thresholdRemovals`
     * holds each cue the clean removed with a score of exactly the Removal Score Threshold, as
     * {@see ThresholdRemovalWords::entry()} gives it, which a task that waits when unsure holds
     * its output for.
     *
     * @param array<string, 'keep'|'remove'> $lineOverrides
     * @param array<string, string> $cueEdits the text a person wrote for a cue, keyed by `CleanCueIdentity`
     * @return Result<array{before: CueList, after: CueList, afterText: string, wouldWrite: bool, skipped: string, changes: list<array{identity: string, originalIndex: int, kind: string, score: int, reason: string, corrected: string}>, reasons: list<string>, thresholdRemovals: list<array{at: float, text: string, track: string}>}>
     */
    public function fromText(
        string $text,
        string $name,
        ?SubtitleCleaningOptions $options = null,
        array $lineOverrides = [],
        array $cueEdits = [],
    ): Result {
        // The reasons below name the saved strings too, as the clean they preview reads them.
        $options = $this->cleaner->withSavedStrings($options);
        if (!SubtitleFormat::fromExtension(FileExtension::of($name))->canClean()) {
            return Result::invalidFileExtensionFailure('The subtitle must be an ' . SubtitleFormat::cleanableNames('or') . ' file.');
        }
        if (strlen($text) <= 4) {
            return Result::invalidArgumentFailure('Empty subtitle file: ' . LogText::name($name));
        }

        $normalization = $this->normalizer->normalizeWithReasons($text, $name);
        if (!$normalization->encodingIsSure) {
            return Result::parsingFailure(LegacyEncoding::UNSURE);
        }
        $file = $this->fileFactory->createSubtitleFile($name);
        $file->setContents($normalization->text);
        foreach ($normalization->reasons as $reason) {
            $file->markModified($reason);
        }

        $parsed = $this->parser->parseFile($file)->log($this->resultHandler, __METHOD__);
        if ($parsed->isFailure()) {
            return $parsed;
        }

        $before = $this->cues->fromSubtitleFile($file);
        $sourceLines = $file->getLines();
        $cleaned = $this->cleaner->cleanParsedSubtitle($file, $options, $lineOverrides, $cueEdits);
        // The cleaner's only no-op here is the language gate, and its message says why.
        $skipped = $cleaned->getStatus() === ResultStatus::NoOp ? $cleaned->getMessage() : '';
        if ($cleaned->isFailure()) {
            return $cleaned;
        }

        $wouldWrite = false;
        if ($cleaned->isSuccess()) {
            $wouldWrite = $file->hasSubstantiveChange();
        }
        // The cleaner writes the cleaned text with the original's byte order mark and line endings.
        $afterText = $wouldWrite ? SubtitleLayout::of($text)->applyTo($file->getContents()) : $text;
        $after = $wouldWrite ? $this->parseAfter($afterText, $name) : Result::successWithObject($before);
        if ($after->isFailure()) {
            return $after;
        }

        /** @var CueList $afterCues */
        $afterCues = $after->getValue();
        $reasons = array_map(static fn($reason): string => $reason->value, $file->getChangeReasons());
        $changes = [];
        if ($cleaned->isSuccess()) {
            $changes = $this->changes($file, $sourceLines, $options, $lineOverrides, $cueEdits);
        }

        return Result::successWithArray([
            'before' => $before,
            'after' => $afterCues,
            'afterText' => $afterText,
            'wouldWrite' => $wouldWrite,
            'skipped' => $skipped,
            'changes' => $changes,
            'reasons' => $reasons,
            'thresholdRemovals' => $wouldWrite ? array_map(ThresholdRemovalWords::entry(...), $file->getCleanerData()->getThresholdRemovals()) : [],
        ]);
    }

    /** @return Result<CueList> */
    private function parseAfter(string $text, string $name): Result
    {
        $file = $this->fileFactory->createSubtitleFile($name);
        $file->setContents($text);
        $parsed = $this->parser->parseFile($file)->log($this->resultHandler, __METHOD__);
        if ($parsed->isFailure()) {
            return $parsed;
        }

        return Result::successWithObject($this->cues->fromSubtitleFile($file));
    }

    /**
     * Records the detector's actual decision for each flagged source cue, and each kept cue
     * whose text the corrections changed. A corrected cue the detector left alone has the
     * kind `corrected`, and a cue a person edited the kind `edited`.
     *
     * @param array<array-key, SubtitleLine> $sourceLines
     * @param array<string, 'keep'|'remove'> $lineOverrides
     * @param array<string, string> $cueEdits
     * @return list<array{identity: string, originalIndex: int, kind: string, score: int, reason: string, corrected: string}>
     */
    private function changes(
        SubtitleFile $file,
        array $sourceLines,
        SubtitleCleaningOptions $options,
        array $lineOverrides,
        array $cueEdits = [],
    ): array {
        $data = $file->getCleanerData();
        $kinds = [];
        foreach ([
            'removed' => $data->getPurgeLines(),
            'trimmed' => $data->getTrimmedLines(),
            'warning' => $data->getWarnLines(),
            'always_warn' => $data->getAlwaysWarnLines(),
            'protected' => $data->getWhitelistLines(),
        ] as $kind => $lines) {
            foreach ($lines as $line) {
                $kinds[spl_object_id($line)] = $kind;
            }
        }

        $changes = [];
        foreach ($sourceLines as $line) {
            $corrected = CueTextCorrection::sentence($line->getCleanerData()->getCorrections());
            $identity = CleanCueIdentity::forLine($line);
            $kind = isset($cueEdits[$identity]) ? 'edited' : ($kinds[spl_object_id($line)] ?? ($corrected === '' ? null : 'corrected'));
            if ($kind === null) {
                continue;
            }

            $score = max(0, $line->getCleanerData()->getRegexMatches());
            $override = $lineOverrides[$identity] ?? null;
            $stringText = SubtitleCleaningOptions::textForStrings($line->getText(), $file->getExtension());
            $reason = match (true) {
                $kind === 'edited' => '',
                $override === 'keep' => 'Kept by choice.',
                $override === 'remove' => 'Removed by choice.',
                $kind === 'protected' && $options->keeps($stringText) => NameMark::fromStars('The cue holds a string from *Strings to Keep*.'),
                $kind === 'removed' && $options->removes($stringText) => NameMark::fromStars('The cue holds a string from *Strings to Remove*.'),
                $kind === 'removed' && $score >= $options->purgeThreshold => 'The cue matches an ad pattern.',
                $kind === 'trimmed' => self::trimmedReason($line->getCleanerData()),
                $kind === 'removed' => 'The cue is next to an ad.',
                $kind === 'warning' => 'The score is below the removal threshold.',
                $kind === 'always_warn' => 'The cue matches a pattern that is always flagged.',
                $kind === 'corrected' => $corrected,
                default => 'The cue matches the keep list.',
            };
            $changes[] = [
                'identity' => $identity,
                'originalIndex' => $line->getOriginalIndex(),
                'kind' => $kind,
                'score' => $score,
                'reason' => $reason,
                'corrected' => in_array($kind, ['removed', 'edited'], true) ? '' : $corrected,
            ];
        }

        return $changes;
    }

    /**
     * Why a trimmed cue changed, with how many of its lines go and how many stay, such as "The cue
     * holds two ad lines, which are removed, and a line of dialogue, which stays.", because a cue of
     * a notice, a credit, and a request for a donation loses two lines and keeps one.
     */
    private static function trimmedReason(SubtitleCleanerLineData $data): string
    {
        $count = static fn(string $text): int => count(array_filter(explode("
", str_replace("", '', $text)), static fn(string $row): bool => trim($row) !== ''));
        $removed = max(1, $count($data->getRemovedRows()));
        $kept = max(1, $count($data->getKeptText() ?? ''));

        return 'The cue holds ' . self::lines($removed, 'ad line') . ', which ' . ($removed === 1 ? 'is' : 'are') . ' removed, and '
            . self::lines($kept, 'line') . ' of dialogue, which ' . ($kept === 1 ? 'stays' : 'stay') . '.';
    }

    /** A count of lines in words, such as "an ad line", "two ad lines", or "12 lines". */
    private static function lines(int $count, string $noun): string
    {
        $words = [2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine'];

        return match (true) {
            $count === 1 => (str_starts_with($noun, 'ad') ? 'an ' : 'a ') . $noun,
            default => ($words[$count] ?? (string) $count) . ' ' . CountFormatter::noun($count, $noun, $noun . 's'),
        };
    }
}
