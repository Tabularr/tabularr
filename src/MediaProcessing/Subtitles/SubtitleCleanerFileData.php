<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

class SubtitleCleanerFileData
{
    /** @var list<SubtitleLine> */
    private array $purgeLines = [];
    /** @var list<SubtitleLine> */
    private array $warnLines = [];
    /** @var list<SubtitleLine> */
    private array $alwaysWarnLines = [];
    /** @var list<SubtitleLine> */
    private array $whitelistLines = [];
    /** @var list<SubtitleLine> */
    private array $trimmedLines = [];
    /** @var list<SubtitleLine> */
    private array $thresholdRemovals = [];


    public function addPurgeBlock(SubtitleLine $line): void
    {
        $this->purgeLines[] = $line;
    }

    /** @return list<SubtitleLine> */
    public function getPurgeLines(): array
    {
        return $this->purgeLines;
    }

    public function addWarnLine(SubtitleLine $line): void
    {
        $this->warnLines[] = $line;
    }

    /** @return list<SubtitleLine> */
    public function getWarnLines(): array
    {
        return $this->warnLines;
    }

    public function addAlwaysWarnLine(SubtitleLine $line): void
    {
        $this->alwaysWarnLines[] = $line;
    }

    /** @return list<SubtitleLine> */
    public function getAlwaysWarnLines(): array
    {
        return $this->alwaysWarnLines;
    }

    public function addWhitelistLine(SubtitleLine $line): void
    {
        $this->whitelistLines[] = $line;
    }

    /** @return list<SubtitleLine> */
    public function getWhitelistLines(): array
    {
        return $this->whitelistLines;
    }

    /** Records an ad cue that keeps its rows of dialogue and loses only its ad rows. */
    public function addTrimmedLine(SubtitleLine $line, string $keptText): void
    {
        $removed = array_diff(explode("\n", $line->getText()), explode("\n", $keptText));
        $line->getCleanerData()->setKeptText($keptText, implode("\n", $removed));
        $this->trimmedLines[] = $line;
    }

    /** @return list<SubtitleLine> */
    public function getTrimmedLines(): array
    {
        return $this->trimmedLines;
    }

    /**
     * Records a cue the patterns removed with a score of exactly the Removal Score Threshold, the
     * closest call the cleaner makes, which Wait When Unsure holds for a look. The cue is also a
     * purge line.
     */
    public function addThresholdRemoval(SubtitleLine $line): void
    {
        $this->thresholdRemovals[] = $line;
    }

    /** @return list<SubtitleLine> */
    public function getThresholdRemovals(): array
    {
        return $this->thresholdRemovals;
    }
}
