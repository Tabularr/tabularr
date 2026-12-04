<?php

declare(strict_types=1);

namespace App\MediaProcessing\Audio\Models;

class AudioTrack
{
    private int $id = 0;
    private string $codec = '';
    private string $codecId = '';
    private string $bitrate = '';
    private string $channels = '';
    private string $language = '';
    private string $title = '';
    private bool $default = false;
    private bool $forced = false;
    private bool $enabled = true;
    private bool $commentary = false;
    private bool $hearingImpaired = false;
    private bool $visualImpaired = false;
    private bool $textDescriptions = false;
    private ?bool $original = null;
    private float $delay = 0.0;
    private float $keptDelay = 0.0;
    private string $extension = '';
    private string $encoder = '';
    private AudioFile $audioFile;

    public function getId(): int
    {
        return $this->id;
    }

    public function setId(int $id): void
    {
        $this->id = $id;
    }

    public function getCodec(): string
    {
        return $this->codec;
    }

    public function setCodec(string $codec): void
    {
        $this->codec = $codec;
    }

    public function getCodecId(): string
    {
        return $this->codecId;
    }

    public function setCodecId(string $codecId): void
    {
        $this->codecId = $codecId;
    }

    public function getBitrate(): string
    {
        return $this->bitrate;
    }

    public function setBitrate(string $bitrate): void
    {
        $this->bitrate = $bitrate;
    }

    public function getChannels(): string
    {
        return $this->channels;
    }

    public function setChannels(string $channels): void
    {
        $this->channels = $channels;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function setLanguage(string $language): void
    {
        $this->language = $language;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function isDefault(): bool
    {
        return $this->default;
    }

    public function setDefault(bool $default): void
    {
        $this->default = $default;
    }

    public function isForced(): bool
    {
        return $this->forced;
    }

    public function setForced(bool $forced): void
    {
        $this->forced = $forced;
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

    public function isVisualImpaired(): bool
    {
        return $this->visualImpaired;
    }

    public function setVisualImpaired(bool $visualImpaired): void
    {
        $this->visualImpaired = $visualImpaired;
    }

    public function hasTextDescriptions(): bool
    {
        return $this->textDescriptions;
    }

    public function setTextDescriptions(bool $textDescriptions): void
    {
        $this->textDescriptions = $textDescriptions;
    }

    /** Null for a track that does not say whether it is in the original language. A false one is a dub. */
    public function isOriginal(): ?bool
    {
        return $this->original;
    }

    public function setOriginal(?bool $original): void
    {
        $this->original = $original;
    }

    public function getDelay(): float
    {
        return $this->delay;
    }

    public function setDelay(float $delay): void
    {
        $this->delay = $delay;
    }

    /** The delay in seconds that the track keeps, because it is too small to be fixed. */
    public function getKeptDelay(): float
    {
        return $this->keptDelay;
    }

    public function setKeptDelay(float $keptDelay): void
    {
        $this->keptDelay = $keptDelay;
    }

    public function getExtension(): string
    {
        return $this->extension;
    }

    public function setExtension(string $extension): void
    {
        $this->extension = $extension;
    }

    public function getAudioFile(): AudioFile
    {
        return $this->audioFile;
    }

    public function setAudioFile(AudioFile $audioFile): void
    {
        $this->audioFile = $audioFile;
    }

    public function getEncoder(): string
    {
        return $this->encoder;
    }

    public function setEncoder(string $encoder): void
    {
        $this->encoder = $encoder;
    }
}
