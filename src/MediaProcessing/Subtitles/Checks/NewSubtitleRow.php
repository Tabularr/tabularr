<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * The values {@see SubtitleCheckRepository} writes into one row of `media_new_subtitles`.
 *
 * `ignoredAt` survives every change but {@see unignored()} and {@see markedChecked()}, because
 * an ignored subtitle stays ignored when its file or its video changes, and only a person ends
 * the ignoring.
 */
final readonly class NewSubtitleRow
{
    public function __construct(
        public int $mediaItemId,
        public int $mediaFileId,
        public ?int $trackNumber,
        public string $subtitleHash,
        public NewSubtitleSource $source,
        public NewSubtitleReason $reason,
        public string $listedAt,
        public ?string $checkedAt,
        public ?int $checkId,
        public ?string $language = null,
        public ?string $ignoredAt = null,
    ) {}

    public static function of(NewSubtitle $row): self
    {
        return new self($row->mediaItemId, $row->mediaFileId, $row->trackNumber, $row->subtitleHash, $row->source, $row->reason, $row->listedAt, $row->checkedAt, $row->checkId, $row->language, $row->ignoredAt);
    }

    /** The same subtitle, found at another `media_files` row with this content. */
    public function at(int $mediaItemId, int $mediaFileId, string $subtitleHash): self
    {
        return new self($mediaItemId, $mediaFileId, $this->trackNumber, $subtitleHash, $this->source, $this->reason, $this->listedAt, $this->checkedAt, $this->checkId, $this->language, $this->ignoredAt);
    }

    /** The row with the language its subtitle names now, or null for none. */
    public function inLanguage(?string $language): self
    {
        return new self($this->mediaItemId, $this->mediaFileId, $this->trackNumber, $this->subtitleHash, $this->source, $this->reason, $this->listedAt, $this->checkedAt, $this->checkId, $language, $this->ignoredAt);
    }

    /** The row checked by this check at this time, still ignored when it was. */
    public function checked(int $checkId, string $checkedAt): self
    {
        return new self($this->mediaItemId, $this->mediaFileId, $this->trackNumber, $this->subtitleHash, $this->source, $this->reason, $this->listedAt, $checkedAt, $checkId, $this->language, $this->ignoredAt);
    }

    /** The row a person marked as checked, which ends any ignoring, because the latest choice wins. */
    public function markedChecked(int $checkId, string $checkedAt): self
    {
        return new self($this->mediaItemId, $this->mediaFileId, $this->trackNumber, $this->subtitleHash, $this->source, $this->reason, $this->listedAt, $checkedAt, $checkId, $this->language, null);
    }

    /**
     * A row that still waits, listed again from now on, as when its video changed, so the alerts
     * kept for it from before no longer hold and it is read again. It keeps the reason it waits
     * for, because nobody has checked it since, so a new subtitle is never said to have been
     * checked before, and an ignored row stays ignored.
     */
    public function listedAgain(string $now): self
    {
        return new self($this->mediaItemId, $this->mediaFileId, $this->trackNumber, $this->subtitleHash, $this->source, $this->reason, $now, null, null, $this->language, $this->ignoredAt);
    }

    /**
     * The row with its state and its check, listed from now on, as when Tabularr cut the video of a
     * checked subtitle, so the alerts kept for it from before no longer hold and it is read again.
     */
    public function readAgain(string $now): self
    {
        return new self($this->mediaItemId, $this->mediaFileId, $this->trackNumber, $this->subtitleHash, $this->source, $this->reason, $now, $this->checkedAt, $this->checkId, $this->language, $this->ignoredAt);
    }

    /**
     * The row back on the list from now on, for this reason. A row that already waits keeps the
     * reason it waits for, because nobody has checked it since, and an ignored row stays ignored.
     * A `$source` that wrote new content takes the row with the time it wrote it, because the
     * page names the source of a row with its time, as in "Bazarr downloaded it 3 minutes ago".
     */
    public function waiting(NewSubtitleReason $reason, string $now, ?NewSubtitleSource $source = null): self
    {
        if ($this->checkedAt === null) {
            return new self($this->mediaItemId, $this->mediaFileId, $this->trackNumber, $this->subtitleHash, $source ?? $this->source, $this->reason, $source === null ? $this->listedAt : $now, null, null, $this->language, $this->ignoredAt);
        }

        return new self($this->mediaItemId, $this->mediaFileId, $this->trackNumber, $this->subtitleHash, $source ?? $this->source, $reason, $now, null, null, $this->language, $this->ignoredAt);
    }

    /** The row a person ignored at this time, with no check, so Stop Ignoring puts it on Waiting. */
    public function ignored(string $now): self
    {
        return new self($this->mediaItemId, $this->mediaFileId, $this->trackNumber, $this->subtitleHash, $this->source, $this->reason, $this->listedAt, null, null, $this->language, $this->ignoredAt ?? $now);
    }

    /** The row whose ignoring a person stopped, which waits for a check. */
    public function unignored(): self
    {
        return new self($this->mediaItemId, $this->mediaFileId, $this->trackNumber, $this->subtitleHash, $this->source, $this->reason, $this->listedAt, null, null, $this->language, null);
    }
}
