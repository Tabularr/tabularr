<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;

/**
 * Turns each cue's score into a verdict: removed, trimmed to its rows of dialogue, flagged, or
 * kept, with the rules that condemn a cue by the removed cues around it.
 *
 * Ported from subcleaner by KBlixt (https://github.com/KBlixt/subcleaner), MIT licensed, whose
 * detectors and adjacency scoring it began as.
 * THIRD-PARTY-NOTICES.txt carries its notice.
 */
class SubtitleAdDetector
{
    /**
     * @param SubtitleFile $subtitleFile
     * @param SubtitleCleaningOptions|null $options How aggressive to be, taking the defaults when omitted.
     * @param array<string, 'keep'|'remove'> $lineOverrides
     */
    public function detect(SubtitleFile $subtitleFile, ?SubtitleCleaningOptions $options = null, array $lineOverrides = []): void
    {
        $options ??= new SubtitleCleaningOptions();
        $purgeThreshold = $options->purgeThreshold;
        $gap = $options->adBlockGapSeconds;

        $lines = $subtitleFile->getLines(); // Use getter

        $overrides = [];
        if ($lineOverrides !== []) {
            foreach ($lines as $line) {
                $override = $lineOverrides[CleanCueIdentity::forLine($line)] ?? null;
                if ($override !== null) {
                    $overrides[spl_object_id($line)] = $override;
                }
            }
        }

        // The person's own strings, matched once per cue. A string to keep wins over a string
        // to remove, because keeping a cue loses nothing.
        $byString = [];
        foreach ($lines as $line) {
            $text = SubtitleCleaningOptions::textForStrings($line->getText(), $subtitleFile->getExtension());
            if ($options->keeps($text)) {
                $byString[spl_object_id($line)] = 'keep';
            } elseif ($options->removes($text)) {
                $byString[spl_object_id($line)] = 'remove';
            }
        }

        // An ad cue whose rows of dialogue stay loses only its ad rows. It is decided here,
        // before the neighbors are judged, because a cue that keeps dialogue sits among
        // dialogue and condemns no cue beside it.
        $scoredAds = array_values(array_filter(
            $lines,
            static fn(SubtitleLine $line): bool => $line->getCleanerData()->getRegexMatches() >= $purgeThreshold,
        ));
        $repeats = DialogueRows::repeats($scoredAds);
        $keptText = [];
        foreach ($scoredAds as $line) {
            $kept = DialogueRows::keptText($line, $repeats);
            if ($kept !== null) {
                $keptText[spl_object_id($line)] = $kept;
            }
        }

        // A kept cue is one the user says is not an ad, so it no longer condemns its neighbors.
        $isAd = static fn(SubtitleLine $line): bool => $line->getCleanerData()->getRegexMatches() >= $purgeThreshold
            && !isset($keptText[spl_object_id($line)])
            && ($overrides[spl_object_id($line)] ?? null) !== 'keep'
            && ($byString[spl_object_id($line)] ?? null) !== 'keep';

        foreach ($lines as $index => $line) {
            $override = $overrides[spl_object_id($line)] ?? null;
            if ($override === 'keep') {
                $subtitleFile->getCleanerData()->addWhitelistLine($line);
                continue;
            }
            if ($override === 'remove') {
                $subtitleFile->getCleanerData()->addPurgeBlock($line);
                continue;
            }

            // The person's strings come before the shipped patterns, so a string to remove
            // takes a cue the keep list would keep, and a string to keep saves a cue a
            // removal pattern would remove.
            $stringChoice = $byString[spl_object_id($line)] ?? null;
            if ($stringChoice === 'keep') {
                $subtitleFile->getCleanerData()->addWhitelistLine($line);
                continue;
            }
            if ($stringChoice === 'remove') {
                $subtitleFile->getCleanerData()->addPurgeBlock($line);
                continue;
            }

            if ($line->getCleanerData()->getWhitelistRegexMatches() >= 1) {
                $subtitleFile->getCleanerData()->addWhitelistLine($line);
                continue;
            }

            if ($line->getCleanerData()->getRegexMatches() >= $purgeThreshold) {
                $kept = $keptText[spl_object_id($line)] ?? null;
                if ($kept !== null) {
                    $subtitleFile->getCleanerData()->addTrimmedLine($line, $kept);
                } else {
                    $subtitleFile->getCleanerData()->addPurgeBlock($line);
                    // A score of exactly the threshold is the cleaner's closest call.
                    if ($line->getCleanerData()->getRegexMatches() === $purgeThreshold) {
                        $subtitleFile->getCleanerData()->addThresholdRemoval($line);
                    }
                }
                continue;
            }

            $preLine = $lines[max($index - 1, 0)];
            $postLine = $lines[min($index + 1, count($lines) - 1)];

            if ($index === 0 && $isAd($postLine) && ($postLine->getStartTime() - $line->getEndTime()) < $gap) {
                $subtitleFile->getCleanerData()->addPurgeBlock($line);
                continue;
            }

            if ($index === count($lines) - 1 && $isAd($preLine) && ($line->getStartTime() - $preLine->getEndTime()) < $gap) {
                $subtitleFile->getCleanerData()->addPurgeBlock($line);
                continue;
            }

            if ($isAd($preLine) && $isAd($postLine)) {
                if (($postLine->getStartTime() - $line->getEndTime()) < $gap && ($line->getStartTime() - $preLine->getEndTime()) < $gap) {
                    $subtitleFile->getCleanerData()->addPurgeBlock($line);
                    continue;
                }
                $subtitleFile->getCleanerData()->addWarnLine($line);
                continue;
            }

            // The purge branch above already `continue`d, so this is reached only below the
            // threshold, and it moves with the threshold.
            if ($line->getCleanerData()->getRegexMatches() >= $options->warnThreshold()) {
                $subtitleFile->getCleanerData()->addWarnLine($line);
                continue;
            }

            if ($line->getCleanerData()->getAlwaysWarnRegexMatches() >= 1) {
                $subtitleFile->getCleanerData()->addAlwaysWarnLine($line);
            }
        }
    }

    /**
     * @param SubtitleFile $subtitleFile
     * @return void
     */
    public function removeAds(SubtitleFile $subtitleFile): void
    {
        foreach ($subtitleFile->getCleanerData()->getPurgelines() as $line) { // Use getter
            $subtitleFile->removeLine($line);
        }
        foreach ($subtitleFile->getCleanerData()->getTrimmedLines() as $line) {
            $line->setText($line->getCleanerData()->getKeptText() ?? $line->getText());
        }
        foreach ($subtitleFile->getLines() as $i => $block) {
            $block->setIndex($i + 1);
        }
    }
}
