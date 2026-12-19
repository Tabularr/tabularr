<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\NameMark;
use App\Library\Files\TrashCopyRole;
use App\Web\Config\Icon;

/**
 * What a backup copy's role is called, for the task monitor's Files menu and Settings, Trash. A
 * role with no entry, such as a later version's, reads as a backup copy and never as its key.
 */
final class TrashCopyRoleVocabulary
{
    /** @return array{label: string, icon: string, explanation: string} */
    public static function of(string $role): array
    {
        return match ($role) {
            TrashCopyRole::ORIGINAL => [
                'label' => 'Original file',
                'icon' => 'fa-solid fa-file',
                'explanation' => 'The version a task replaced, recorded before the file kept its own trash record.',
            ],
            TrashCopyRole::EXTRACTED_SUBTITLE => [
                'label' => 'Extracted subtitle',
                'icon' => Icon::ExtractedSubtitle->classes(),
                'explanation' => 'A subtitle track as a task took it out of the file, before any change.',
            ],
            TrashCopyRole::CLEANED_SUBTITLE => [
                'label' => 'Cleaned subtitle',
                'icon' => 'fa-solid fa-broom',
                'explanation' => 'A subtitle track after a task cleaned it.',
            ],
            TrashCopyRole::CONVERTED_SUBTITLE => [
                'label' => 'Converted subtitle',
                'icon' => 'fa-solid fa-rotate',
                'explanation' => 'A subtitle track after a task converted it to another format.',
            ],
            TrashCopyRole::ORIGINAL_SUBTITLE => [
                'label' => 'Original subtitle',
                'icon' => Icon::ExtractedSubtitle->classes(),
                'explanation' => 'A subtitle as it was before a task changed it.',
            ],
            TrashCopyRole::FIXED_AUDIO => [
                'label' => 'Fixed audio',
                'icon' => Icon::TrackAudio->classes(),
                'explanation' => 'An audio track after a task repaired it.',
            ],
            TrashCopyRole::REPLACED => [
                'label' => 'Replaced file',
                'icon' => 'fa-solid fa-file-circle-xmark',
                'explanation' => 'A file that stood where a task or a restore needed to write.',
            ],
            TrashCopyRole::REJECTED => [
                'label' => 'Rejected output',
                'icon' => 'fa-solid fa-file-circle-minus',
                'explanation' => NameMark::fromStars('A staged output you rejected in *Staged Files*.'),
            ],
            TrashCopyRole::FAILED_OUTPUT => [
                'label' => 'Failed output',
                'icon' => 'fa-solid fa-file-circle-exclamation',
                'explanation' => "An output that failed a task's checks, so the original stayed in place.",
            ],
            TrashCopyRole::TRASHED => [
                'label' => 'Trashed file',
                'icon' => Icon::DeleteItem->classes(),
                'explanation' => 'A file a task moved to the trash before it stopped, recorded once it ended.',
            ],
            TrashCopyRole::TRASHED_WITH => [
                'label' => 'Trashed with a file',
                'icon' => Icon::DeleteItem->classes(),
                'explanation' => 'A file that went to the trash with the video or audio file it belongs to. Restoring that file puts this one back.',
            ],
            TrashCopyRole::UNFINISHED => [
                'label' => 'Unfinished move',
                'icon' => 'fa-solid fa-clone',
                'explanation' => 'A copy a task left in the trash when it stopped during the move. The file itself stayed in place.',
            ],
            TrashCopyRole::FOUND => [
                'label' => 'Found in the trash',
                'icon' => Icon::TaskCategoryFind->classes(),
                'explanation' => 'A file that was in the trash with no record, kept when it was found.',
            ],
            default => ['label' => 'Backup copy', 'icon' => 'fa-solid fa-file', 'explanation' => 'A copy a task kept.'],
        };
    }
}
