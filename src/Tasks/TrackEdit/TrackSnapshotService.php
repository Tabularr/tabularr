<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaInfo\Display\ServiceKind;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\Tasks\TrackEdit\Compiler\TrackCompilationWarning;

/**
 * Builds the immutable source values interactive and automated track editing read.
 *
 * Every value comes from the stored MediaInfo record. Opening or compiling a preview never
 * inspects the source file and never invokes a container probe. A flag the record's MediaInfo
 * cannot report reads as unknown, as {@see ServiceKind::reportsTrackFlags()} decides.
 */
final class TrackSnapshotService
{
    public function __construct(
        private readonly TrackLanguageNormalizer $languageNormalizer,
    ) {}

    /**
     * Build one snapshot from a database-hydrated MediaInfo record.
     *
     * @return Result<TrackFileSnapshot>
     */
    public function fromMediaInfo(
        MediaInfoRecord $record,
        int $mediaFileId,
        string $path,
        string $container,
        ?string $originalLanguage = null,
    ): Result {
        $warnings = [];
        $tracks = [];
        $flagsReported = ServiceKind::reportsTrackFlags($record->general?->mediainfoVersion, $container);
        foreach ($record->videoTracks as $index => $track) {
            $tracks[] = $this->video($track, $index, $flagsReported, $warnings);
        }
        foreach ($record->audioTracks as $index => $track) {
            $tracks[] = $this->audio($track, $index, $flagsReported, $warnings);
        }
        foreach ($record->textTracks as $index => $track) {
            $tracks[] = $this->text($track, $index, $flagsReported, $warnings);
        }
        if ($tracks === []) {
            return Result::invalidMetadataFailure('MediaInfo contains no streams.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        usort($tracks, static fn(TrackSnapshot $left, TrackSnapshot $right): int => $left->streamOrder <=> $right->streamOrder);
        return Result::successWithObject(TrackFileSnapshotFactory::create(
            $mediaFileId,
            $path,
            strtolower(trim($container)),
            $this->originalLanguage($record, $originalLanguage),
            $tracks,
            array_values(array_unique($warnings, SORT_REGULAR)),
        ), 'MediaInfo snapshot built.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @param list<TrackCompilationWarning> $warnings */
    private function video(MediaInfoVideo $track, int $index, bool $flagsReported, array &$warnings): TrackSnapshot
    {
        $order = $this->order($track->streamOrder, $track->trackId, $index, $warnings);
        // The video table has no service kind column, so the parser keeps it in misc.
        $serviceKind = Cast::toStringOrNull($track->misc['ServiceKind'] ?? null);
        return TrackSnapshotFactory::create($this->nullableString($track->uniqueId), StreamKind::Video, $order, $track->streamKindOrder ?? $index, $this->language($track->languageNormalized ?? $track->language), Cast::toString($track->language ?? ''), Cast::toString($track->title ?? ''), Cast::toString($track->format ?? ''), null, '', Cast::toString($serviceKind ?? ''), $this->flags($track->default, $track->forced, $serviceKind, $flagsReported), formatCommercial: null, bitRate: null, samplingRate: null, bitDepth: $track->bitDepth, height: $track->height, hdrFormat: $this->nullableString($track->hdrFormat), duration: $track->duration, width: $track->width, frameRate: $track->frameRate);
    }

    /** @param list<TrackCompilationWarning> $warnings */
    private function audio(MediaInfoAudio $track, int $index, bool $flagsReported, array &$warnings): TrackSnapshot
    {
        $order = $this->order($track->streamOrder, $track->trackId, $index, $warnings);
        return TrackSnapshotFactory::create($this->nullableString($track->uniqueId), StreamKind::Audio, $order, $track->streamKindOrder ?? $index, $this->language($track->languageNormalized ?? $track->language), Cast::toString($track->language ?? ''), Cast::toString($track->title ?? ''), Cast::toString($track->format ?? ''), $track->channels, Cast::toString($track->channelLayout ?? ''), Cast::toString($track->serviceKind ?? ''), $this->flags($track->default, $track->forced, $track->serviceKind, $flagsReported), formatCommercial: $this->nullableString($track->formatCommercialIfAny), bitRate: $track->bitRate, samplingRate: $track->samplingRate, bitDepth: $track->bitDepth, height: null, hdrFormat: null, formatProfile: $this->nullableString($track->formatProfile));
    }

    /** @param list<TrackCompilationWarning> $warnings */
    private function text(MediaInfoText $track, int $index, bool $flagsReported, array &$warnings): TrackSnapshot
    {
        $order = $this->order($track->streamOrder, $track->trackId, $index, $warnings);
        return TrackSnapshotFactory::create($this->nullableString($track->uniqueId), StreamKind::Text, $order, $track->streamKindOrder ?? $index, $this->language($track->languageNormalized ?? $track->language), Cast::toString($track->language ?? ''), Cast::toString($track->title ?? ''), Cast::toString($track->format ?? ''), null, '', Cast::toString($track->serviceKind ?? ''), $this->flags($track->default, $track->forced, $track->serviceKind, $flagsReported), cueCount: $track->elementCount, duration: $track->duration, codecId: $track->codecId);
    }

    /**
     * @return array<string,TrackFlagState>
     */
    private function flags(?bool $default, ?bool $forced, ?string $serviceKind, bool $flagsReported): array
    {
        return [
            'default' => TrackFlagState::fromNullable($default),
            'forced' => TrackFlagState::fromNullable($forced),
            // MediaInfo JSON does not expose the Matroska enabled flag. A track is almost
            // always enabled in practice, so the read model uses true while still allowing
            // an explicit Off edit at execution.
            'enabled' => TrackFlagState::KnownTrue,
            'hearing_impaired' => $this->serviceKindFlag($serviceKind, 'HI', $flagsReported),
            'visual_impaired' => $this->serviceKindFlag($serviceKind, 'VI', $flagsReported),
            'commentary' => $this->serviceKindFlag($serviceKind, 'C', $flagsReported),
            'original' => $this->serviceKindFlag($serviceKind, 'O', $flagsReported),
        ];
    }

    /** A listed abbreviation is on, and a missing one is off only when the record reports the flags. */
    private function serviceKindFlag(?string $serviceKind, string $abbreviation, bool $flagsReported): TrackFlagState
    {
        if (ServiceKind::contains($serviceKind, $abbreviation)) {
            return TrackFlagState::KnownTrue;
        }

        return $flagsReported ? TrackFlagState::KnownFalse : TrackFlagState::Unknown;
    }

    /** @param list<TrackCompilationWarning> $warnings */
    private function order(?int $streamOrder, ?int $trackId, int $index, array &$warnings): int
    {
        if ($streamOrder !== null && $streamOrder >= 0) {
            return $streamOrder;
        }
        if ($trackId !== null && $trackId >= 0) {
            $warnings[] = TrackCompilationWarning::StreamOrderTrackId;
            return $trackId;
        }
        $warnings[] = TrackCompilationWarning::StreamOrderPosition;
        return $index;
    }

    /**
     * The title's original language as a lowercase ISO 639-1 code, or `und` when none is on
     * record. The stored value is a name such as `Tagalog`, and a code is accepted too.
     */
    private function originalLanguage(MediaInfoRecord $record, ?string $value): string
    {
        $candidate = $value;
        if ($candidate === null && $record->general !== null) {
            $candidate = Cast::toStringOrNull($record->general->extra['original_language'] ?? null);
        }
        return $this->languageNormalizer->normalize($candidate) ?? 'und';
    }

    private function language(?string $value): string
    {
        $language = strtolower(trim((string) $value));
        return preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $language) === 1 ? $language : 'und';
    }

    private function nullableString(?string $value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }
}
