<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

class SubtitleLine
{
    private int $index = 0;
    private string $text = '';
    private ?float $startTime = null;
    private ?float $endTime = null;
    private int $originalIndex = 0;
    private ?string $originalStartTime = null;
    private ?string $originalEndTime = null;
    private string $style = '';
    private string $fullLine = '';

    public function __construct(
        private readonly SubtitleCleanerLineData $cleanerData,
    ) {}

    public function getCleanerData(): SubtitleCleanerLineData
    {
        return $this->cleanerData;
    }

    public function getIndex(): int
    {
        return $this->index;
    }

    public function setIndex(int $index): void
    {
        $this->index = $index;
    }

    public function getText(): string
    {
        return $this->text;
    }

    public function setText(string $text): void
    {
        $this->text = $text;
    }

    public function getStartTime(): ?float
    {
        return $this->startTime;
    }

    public function setStartTime(?float $startTime): void
    {
        $this->startTime = $startTime;
    }

    public function getEndTime(): ?float
    {
        return $this->endTime;
    }

    public function setEndTime(?float $endTime): void
    {
        $this->endTime = $endTime;
    }

    public function getOriginalIndex(): int
    {
        return $this->originalIndex;
    }

    public function setOriginalIndex(int $originalIndex): void
    {
        $this->originalIndex = $originalIndex;
    }

    public function getOriginalStartTime(): ?string
    {
        return $this->originalStartTime;
    }

    public function setOriginalStartTime(?string $originalStartTime): void
    {
        $this->originalStartTime = $originalStartTime;
    }

    public function getOriginalEndTime(): ?string
    {
        return $this->originalEndTime;
    }

    public function setOriginalEndTime(?string $originalEndTime): void
    {
        $this->originalEndTime = $originalEndTime;
    }

    public function getStyle(): string
    {
        return $this->style;
    }

    public function setStyle(string $style): void
    {
        $this->style = $style;
    }

    public function getFullLine(): string
    {
        return $this->fullLine;
    }

    public function setFullLine(string $fullLine): void
    {
        $this->fullLine = $fullLine;
    }
}
