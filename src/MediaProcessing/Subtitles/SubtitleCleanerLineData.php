<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrection;

class SubtitleCleanerLineData
{
    private int $regexMatches = 0;
    private int $alwaysWarnRegexMatches = 0;
    private int $whitelistRegexMatches = 0;
    private ?string $textBeforeCorrections = null;
    /** @var list<CueTextCorrection> */
    private array $corrections = [];
    /** @var list<bool> */
    private array $rowMatches = [];
    private ?string $keptText = null;
    private string $removedRows = '';

    /** Whether the correction pass has run on this line, whatever it changed. */
    public function isCorrected(): bool
    {
        return $this->textBeforeCorrections !== null;
    }

    /** @param list<CueTextCorrection> $applied */
    public function recordCorrections(string $textBefore, array $applied): void
    {
        $this->textBeforeCorrections = $textBefore;
        $this->corrections = $applied;
    }

    /** The text the parser read, or null before the correction pass. */
    public function getTextBeforeCorrections(): ?string
    {
        return $this->textBeforeCorrections;
    }

    /** @return list<CueTextCorrection> the corrections that changed this line's text */
    public function getCorrections(): array
    {
        return $this->corrections;
    }

    public function getRegexMatches(): int
    {
        return $this->regexMatches;
    }

    public function setRegexMatches(int $regexMatches): void
    {
        $this->regexMatches = $regexMatches;
    }

    public function getAlwaysWarnRegexMatches(): int
    {
        return $this->alwaysWarnRegexMatches;
    }

    public function setAlwaysWarnRegexMatches(int $matches): void
    {
        $this->alwaysWarnRegexMatches = $matches;
    }

    public function getWhitelistRegexMatches(): int
    {
        return $this->whitelistRegexMatches;
    }

    public function setWhitelistRegexMatches(int $matches): void
    {
        $this->whitelistRegexMatches = $matches;
    }

    /**
     * For a cue of more than one row, whether each row matches an ad pattern on its own, which
     * the detector reads to keep a row of dialogue beside an ad row. A cue of one row has none.
     *
     * @param list<bool> $matches
     */
    public function setRowMatches(array $matches): void
    {
        $this->rowMatches = $matches;
    }

    /** @return list<bool> */
    public function getRowMatches(): array
    {
        return $this->rowMatches;
    }

    /** Records the rows of dialogue an ad cue keeps, and the rows it loses, one per line. */
    public function setKeptText(string $text, string $removedRows): void
    {
        $this->keptText = $text;
        $this->removedRows = $removedRows;
    }

    /** The rows a trimmed cue loses, one per line, or '' for a cue that was not trimmed. */
    public function getRemovedRows(): string
    {
        return $this->removedRows;
    }

    /** The rows the cue keeps when the detector removed only its ad rows, or null. */
    public function getKeptText(): ?string
    {
        return $this->keptText;
    }
}
