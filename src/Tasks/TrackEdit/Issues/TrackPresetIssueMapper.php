<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

use App\Tasks\TrackEdit\Compiler\TrackCompilationNoteCode;
use App\Tasks\TrackEdit\Compiler\TrackCompilationPreview;

/** Maps explicit compiler outcomes into the shared issue catalog. */
final class TrackPresetIssueMapper
{
    public static function noteCode(TrackCompilationNoteCode $code): TrackIssueCode
    {
        return match ($code) {
            TrackCompilationNoteCode::NoneMatchedKeptAll => TrackIssueCode::PresetNoneMatchedKeptAll,
            TrackCompilationNoteCode::NoneMatchedRemoved => TrackIssueCode::PresetNoneMatchedRemoved,
            TrackCompilationNoteCode::FileSkipped, TrackCompilationNoteCode::Mp4WithoutDefault, TrackCompilationNoteCode::MovCannotHold => TrackIssueCode::PresetFileSkipped,
            TrackCompilationNoteCode::OriginalLanguageUnknown => TrackIssueCode::OriginalLanguageUnknown,
            TrackCompilationNoteCode::NoDefaultMatch => TrackIssueCode::NoDefaultMatch,
            TrackCompilationNoteCode::MinimumKept => TrackIssueCode::PresetMinimumKept,
            TrackCompilationNoteCode::KeepListEmpty => TrackIssueCode::PresetKeepListEmpty,
            TrackCompilationNoteCode::MultipleDefaults => TrackIssueCode::CompetingDefaults,
        };
    }

    /** @return list<TrackIssue> */
    public static function preview(TrackCompilationPreview $preview): array
    {
        $issues = [];
        $sources = array_map(static fn(string $label): TrackIssueSource => new TrackIssueSource('preset', $label), $preview->presetLabels);
        if ($sources === []) {
            $sources[] = new TrackIssueSource('preset', 'This Preset');
        }
        foreach ($preview->notes as $note) {
            if ($note->code === TrackCompilationNoteCode::MultipleDefaults) {
                continue;
            }
            $issues[] = new TrackIssue(
                self::noteCode($note->code),
                $preview->mediaFileId,
                [],
                $note->message,
                new TrackIssueEvidence(['kind' => $note->kind?->value]),
                $sources,
                discriminator: $note->kind->value ?? '',
            );
        }
        foreach ($preview->warnings as $warning) {
            $issues[] = new TrackIssue(
                $warning->issueCode(),
                $preview->mediaFileId,
                [],
                $warning->message(),
                new TrackIssueEvidence(['warning' => $warning->value]),
                $sources,
                discriminator: $warning->value,
            );
        }
        return TrackIssueCollection::normalize($issues);
    }
}
