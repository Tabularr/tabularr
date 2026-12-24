<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

use App\MediaProcessing\Subtitles\Dvd\DvdSubtitleStream;

class SubtitleTrack
{
    private int $id = 0;
    private string $encoding = '';
    private string $codecId = '';
    private bool $default = false;
    private bool $enabled = true;
    private bool $commentary = false;
    private bool $hearingImpaired = false;
    private bool $original = false;
    private bool $textDescriptions = false;
    private bool $visualImpaired = false;
    private bool $forced = false;
    private string $language = '';
    private string $languageIetf = '';
    private string $title = '';
    private string $bps = '0';
    private string $duration = '';
    private string $numberOfBytes = '0';
    private string $numberOfFrames = '0';
    private bool $textSubtitles = false;
    private string $uid = '';
    private ?int $streamOrder = null;
    private string $extension = '';
    private ?int $sourceKindOrder = null;
    private ?int $sourceKindCount = null;
    private ?int $fileTrackId = null;
    private ?DvdSubtitleStream $dvdStream = null;
    private string $dvdGap = '';
    private SubtitleFile $subtitleFile;

    // Getters.
    /** Preserves the original subtitle ordinal when an unsupported format is omitted. */
    public function setSourcePosition(int $order, int $count): void
    {
        $this->sourceKindOrder = $order;
        $this->sourceKindCount = $count;
    }

    public function getSourceKindOrder(): ?int
    {
        return $this->sourceKindOrder;
    }

    public function getSourceKindCount(): ?int
    {
        return $this->sourceKindCount;
    }

    /**
     * What a DVD's IFO file says of a VobSub track of a VOB file, or null for any other track and
     * where no IFO file that fits is beside the VOB.
     */
    public function getDvdStream(): ?DvdSubtitleStream
    {
        return $this->dvdStream;
    }

    public function setDvdStream(DvdSubtitleStream $stream): void
    {
        $this->dvdStream = $stream;
    }

    /** Why the language and the colors of a VobSub track of a VOB file are not known, a sentence, or ''. */
    public function getDvdGap(): string
    {
        return $this->dvdGap;
    }

    public function setDvdGap(string $gap): void
    {
        $this->dvdGap = $gap;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function setId(int $id): void
    {
        $this->id = $id;
    }

    public function getEncoding(): string
    {
        return $this->encoding;
    }

    public function setEncoding(string $encoding): void
    {
        $this->encoding = $encoding;
    }

    public function getCodecId(): string
    {
        return $this->codecId;
    }

    public function setCodecId(string $codecId): void
    {
        $this->codecId = $codecId;
    }

    public function isDefault(): bool
    {
        return $this->default;
    }

    public function setDefault(bool $default): void
    {
        $this->default = $default;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    public function isCommentary(): bool
    {
        return $this->commentary;
    }

    public function setCommentary(bool $commentary): void
    {
        $this->commentary = $commentary;
    }

    public function isHearingImpaired(): bool
    {
        return $this->hearingImpaired;
    }

    public function setHearingImpaired(bool $hearingImpaired): void
    {
        $this->hearingImpaired = $hearingImpaired;
    }

    public function isOriginal(): bool
    {
        return $this->original;
    }

    public function setOriginal(bool $original): void
    {
        $this->original = $original;
    }

    public function hasTextDescriptions(): bool
    {
        return $this->textDescriptions;
    }

    public function setTextDescriptions(bool $textDescriptions): void
    {
        $this->textDescriptions = $textDescriptions;
    }

    public function isVisualImpaired(): bool
    {
        return $this->visualImpaired;
    }

    public function setVisualImpaired(bool $visualImpaired): void
    {
        $this->visualImpaired = $visualImpaired;
    }

    public function isForced(): bool
    {
        return $this->forced;
    }

    public function setForced(bool $forced): void
    {
        $this->forced = $forced;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function setLanguage(string $language): void
    {
        $this->language = $language;
    }

    /** The BCP-47 tag mkvmerge reports as `language_ietf`, such as `en-US`, or blank. */
    public function getLanguageIetf(): string
    {
        return $this->languageIetf;
    }

    public function setLanguageIetf(string $languageIetf): void
    {
        $this->languageIetf = $languageIetf;
    }

    /**
     * The tag a language selection is matched against: the IETF tag when there is one, so a
     * region survives, and the legacy code otherwise.
     */
    public function getLanguageTag(): string
    {
        return $this->languageIetf !== '' ? $this->languageIetf : $this->language;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function getBps(): string
    {
        return $this->bps;
    }

    public function setBps(string $bps): void
    {
        $this->bps = $bps;
    }

    public function getDuration(): string
    {
        return $this->duration;
    }

    public function setDuration(string $duration): void
    {
        $this->duration = $duration;
    }

    public function getNumberOfBytes(): string
    {
        return $this->numberOfBytes;
    }

    public function setNumberOfBytes(string $numberOfBytes): void
    {
        $this->numberOfBytes = $numberOfBytes;
    }

    public function getNumberOfFrames(): string
    {
        return $this->numberOfFrames;
    }

    public function setNumberOfFrames(string $numberOfFrames): void
    {
        $this->numberOfFrames = $numberOfFrames;
    }

    public function isTextSubtitles(): bool
    {
        return $this->textSubtitles;
    }

    public function setTextSubtitles(bool $textSubtitles): void
    {
        $this->textSubtitles = $textSubtitles;
    }

    public function getUid(): string
    {
        return $this->uid;
    }

    public function setUid(string $uid): void
    {
        $this->uid = $uid;
    }

    /**
     * The track's index among every track of the video, which is MediaInfo's `stream_order`
     * and mkvmerge's track id. A plan names a track by it. Null when the source did not say.
     */
    public function getStreamOrder(): ?int
    {
        return $this->streamOrder;
    }

    public function setStreamOrder(?int $streamOrder): void
    {
        $this->streamOrder = $streamOrder;
    }

    public function getExtension(): string
    {
        return $this->extension;
    }

    public function setExtension(string $extension): void
    {
        $this->extension = $extension;
    }

    /**
     * The ID mkvmerge gives this track in a subtitle file that holds several, such as a VobSub
     * index with a track for each of its languages, or null for the only track of its file.
     */
    public function getFileTrackId(): ?int
    {
        return $this->fileTrackId;
    }

    public function setFileTrackId(?int $fileTrackId): void
    {
        $this->fileTrackId = $fileTrackId;
    }

    public function getSubtitleFile(): SubtitleFile
    {
        return $this->subtitleFile;
    }

    public function setSubtitleFile(SubtitleFile $subtitleFile): void
    {
        $this->subtitleFile = $subtitleFile;
    }
}
