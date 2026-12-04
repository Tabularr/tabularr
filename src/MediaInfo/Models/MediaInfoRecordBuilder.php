<?php

declare(strict_types=1);

namespace App\MediaInfo\Models;

/**
 * Mutable builder for MediaInfoRecord.
 *
 * MediaInfoJsonParser and MediaInfoRepository use it to accumulate the general track and the
 * per-type track lists before constructing the immutable MediaInfoRecord aggregate.
 */
final class MediaInfoRecordBuilder
{
    public ?MediaInfoGeneral $general = null;

    public ?MediaInfoMusic $music = null;

    /** @var array<int, MediaInfoVideo> */
    public array $videoTracks = [];

    /** @var array<int, MediaInfoAudio> */
    public array $audioTracks = [];

    /** @var array<int, MediaInfoText> */
    public array $textTracks = [];

    public function setGeneral(?MediaInfoGeneral $general): self
    {
        $this->general = $general;
        return $this;
    }

    public function setMusic(?MediaInfoMusic $music): self
    {
        $this->music = $music;
        return $this;
    }

    /** @param array<int, MediaInfoVideo> $tracks */
    public function setVideoTracks(array $tracks): self
    {
        $this->videoTracks = $tracks;
        return $this;
    }

    /** @param array<int, MediaInfoAudio> $tracks */
    public function setAudioTracks(array $tracks): self
    {
        $this->audioTracks = $tracks;
        return $this;
    }

    /** @param array<int, MediaInfoText> $tracks */
    public function setTextTracks(array $tracks): self
    {
        $this->textTracks = $tracks;
        return $this;
    }

    public function addVideoTrack(MediaInfoVideo $track): self
    {
        $this->videoTracks[] = $track;
        return $this;
    }

    public function addAudioTrack(MediaInfoAudio $track): self
    {
        $this->audioTracks[] = $track;
        return $this;
    }

    public function addTextTrack(MediaInfoText $track): self
    {
        $this->textTracks[] = $track;
        return $this;
    }

    public function build(): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general    : $this->general,
            videoTracks: $this->videoTracks,
            audioTracks: $this->audioTracks,
            textTracks : $this->textTracks,
            music      : $this->music,
        );
    }
}
