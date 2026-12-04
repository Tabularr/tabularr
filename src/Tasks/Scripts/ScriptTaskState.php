<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

/**
 * Where one script task file stands, stored as `script_tasks.state`.
 *
 * Only an On row's task is in the registry and launches. Switching on approves the latest
 * probe's answer and its fingerprint together, so the definition the web shows describes the
 * code that runs.
 */
enum ScriptTaskState: string
{
    /** Found and checked, never switched on. */
    case New = 'new';

    /** Switched on, and the file matches the approved fingerprint. */
    case On = 'on';

    /** Switched off by the user. */
    case Off = 'off';

    /** The file no longer matches its approved fingerprint, so it was switched off. */
    case Changed = 'changed';

    /** The probe refused the file, the file did not load, or the app cannot read it. */
    case Failed = 'failed';

    /** The file is gone. The row keeps its label for the task history. */
    case Missing = 'missing';

    /**
     * The state after a probe answers for a file in this state.
     *
     * An On file that changed becomes Changed whatever the answer. An unchanged one that is now
     * refused becomes Failed, and so does one the app cannot read. Off and Changed wait for the
     * user's switch. Any other state follows the answer, so a file that returns is New again.
     *
     * @param self|null $current Null for a file no row describes yet.
     * @param string|null $sha256 Null for a file the app cannot read.
     */
    public static function afterProbe(?self $current, ?string $approvedSha256, ?string $sha256, bool $accepted): self
    {
        if ($current === self::On) {
            if ($sha256 !== null && $sha256 !== $approvedSha256) {
                return self::Changed;
            }
            return $accepted ? self::On : self::Failed;
        }
        if ($current === self::Off || $current === self::Changed) {
            return $current;
        }

        return $accepted ? self::New : self::Failed;
    }
}
