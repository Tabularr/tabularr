<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Library\Files\DeleteReason;
use App\Web\Config\Icon;

/**
 * The one place `media_files.deleted_reason` is turned into words a reader can use.
 *
 * It is not inline in a presenter, because {@see MediaHistoryPresenter} and the Settings
 * Trash page need the same answer for the same column. Two copies would be two
 * vocabularies, free to disagree about a reason that means the opposite of what it sounds
 * like, and one of them does. `processed` reads in the task dashboard as "attempted,
 * examined", in {@see \App\Web\Presenters\TaskResultPresenter}, while here it means the
 * file's content was rewritten and the original went to the trash. A known task's
 * change verb supplies the more specific label. Rendering
 * `ucfirst($reason)` puts that collision in front of the reader.
 *
 * The shape of an entry:
 *
 * - `key` is stable and drives color through the `.history-version--{key}` class, which
 *   covers live, moved, replaced, missing and removed. A new key needs new CSS, so reuse
 *   an existing one first.
 * - `label` is the word shown.
 * - `icon` is a Font Awesome class string.
 * - `explanation` is the one-sentence reason, used as a tooltip.
 *
 * Unrecognized free text, such as a row written before the typed vocabulary existed
 * holding "upgraded" or "replaced by conversion", falls through to a substring heuristic,
 * so a historical row still classifies rather than collapsing into "Removed".
 */
final class DeleteReasonVocabulary
{
    /**
     * The status of a version that is still on disk. Not a delete reason, but it shares
     * the shape and every caller needs it beside the others.
     *
     * @return array{key: string, label: string, icon: string, explanation: string}
     */
    public static function live(): array
    {
        return [
            'key' => 'live',
            'label' => 'Live',
            'icon' => Icon::LiveVersion->classes(),
            'explanation' => 'This is the version currently on disk.',
        ];
    }

    /**
     * @return array{key: string, label: string, icon: string, explanation: string}
     */
    public static function of(string $deletedReason, ?string $changeVerb = null): array
    {
        $reason = strtolower(trim($deletedReason));

        if (in_array($reason, [DeleteReason::TRASHED, DeleteReason::CONSUMED], true)
            && strtolower(trim($changeVerb ?? '')) === 'split') {
            return [
                'key' => 'replaced',
                'label' => 'Split',
                'icon' => 'fa-solid fa-arrows-split-up-and-left',
                'explanation' => 'This file was split into separate files; the original went to trash.',
            ];
        }

        if ($reason === DeleteReason::PROCESSED && $changeVerb !== null) {
            $verb = strtolower(trim($changeVerb));
            if ($verb !== '' && $verb !== 'modified' && $verb !== 'processed') {
                return [
                    'key' => 'replaced',
                    'label' => ucfirst($verb),
                    'icon' => 'fa-solid fa-rotate',
                    'explanation' => 'A task ' . $verb . ' this file and moved the original to trash.',
                ];
            }
        }

        $typed = self::typed();
        if (isset($typed[$reason])) {
            return $typed[$reason];
        }

        if (str_contains($reason, 'moved') || str_contains($reason, 'rename')) {
            return ['key' => 'moved', 'label' => 'Moved', 'icon' => 'fa-solid fa-arrow-right-arrow-left', 'explanation' => 'The file moved or was renamed, and the entry at the new path is the same version.'];
        }
        if (str_contains($reason, 'replace') || str_contains($reason, 'upgrade') || str_contains($reason, 'convert') || str_contains($reason, 'process') || str_contains($reason, 'consum')) {
            return ['key' => 'replaced', 'label' => 'Replaced', 'icon' => 'fa-solid fa-rotate', 'explanation' => 'A task rewrote this file and the rewritten copy took its place.'];
        }
        if (str_contains($reason, 'missing')) {
            return ['key' => 'missing', 'label' => 'Missing', 'icon' => Icon::MissingFromDisk->classes(), 'explanation' => 'A library scan found this path gone from disk.'];
        }

        return ['key' => 'removed', 'label' => 'Removed', 'icon' => 'fa-solid fa-circle-minus', 'explanation' => 'This version was dropped from the library without a recorded reason.'];
    }

    /**
     * The stored reason as a short phrase, which File History's Details view shows beside the
     * job number. Free text outside the typed vocabulary reads as its status label.
     */
    public static function reasonText(string $deletedReason): string
    {
        return DeleteReason::phrase($deletedReason) ?? self::of($deletedReason)['label'];
    }

    /**
     * Exact matches against the typed {@see DeleteReason} vocabulary, so a distinct
     * lifecycle reason reads distinctly rather than collapsing into a generic "Removed".
     * `consumed` means the source was split into successors, and `rolled_back`, `trashed`
     * and `duplicate_live_path` each say their own thing. Color keys are reused, so no new
     * CSS is needed, while labels and icons stay specific.
     *
     * @return array<string, array{key: string, label: string, icon: string, explanation: string}>
     */
    private static function typed(): array
    {
        return [
            DeleteReason::MOVED                 => ['key' => 'moved', 'label' => 'Moved', 'icon' => 'fa-solid fa-arrow-right-arrow-left', 'explanation' => 'The file moved to a different folder, and the entry at the new path is the same version.'],
            DeleteReason::RENAMED               => ['key' => 'moved', 'label' => 'Renamed', 'icon' => Icon::RenamedFile->classes(), 'explanation' => 'The file was renamed in the same folder, and the entry under the new name is the same version.'],
            DeleteReason::PROCESSED             => ['key' => 'replaced', 'label' => 'Replaced', 'icon' => 'fa-solid fa-rotate', 'explanation' => 'A task rewrote this file and the rewritten copy took its place; the original went to trash.'],
            DeleteReason::UPLOAD_REPLACED       => ['key' => 'replaced', 'label' => 'Replaced', 'icon' => Icon::Upload->classes(), 'explanation' => 'An upload replaced this file under the same name. The uploaded file is the next version.'],
            DeleteReason::CHANGED               => ['key' => 'replaced', 'label' => 'Changed', 'icon' => Icon::ChangedTo->classes(), 'explanation' => 'The file changed on disk at the same path. The entry with the new size and date is the next version.'],
            DeleteReason::CONSUMED              => ['key' => 'replaced', 'label' => 'Consumed', 'icon' => 'fa-solid fa-arrows-split-up-and-left', 'explanation' => 'This file was split into separate files, each of which now has its own history.'],
            DeleteReason::JOINED                => ['key' => 'replaced', 'label' => 'Joined', 'icon' => 'fa-solid fa-arrows-to-dot', 'explanation' => 'This file was joined with the other parts into one file, and it went to trash.'],
            DeleteReason::MISSING               => ['key' => 'missing', 'label' => 'Missing', 'icon' => Icon::MissingFromDisk->classes(), 'explanation' => 'A library scan found this path gone from disk. Nothing in Tabularr removed it.'],
            DeleteReason::ROLLED_BACK           => ['key' => 'removed', 'label' => 'Rolled back', 'icon' => Icon::RolledBack->classes(), 'explanation' => 'A change to this file was rolled back, so the replacement it had produced was discarded.'],
            DeleteReason::MEDIA_MANAGER_UPGRADED => ['key' => 'replaced', 'label' => 'Replaced by an upgrade', 'icon' => Icon::DeleteItem->classes(), 'explanation' => 'A media manager upgrade replaced this file after a task renamed it.'],
            DeleteReason::TRASHED               => ['key' => 'removed', 'label' => 'Trashed', 'icon' => Icon::DeleteItem->classes(), 'explanation' => 'A task moved this file to the trash folder. It has no successor.'],
            DeleteReason::FOLDER_TRASHED        => ['key' => 'removed', 'label' => 'Trashed', 'icon' => Icon::DeleteItem->classes(), 'explanation' => 'The whole folder was moved to trash, taking this file with it.'],
            DeleteReason::DUPLICATE_LIVE_PATH   => ['key' => 'removed', 'label' => 'Deduplicated', 'icon' => 'fa-solid fa-clone', 'explanation' => 'A second row existed for the same live path; this one was dropped as the duplicate.'],
            DeleteReason::LIBRARY_DELETED       => ['key' => 'removed', 'label' => 'Library deleted', 'icon' => 'fa-solid fa-circle-minus', 'explanation' => 'The library holding this file was deleted. The file on disk was not touched.'],
            DeleteReason::LIBRARY_PATH_DELETED  => ['key' => 'removed', 'label' => 'Path removed', 'icon' => 'fa-solid fa-circle-minus', 'explanation' => 'This library path was removed from its library. The file on disk was not touched.'],
            DeleteReason::EXCLUDED              => ['key' => 'removed', 'label' => 'Hidden by an exclusion rule', 'icon' => Icon::HideHidden->classes(), 'explanation' => 'A library scan hid this file because an exclusion rule now covers its path. The file on disk was not touched, and the next scan after the rule is removed shows it again.'],
        ];
    }
}
