<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;

/**
 * Scores each cue against the regex profile, a number of points for each kind of match.
 *
 * Ported from subcleaner by KBlixt (https://github.com/KBlixt/subcleaner), MIT licensed, whose
 * regex scoring it began as.
 * THIRD-PARTY-NOTICES.txt carries its notice.
 */
class SubtitleRegexCleaner
{
    /**
     * Scores every line against the profile's categories the options leave on.
     *
     * @param SubtitleCleaningOptions|null $options How aggressive to be, taking the defaults when omitted.
     * @return Result<null>
     */
    public function runRegexCleaner(SubtitleFile $subtitleFile, SubtitleRegexProfile $profile, ?SubtitleCleaningOptions $options = null): Result
    {
        $options ??= new SubtitleCleaningOptions();
        if (empty($subtitleFile->getLines())) {
            return Result::invalidArgumentFailure("RegexCleaner: No lines to process.", LogLevel::Error);
        }
        if ($profile->isEmpty()) {
            return Result::invalidArgumentFailure("RegexCleaner: No regex config found.", LogLevel::Error);
        }

        $disabled = $options->disabledRegexCategories;
        $purge = $profile->patterns(SubtitleRegexKind::Purge, $disabled);
        $warning = $profile->patterns(SubtitleRegexKind::Warning, $disabled);
        $alwaysWarn = $profile->patterns(SubtitleRegexKind::AlwaysWarn, $disabled);
        $whitelist = $profile->patterns(SubtitleRegexKind::Whitelist, $disabled);

        // Ads sit at the head of the file, so an early opening line starts out suspicious
        // even before a regex looks at it.
        $firstLine = $subtitleFile->getLines()[0];
        if ($firstLine->getStartTime() < $options->openingGraceSeconds) {
            $firstLine->getCleanerData()->setRegexMatches(1);
        }

        foreach ($subtitleFile->getLines() as $line) {
            $this->applyRegex($line, $purge, 3, $subtitleFile->getExtension());
            $this->applyRegex($line, $warning, 1, $subtitleFile->getExtension());
            $this->applyRegex($line, $alwaysWarn, 1, $subtitleFile->getExtension(), 'ALWAYS_WARN');
            $this->applyRegex($line, $whitelist, 1, $subtitleFile->getExtension(), 'WHITELIST');
            if ($line->getCleanerData()->getRegexMatches() === 0) {
                $line->getCleanerData()->setRegexMatches(-1);
            }
            $this->scoreRows($line, [...$purge, ...$warning, ...$alwaysWarn], $subtitleFile->getExtension());
        }
        return Result::success();
    }

    /**
     * Records, for a cue of more than one row, whether each row matches an ad pattern on its
     * own, so the detector can keep a row of dialogue that shares a cue with an ad row.
     *
     * @param list<string> $patterns
     */
    private function scoreRows(SubtitleLine $line, array $patterns, string $extension): void
    {
        $rows = explode("\n", $line->getText());
        if (count($rows) < 2) {
            return;
        }
        $matches = [];
        foreach ($rows as $row) {
            $content = SubtitleFormat::fromExtension($extension)->parsedAs() === 'ass' ? (string) preg_replace('/\{.+?}/m', '', $row) : $row;
            $matched = false;
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $content) === 1) {
                    $matched = true;
                    break;
                }
            }
            $matches[] = $matched;
        }
        $line->getCleanerData()->setRowMatches($matches);
    }

    /**
     * @param SubtitleLine $subtitleLine
     * @param list<string> $regexList whole patterns, delimiters and flags included
     * @param int $punishment
     * @param string $extension
     * @param string $mode
     * @return void
     */
    private function applyRegex(
        SubtitleLine $subtitleLine,
        array        $regexList,
        int          $punishment,
        string       $extension,
        string       $mode = '',
    ): void {
        // The hyphen join runs first, on the raw text. Run after the newline collapse it
        // finds no "\n" left, so a cue wrapped mid-word as "sub-\ntitles" reads as
        // "sub- titles" and the pattern for "sub-titles" misses it.
        $joined = str_replace("-\n", "-", $subtitleLine->getText());
        $cleanContent = implode(" ", explode("\n", $joined));

        if (SubtitleFormat::fromExtension($extension)->parsedAs() === 'ass') {
            $cleanContent = preg_replace('/\{.+?}/m', '', $cleanContent);
        }

        $uniqueMatches = [];

        foreach ($regexList as $regex) {
            preg_match_all($regex, (string) $cleanContent, $matches);
            foreach ($matches[0] as $match) {
                $uniqueMatches[strtolower($match)] = true;
            }
        }

        if (!empty($uniqueMatches)) {
            if ($mode === 'ALWAYS_WARN') {
                $subtitleLine->getCleanerData()->setAlwaysWarnRegexMatches(
                    $subtitleLine->getCleanerData()->getAlwaysWarnRegexMatches() + $punishment,
                );
            } elseif ($mode === 'WHITELIST') {
                $subtitleLine->getCleanerData()->setWhitelistRegexMatches(
                    $subtitleLine->getCleanerData()->getWhitelistRegexMatches() + $punishment,
                );
            } else {
                $subtitleLine->getCleanerData()->setRegexMatches(
                    $subtitleLine->getCleanerData()->getRegexMatches() + $punishment * count($uniqueMatches),
                );
            }
        }
    }
}
