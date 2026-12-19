<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SubtitleLanguageFromName;
use App\MediaProcessing\Subtitles\Formatting\SubtitleFormatter;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLayout;
use App\MediaProcessing\Subtitles\SubtitleLine;

/**
 * Cleans one subtitle file of ads: it scores the cues, decides which go, and reports each one.
 *
 * Ported from subcleaner by KBlixt (https://github.com/KBlixt/subcleaner), MIT licensed, whose
 * cleaner and report it began as.
 * THIRD-PARTY-NOTICES.txt carries its notice.
 */
class SubtitleCleaner
{
    private readonly SubtitleRegexProfile $regex;

    public function __construct(
        private readonly Config                   $config,
        private readonly RunOptions               $runOptions,
        private readonly LoggerInterface          $logger,
        private readonly ResultHandler            $resultHandler,
        private readonly SubtitleParser           $subtitleParser,
        private readonly SubtitleFormatter        $subtitleFormatter,
        private readonly SubtitleRegexCleaner     $subtitleRegexCleaner,
        private readonly SubtitleAdDetector       $subtitleAdDetector,
        private readonly DisplayUtils             $displayUtils,
        private readonly SubtitleFileReader       $subtitleFileReader,
        private readonly SubtitleLanguageFromName $subtitleLanguage,
        private readonly CueTextCorrector         $cueTextCorrector,
        private readonly FileTransfer             $fileTransfer,
    ) {
        $profile = SubtitleRegexProfile::fromFile($this->config->getAppDir() . '/' . SubtitleRegexProfile::SHIPPED)
            ->log($this->resultHandler, __METHOD__);
        $this->regex = $profile->isSuccess() ? $profile->getValue() : new SubtitleRegexProfile([]);
        foreach ($this->regex->unknownSections as $section) {
            $this->logger->warning('The regex profile section ' . $section . ' names no kind, so its patterns score nothing.', LogCategory::forClass(self::class));
        }
    }

    /**
     * Cleans the subtitle and calls $beforeWrite immediately before a needed rewrite.
     *
     * @param (callable(): Result<mixed>)|null $beforeWrite
     * @param array<string, 'keep'|'remove'> $lineOverrides
     * @param array<string, string> $cueEdits the text a person wrote for a cue, keyed by `CleanCueIdentity`
     * @return Result<mixed>
     */
    public function cleanSubtitle(
        SubtitleFile $subtitleFile,
        ?SubtitleCleaningOptions $options = null,
        ?callable $beforeWrite = null,
        array $lineOverrides = [],
        array $cueEdits = [],
    ): Result {
        $options = $this->withSavedStrings($options);

        $languageSkip = $this->languageSkipResult($subtitleFile, $options);
        if ($languageSkip !== null) {
            return $languageSkip;
        }

        $empty = SubtitleBytes::isEmpty($subtitleFile->getRealPath())->log($this->resultHandler, __METHOD__);
        if ($empty->isFailure()) {
            return $empty;
        }
        if ($empty->getValue()) {
            return Result::invalidArgumentFailure('Empty subtitle file: ' . LogText::path($subtitleFile->getRealPath()), LogLevel::Error);
        }

        if (empty($subtitleFile->getLines())) {
            $readFileResult = $this->subtitleFileReader->readFile($subtitleFile)->log($this->resultHandler, __METHOD__);
            if ($readFileResult->isFailure()) {
                return $readFileResult;
            }

            $parseResult = $this->subtitleParser->parseFile($subtitleFile)->log($this->resultHandler, __METHOD__);
            if ($parseResult->isFailure()) {
                return $parseResult;
            }
        }

        $cleanerResult = $this->cleanParsedSubtitle($subtitleFile, $options, $lineOverrides, $cueEdits)
            ->log($this->resultHandler, __METHOD__);
        if ($cleanerResult->isFailureOrNoOp()) {
            return $cleanerResult;
        }

        $label = $this->trackLabel($subtitleFile);
        $purgeCount = count($subtitleFile->getCleanerData()->getPurgeLines());
        $changes = $this->changeSummary($subtitleFile, $purgeCount, count($subtitleFile->getCleanerData()->getTrimmedLines()));

        // Normalization alone is not cleaning. Nearly every subtitle in a library arrives
        // with CRLF endings or a byte order mark, and rewriting one for that costs an
        // extract and a full re-mux of the video it sits in.
        $needsCleaning = $subtitleFile->hasSubstantiveChange();

        if (!$this->runOptions->isSilent()) {
            if ($needsCleaning) {
                $verb = $this->runOptions->isDryRun() ? 'would change' : 'changed';
                $this->logger->info(LogText::name($label) . ': ' . $verb . ': ' . implode(', ', $changes));
            }
            $this->generateReport($subtitleFile, $options);
        }

        if (!$needsCleaning) {
            $note = $changes === [] ? '' : ' (' . implode(', ', $changes) . ' only)';
            return Result::noOp(LogText::name($label) . ': already clean' . $note . '.', LogLevel::Verbose);
        }

        if ($this->runOptions->isDryRun()) {
            return Result::dryRunNoOp('Dry run: would clean (' . implode(', ', $changes) . ').');
        }

        if ($beforeWrite !== null) {
            $ready = $beforeWrite();
            if ($ready->isFailureOrNoOp()) {
                return $ready;
            }
        }

        // The cleaned text keeps the original's encoding, byte order mark, and line endings, which the
        // clean does not repair.
        $original = SubtitleBytes::load($subtitleFile->getRealPath())->log($this->resultHandler, __METHOD__);
        if ($original->isFailure()) {
            return $original;
        }
        $written = $this->fileTransfer
            ->replaceContents($subtitleFile->getRealPath(), SubtitleLayout::of($original->getValue())->bytesFor($subtitleFile->getContents()), TransferOptions::labeled('clean-subtitle'))
            ->log($this->resultHandler, __METHOD__);

        return $written->isFailure() ? $written : Result::success();
    }

    /**
     * Runs the file cleaner's transformation without reading or writing a file.
     *
     * A cue a person edited is the person's word: it is kept whatever it scores, and it is written
     * with the person's text whatever the corrections would make of it.
     *
     * @param array<string, 'keep'|'remove'> $lineOverrides
     * @param array<string, string> $cueEdits the text a person wrote for a cue, keyed by `CleanCueIdentity`
     * @return Result<mixed>
     */
    public function cleanParsedSubtitle(
        SubtitleFile $subtitleFile,
        ?SubtitleCleaningOptions $options = null,
        array $lineOverrides = [],
        array $cueEdits = [],
    ): Result {
        $options = $this->withSavedStrings($options);

        $languageSkip = $this->languageSkipResult($subtitleFile, $options);
        if ($languageSkip !== null) {
            return $languageSkip;
        }

        $editsResult = $this->validateLineOverrides($subtitleFile, array_map(static fn(string $text): string => 'keep', $cueEdits));
        if ($editsResult->isFailure()) {
            return $editsResult;
        }
        // An edited cue is kept, whatever choice the plan also names for it.
        $lineOverrides = [...$lineOverrides, ...array_map(static fn(string $text): string => 'keep', $cueEdits)];

        // The corrections run before scoring, so a pattern reads the text the file is written with.
        $this->cueTextCorrector->correctFile($subtitleFile, $options->corrections);

        // Advertisements is the master of every ad check: the patterns, the person's strings,
        // and the Keep and Remove choices, so with it off no cue is scored, flagged, or removed.
        if ($options->removeAdvertisements) {
            $cleanerResult = $this->subtitleRegexCleaner->runRegexCleaner($subtitleFile, $this->regex, $options)
                ->log($this->resultHandler, __METHOD__);
            if ($cleanerResult->isFailure()) {
                return $cleanerResult;
            }

            $overridesResult = $this->validateLineOverrides($subtitleFile, $lineOverrides);
            if ($overridesResult->isFailure()) {
                return $overridesResult;
            }

            $this->subtitleAdDetector->detect($subtitleFile, $options, $lineOverrides);
            $this->subtitleAdDetector->removeAds($subtitleFile);
        }

        $this->applyCueEdits($subtitleFile, $cueEdits);

        // Recorded here rather than after the write, because the blocks are gone from the
        // document the detector just edited and a dry run has to see them too. It is the
        // one thing a caller cannot read off the cleaner's Result.
        if (count($subtitleFile->getCleanerData()->getPurgeLines()) > 0 || count($subtitleFile->getCleanerData()->getTrimmedLines()) > 0) {
            $subtitleFile->markModified(SubtitleChangeReason::AdBlocksRemoved);
        }

        if (empty($subtitleFile->getLines())) {
            $out = 'Subtitle: "' . $subtitleFile->getRealPath() . '"' . PHP_EOL;
            $out .= '    Cleaning stops, because it would remove every line of the subtitle. Check the cleaning options.' . PHP_EOL;
            $out .= '    Nothing changes.';
            // A warning, not an error: the subtitle is the cause, and a caller may keep it.
            return Result::commandFailure($out)->withFailureReason(CleanFailure::EveryCueIsAnAd)->withLogLevel(LogLevel::Warning);
        }

        // Formatting runs before the report, because it is a change like any other. It
        // re-orders cues, and the ledger the report reads is complete only after it.
        $formatResult = $this->subtitleFormatter->formatToTarget($subtitleFile)
            ->log($this->resultHandler, __METHOD__);
        if ($formatResult->isFailure()) {
            return $formatResult;
        }

        return Result::success();
    }

    /**
     * Gives each edited cue the person's text. The identity reads the text the cue had before the
     * corrections, so a corrected cue is still found.
     *
     * @param array<string, string> $cueEdits
     */
    private function applyCueEdits(SubtitleFile $subtitleFile, array $cueEdits): void
    {
        if ($cueEdits === []) {
            return;
        }
        foreach ($subtitleFile->getLines() as $line) {
            $text = $cueEdits[CleanCueIdentity::forLine($line)] ?? null;
            if ($text !== null && $text !== $line->getText()) {
                $line->setText($text);
                $subtitleFile->markModified(SubtitleChangeReason::CuesEditedByHand);
            }
        }
    }

    /**
     * Rejects stale or ambiguous cue identities before any line is removed.
     *
     * @param array<string, 'keep'|'remove'> $lineOverrides
     * @return Result<mixed>
     */
    private function validateLineOverrides(SubtitleFile $subtitleFile, array $lineOverrides): Result
    {
        if ($lineOverrides === []) {
            return Result::success();
        }

        $matches = [];
        foreach ($subtitleFile->getLines() as $line) {
            $identity = CleanCueIdentity::forLine($line);
            $matches[$identity] ??= [];
            $matches[$identity][] = $line;
        }

        foreach ($lineOverrides as $identity => $action) {
            if (!in_array($action, ['keep', 'remove'], true) || count($matches[$identity] ?? []) !== 1) {
                return Result::invalidArgumentFailure('A subtitle line override no longer matches one source cue.', LogLevel::Error);
            }
            if ($action === 'remove' && $matches[$identity][0]->getCleanerData()->getWhitelistRegexMatches() > 0) {
                return Result::invalidArgumentFailure('A protected subtitle line cannot be removed.', LogLevel::Error);
            }
        }

        return Result::success();
    }

    /**
     * `$options` with the Strings to Keep and Strings to Remove saved on Settings, Subtitles joined
     * before its own, which every clean reads, a run that lists its own strings included.
     */
    public function withSavedStrings(?SubtitleCleaningOptions $options): SubtitleCleaningOptions
    {
        return SavedCleaningStrings::joinedWith($this->config, $options);
    }

    /**
     * Returns a no-op when the selected languages exclude this subtitle.
     * `SubtitlesWorkflow` also asks before preparing a backup.
     * @return Result<never>|null
     */
    public function languageSkipResult(SubtitleFile $subtitleFile, ?SubtitleCleaningOptions $options = null): ?Result
    {
        $options ??= new SubtitleCleaningOptions();
        if ($this->subtitleLanguage->matchesLanguages($subtitleFile->getBaseName(), $options->languages)) {
            return null;
        }

        $language = $this->subtitleLanguage->languageName($subtitleFile->getBaseName());
        return Result::noOp(
            $this->trackLabel($subtitleFile) . ': skipped, this subtitle is '
            . ($language ?? 'undetermined')
            . NameMark::fromStars(' and its language is outside *Subtitle Languages to Clean*.'),
            LogLevel::Verbose,
        );
    }

    /**
     * What the run would change or changed, one phrase per distinct change.
     *
     * @return list<string>
     */
    private function changeSummary(SubtitleFile $subtitleFile, int $purgeCount, int $trimmedCount): array
    {
        $parts = [];
        if ($purgeCount > 0) {
            $parts[] = CountFormatter::withNoun($purgeCount, 'block', 'blocks') . ' removed';
        }
        if ($trimmedCount > 0) {
            $parts[] = 'the ad lines of ' . CountFormatter::withNoun($trimmedCount, 'block', 'blocks') . ' removed';
        }

        foreach ($subtitleFile->getChangeReasons() as $reason) {
            // The count above is the same reason, said with its number.
            if ($reason === SubtitleChangeReason::AdBlocksRemoved) {
                continue;
            }
            $parts[] = $reason->value;
        }

        return $parts;
    }

    /**
     * A label naming the track, for example `Track 4 [eng] srt`.
     *
     * The cleaner is handed the extracted temp file, whose path is a dotfile under the temp
     * directory. Its name carries the track id and language, so the label comes from there.
     * A standalone subtitle keeps its own file name.
     */
    private function trackLabel(SubtitleFile $subtitleFile): string
    {
        $baseName = $subtitleFile->getBaseName();
        if (preg_match('/_track(\d+)_\[([^\]]*)]\.([a-z0-9]+)$/i', $baseName, $matches) !== 1) {
            return $baseName;
        }

        $language = $matches[2] === '' ? '' : ' [' . $matches[2] . ']';

        return 'Track ' . $matches[1] . $language . ' ' . strtolower($matches[3]);
    }

    private function generateReport(SubtitleFile $subtitleFile, SubtitleCleaningOptions $options): void
    {
        $normalPad = 4;
        $cleanerData = $subtitleFile->getCleanerData();

        if ($this->runOptions->isErrorsOnly()) {
            return;
        }

        if (empty($cleanerData->getPurgeLines())
            && empty($cleanerData->getTrimmedLines())
            && empty($cleanerData->getWarnLines())
            && empty($cleanerData->getAlwaysWarnLines())
            && empty($cleanerData->getWhitelistLines())
        ) {
            return;
        }
        $this->logger->info(PHP_EOL
            . 'Subtitle: "' . LogText::path($subtitleFile->getRealPath()) . '"');
        if ($this->runOptions->isDryRun()) {
            $this->logger->verbose(str_repeat(' ', $normalPad)
                . 'Dry run: no subtitle lines change.');
        }

        if (!empty($cleanerData->getPurgeLines())) {
            $this->logger->info(str_repeat(' ', $normalPad)
                . 'Removed ' . count($cleanerData->getPurgeLines()) . ' subtitle blocks:');

            foreach ($cleanerData->getPurgeLines() as $line) {
                $this->generatePurgeReport($subtitleFile, $line, $options);
            }

        } else {
            $this->logger->verbose(str_repeat(' ', $normalPad)
                . 'Removed 0 subtitle blocks.');
        }

        if (!empty($cleanerData->getTrimmedLines())) {
            $this->logger->info(str_repeat(' ', $normalPad)
                . 'Removed the ad lines of ' . CountFormatter::withNoun(count($cleanerData->getTrimmedLines()), 'subtitle block', 'subtitle blocks') . ' and kept their dialogue:');
            foreach ($cleanerData->getTrimmedLines() as $line) {
                $this->logger->info(str_repeat(' ', $normalPad * 2) . ($line->getOriginalStartTime() ?? '')
                    . '  removed "' . str_replace("\n", ' / ', $line->getCleanerData()->getRemovedRows())
                    . '", kept "' . str_replace("\n", ' / ', $line->getText()) . '"');
            }
        }

        if (!empty($cleanerData->getWhitelistLines())) {
            $this->generateWarnReport($subtitleFile, 'WHITELIST');
        } elseif (!empty($cleanerData->getAlwaysWarnLines())) {
            $this->generateWarnReport($subtitleFile, 'ALWAYS_WARN');
        } elseif (!empty($cleanerData->getWarnLines())) {
            $this->generateWarnReport($subtitleFile);
        }

        $this->logger->verbose(PHP_EOL . '[---------------------------------------------------------------------------------]');
    }

    private function generatePurgeReport(SubtitleFile $subtitleFile, SubtitleLine $line, SubtitleCleaningOptions $options): void
    {
        $purgePad = 18;
        $relatedPad = 18;
        $report = '';

        // Context is only context if it is not itself an ad, so the neighbors are held to
        // the same threshold that condemned this line.
        $prevLine = $subtitleFile->getOriginalLines()[$line->getOriginalIndex() - 2] ?? null;
        if ($prevLine !== null && $prevLine->getCleanerData()->getRegexMatches() >= $options->purgeThreshold) {
            $prevLine = null;
        }

        $nextLine = $subtitleFile->getOriginalLines()[$line->getOriginalIndex()] ?? null;
        if ($nextLine !== null && $nextLine->getCleanerData()->getRegexMatches() >= $options->purgeThreshold) {
            $nextLine = null;
        }

        if ($prevLine) {
            $report .= $this->displayUtils->color('dark gray');
            $report .= str_repeat(' ', $relatedPad) . '[--------- Line Before ----------]' . PHP_EOL;
            $report .= str_repeat(' ', $relatedPad)
                . str_replace(PHP_EOL, PHP_EOL . str_repeat(' ', $relatedPad), mb_trim($prevLine->getText())) . PHP_EOL;
            $report .= PHP_EOL;
            $report .= $this->displayUtils->colorReset();
        }

        $color = 'dark gray';
        $report .= $this->displayUtils->color($color);
        $report .= str_repeat(' ', $purgePad) . '[-------- ' . $this->displayUtils->color('red')
            . 'Removed Lines' . $this->displayUtils->color($color) . ' ---------]' . PHP_EOL;
        $report .= str_repeat(' ', $purgePad) . $line->getOriginalIndex() . '(' . $line->getIndex() . ')' . PHP_EOL;
        $report .= str_repeat(' ', $purgePad)
            . str_replace(PHP_EOL, PHP_EOL . str_repeat(' ', $purgePad), $this->colorizeBlock($line, $color, '')) . PHP_EOL;
        $report .= PHP_EOL;
        $report .= $this->displayUtils->color($color);
        if (!$nextLine) {
            $report .= str_repeat(' ', $purgePad) . '[---------------------------------]' . PHP_EOL;
        }
        $report .= $this->displayUtils->colorReset();

        if ($nextLine) {
            $report .= $this->displayUtils->color('dark gray');
            $report .= str_repeat(' ', $relatedPad) . '[--------- Line After ----------]' . PHP_EOL;
            $report .= str_repeat(' ', $relatedPad)
                . str_replace(PHP_EOL, PHP_EOL . str_repeat(' ', $relatedPad), mb_trim($nextLine->getText())) . PHP_EOL;
            $report .= PHP_EOL;
            $report .= str_repeat(' ', $relatedPad) . '[---------------------------------]' . PHP_EOL;
            $report .= $this->displayUtils->colorReset();
        }

        $this->logger->info($report);
    }

    private function generateWarnReport(SubtitleFile $subtitleFile, string $mode = ''): void
    {
        $normalPad = 4;
        $warningPad = 15;
        $warnCount = count($subtitleFile->getCleanerData()->getWarnLines());
        $alwaysWarnCount = count($subtitleFile->getCleanerData()->getAlwaysWarnLines());
        $whitelistCount = count($subtitleFile->getCleanerData()->getWhitelistLines());

        $report = str_repeat(' ', $normalPad)
            . 'Potential ads in ' . ($warnCount + $alwaysWarnCount + $whitelistCount)
            . ' subtitle lines. Verify these lines:' . PHP_EOL;

        $color = 'dark gray';

        if ($mode === 'ALWAYS_WARN') {
            $report .= $this->displayUtils->color($color) . str_repeat(' ', $warningPad)
                . '[------- ' . $this->displayUtils->color('yellow')
                . 'Always Warn Lines' . $this->displayUtils->color($color) . ' -------]' . PHP_EOL;
        } elseif ($mode === 'WHITELIST') {
            $report .= $this->displayUtils->color($color) . str_repeat(' ', $warningPad)
                . '[------- ' . $this->displayUtils->color('light green')
                . 'Whitelisted Lines' . $this->displayUtils->color($color) . ' -------]' . PHP_EOL;
        } else {
            $report .= $this->displayUtils->color($color) . str_repeat(' ', $warningPad)
                . '[--------- ' . $this->displayUtils->color('yellow')
                . 'Warning Lines' . $this->displayUtils->color($color) . ' ---------]' . PHP_EOL;
        }

        $warnLines = array_merge($subtitleFile->getCleanerData()->getWarnLines(), $subtitleFile->getCleanerData()->getAlwaysWarnLines(), $subtitleFile->getCleanerData()->getWhitelistLines());

        foreach ($warnLines as $block) {
            $report .= $this->displayUtils->color($color);
            $report .= str_repeat(' ', $warningPad) . $block->getIndex() . PHP_EOL;
            $report .= str_repeat(' ', $warningPad) . str_replace(PHP_EOL, PHP_EOL . str_repeat(' ', $warningPad), $this->colorizeBlock($block, $color, '')) . PHP_EOL . PHP_EOL;
        }
        $report .= $this->displayUtils->color($color);
        $report .= str_repeat(' ', $warningPad) . '[---------------------------------]' . PHP_EOL;
        $report .= $this->displayUtils->colorReset();

        $this->logger->info($report);
    }

    public function colorizeBlock(SubtitleLine $line, string $timeColor, string $textColor): string
    {
        $report = $this->displayUtils->color($timeColor) . $line->getOriginalStartTime() . ' --> ' . $line->getOriginalEndTime() . PHP_EOL;
        $report .= $this->displayUtils->color($textColor) . mb_trim($line->getText());
        return $report;
    }
}
