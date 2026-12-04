<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackEdit\TrackSnapshotFactory;
use App\Tasks\TrackEdit\TrackTitleResolver;

/** Resolves pending edits against immutable metadata without inventing source flags. */
final class TrackOutputProjectionFactory
{
    public static function source(TrackFileSnapshot $source): TrackOutputProjection
    {
        return new TrackOutputProjection($source, $source->tracks);
    }

    /** @param list<TrackCompiledStream> $tracks */
    public static function compiled(TrackFileSnapshot $source, array $tracks): TrackOutputProjection
    {
        $kept = array_values(array_filter($tracks, static fn(TrackCompiledStream $track): bool => !$track->removed));
        usort($kept, static fn(TrackCompiledStream $a, TrackCompiledStream $b): int => $a->outputOrder <=> $b->outputOrder);
        $effective = [];
        foreach ($kept as $track) {
            $flags = [];
            foreach ($track->source->flags as $name => $state) {
                $flags[$name] = TrackFlagState::fromNullable($track->projectedFlag($name));
            }
            $language = $track->language === $track->source->language ? $track->source->rawLanguage : $track->language;
            $effective[] = self::resolve($track->source, $language, $track->title, $flags);
        }
        return new TrackOutputProjection($source, $effective);
    }

    /** @return Result<TrackOutputProjection> */
    public static function entry(TrackFileSnapshot $source, TrackEditEntry $entry): Result
    {
        if ($source->mediaFileId !== $entry->mediaFileId) {
            return Result::invalidArgumentFailure('Plan target no longer matches the selected file.', LogLevel::Error);
        }
        $inventory = [];
        foreach ($source->tracks as $track) {
            if (isset($inventory[$track->streamOrder])) {
                return Result::invalidMetadataFailure('Current stream inventory has duplicate identities.');
            }
            $inventory[$track->streamOrder] = $track;
        }
        $effective = [];
        $seen = [];
        foreach ($entry->tracks as $spec) {
            $track = $inventory[$spec->sourceStreamOrder] ?? null;
            if ($track === null || $track->streamKind !== $spec->streamKind || isset($seen[$spec->sourceStreamOrder])
                || ($spec->uid !== null && $spec->uid !== '' && $spec->uid !== $track->uid)) {
                return Result::invalidArgumentFailure('Plan stream identity no longer matches the selected file.', LogLevel::Error);
            }
            $seen[$spec->sourceStreamOrder] = true;
            $flags = $track->flags;
            foreach ($spec->flags as $name => $edit) {
                if ($edit->value() !== null) {
                    $flags[$name] = TrackFlagState::fromNullable($edit->value());
                }
            }
            $title = TrackTitleResolver::resolve($spec->titleEdit, $track->title);
            $effective[] = self::resolve($track, $spec->languageEdit ?? $track->rawLanguage, $title, $flags);
        }
        return Result::successWithObject(new TrackOutputProjection($source, $effective));
    }

    /** @param array<string,TrackFlagState> $flags */
    private static function resolve(TrackSnapshot $source, string $language, string $title, array $flags): TrackSnapshot
    {
        return TrackSnapshotFactory::create(
            $source->uid,
            $source->streamKind,
            $source->streamOrder,
            $source->streamKindOrder,
            $language,
            $language,
            $title,
            $source->format,
            $source->channels,
            $source->channelLayout,
            $source->serviceKind,
            $flags,
            $source->formatCommercial,
            $source->bitRate,
            $source->samplingRate,
            $source->bitDepth,
            $source->height,
            $source->hdrFormat,
            $source->formatProfile,
            $source->cueCount,
            $source->duration,
        );
    }
}
