<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;

/**
 * A text track inside a video, which is the only kind of subtitle that another subtitle of the
 * video may be compared with.
 *
 * {@see SubtitleComparisonService} compares with a value of this class and with nothing else, and
 * {@see of()} is the only way to make one. It answers null for a subtitle file beside the video,
 * because nobody knows whether another file is any good, so no such file can judge a subtitle. It
 * answers null for a track made of pictures too, whose lines have no text for a check against the
 * audio to read, and for a commentary, which does not write down what the video says.
 *
 * Being one is not enough to judge a subtitle's timing: the service uses only those that a check
 * against the audio found in sync for that.
 */
final readonly class SubtitleReferenceTrack
{
    private function __construct(public SubtitleSource $track) {}

    public static function of(SubtitleSource $source): ?self
    {
        return $source->isExternal() || $source->commentary || !$source->format->isText() ? null : new self($source);
    }

    /** The key Edit Tracks' analysis keeps the track under. */
    public function analysisKey(): string
    {
        return SubtitleComparisonRequest::trackKeyOf($this->track->uniqueId, $this->track->streamOrder ?? -1);
    }

    /** The key a kept comparison names the track by. */
    public function key(): string
    {
        return 'track:' . $this->analysisKey();
    }
}
