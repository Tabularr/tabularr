<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

use App\Core\Files\TempDirectoryNames;

class SubtitleFile
{
    private string $realPath;
    private string $dirName;
    private string $baseName;
    private string $fileName;
    private string $extension;

    private string $contents = '';
    /** @var SubtitleLine[] $lines */
    private array $lines = [];
    /** @var SubtitleLine[] $originalLines */
    private array $originalLines = [];
    private string $eventHeader = '';
    /**
     * The rows of an ASS file's [Events] that are neither an event nor its `Format:`, such as
     * a `;` note, keyed by the original index of the event that follows them.
     *
     * @var array<int, list<string>>
     */
    private array $eventNotes = [];

    private string $header = '';
    private string $footer = '';
    private bool $modified = false;
    /** @var list<SubtitleChangeReason> */
    private array $changeReasons = [];


    public function __construct(
        string                  $realPath,
        private readonly SubtitleCleanerFileData $cleanerData,
    ) {
        $this->updateFilePath($realPath);
    }


    /**
     * @param string $realPath
     * @return void
     */
    public function updateFilePath(string $realPath): void
    {
        $this->realPath = $realPath;
        $pathInfo = pathinfo($this->realPath);
        // A file that waits for its place is named for its format before its waiting ending.
        $named = pathinfo(TempDirectoryNames::withoutWaitingEnding($this->realPath));
        $this->dirName = (string) ($pathInfo['dirname'] ?? '');
        $this->baseName = $pathInfo['basename'];
        $this->fileName = $named['filename'];
        $this->extension = strtolower($named['extension'] ?? '');
    }

    public function getCleanerData(): SubtitleCleanerFileData
    {
        return $this->cleanerData;
    }

    public function getRealPath(): string
    {
        return $this->realPath;
    }

    public function getDirName(): string
    {
        return $this->dirName;
    }

    public function getBaseName(): string
    {
        return $this->baseName;
    }

    public function getFileName(): string
    {
        return $this->fileName;
    }

    public function getExtension(): string
    {
        return $this->extension;
    }

    public function getContents(): string
    {
        return $this->contents;
    }

    public function setContents(string $contents): void
    {
        $this->contents = $contents;
    }

    /**
     * @return SubtitleLine[]
     */
    public function getLines(): array
    {
        return $this->lines;
    }

    /**
     * @param SubtitleLine[] $lines
     */
    public function setLines(array $lines): void
    {
        $this->lines = $lines;
    }

    public function addLine(SubtitleLine $line): void
    {
        $this->lines[] = $line;
    }

    public function removeLine(SubtitleLine $line): void
    {
        $index = array_search($line, $this->lines, true);
        if ($index !== false) {
            unset($this->lines[$index]);
            $this->lines = array_values($this->lines);
        }
    }

    /**
     * @return SubtitleLine[]
     */
    public function getOriginalLines(): array
    {
        return $this->originalLines;
    }

    /**
     * @param SubtitleLine[] $originalLines
     */
    public function setOriginalLines(array $originalLines): void
    {
        $this->originalLines = $originalLines;
    }

    public function getEventHeader(): string
    {
        return $this->eventHeader;
    }

    public function setEventHeader(string $eventHeader): void
    {
        $this->eventHeader = $eventHeader;
    }

    /** @return array<int, list<string>> */
    public function getEventNotes(): array
    {
        return $this->eventNotes;
    }

    /** @param array<int, list<string>> $eventNotes */
    public function setEventNotes(array $eventNotes): void
    {
        $this->eventNotes = $eventNotes;
    }

    public function getHeader(): string
    {
        return $this->header;
    }

    public function setHeader(string $header): void
    {
        $this->header = $header;
    }

    public function getFooter(): string
    {
        return $this->footer;
    }

    public function setFooter(string $footer): void
    {
        $this->footer = $footer;
    }

    public function isModified(): bool
    {
        return $this->modified;
    }

    /**
     * Record a change and why it was made.
     *
     * The reason is what the run reports, so every step that edits the file names its own.
     * A reason already recorded is not repeated, so one pass that corrects a hundred cues
     * puts "cue text corrected" in the summary once.
     */
    public function markModified(SubtitleChangeReason $reason): void
    {
        $this->modified = true;
        if (!in_array($reason, $this->changeReasons, true)) {
            $this->changeReasons[] = $reason;
        }
    }

    /**
     * Every reason recorded so far, in the order the changes were made.
     *
     * @return list<SubtitleChangeReason>
     */
    public function getChangeReasons(): array
    {
        return $this->changeReasons;
    }

    /**
     * True when at least one change is more than normalization.
     *
     * The cleaner asks this rather than {@see isModified()}, because a file that only
     * needed LF endings and no byte order mark is not a file that needs cleaning.
     */
    public function hasSubstantiveChange(): bool
    {
        foreach ($this->changeReasons as $reason) {
            if (!$reason->isNormalization()) {
                return true;
            }
        }

        return false;
    }
}
