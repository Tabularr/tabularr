<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * Whether the app may create, change, move or delete a file at a given path.
 *
 * It is the single authority behind the "Library Access" setting, and every layer that
 * could write a user's file asks it rather than reading the setting itself. The launch
 * refuses first, the batch loop skips second and {@see FileTransfer} refuses last, so a run
 * that slipped past one door still meets the next.
 *
 * The interface lives in `App\Core\Files` and the implementation in `App\Library`, so
 * `FileTransfer` can depend on the rule without `App\Core` depending on `App\Library`.
 * See docs/LIBRARY_ACCESS.md "The decision order".
 */
interface WritePolicy
{
    /**
     * The sentence shown when the general setting is the reason.
     *
     * It lives on the contract rather than on the implementation, so a caller that has no
     * path to ask about, such as a task launch, words the refusal the same way the path
     * verdicts do without reaching into `App\Library`. It carries its names in their
     * `NameMark`, so a run that stored it before the names were marked stored it plain, which
     * `BlockedReasons` reads as the same reason.
     */
    public const string GLOBAL_READ_ONLY_MESSAGE = NameMark::OPEN . 'Library Access' . NameMark::CLOSE . ' is read only. Change it in ' . NameMark::OPEN . SettingsPath::General->value . NameMark::CLOSE . ' to allow file changes.';

    /** How the sentence of a library that is read only starts, before its folder. */
    public const string LIBRARY_READ_ONLY_START = 'This library is read only: ';

    /** How the sentence of a library the app cannot write starts, before its folder. */
    public const string NOT_WRITABLE_START = 'Tabularr cannot write to ';

    /**
     * Whether the general "Library Access" setting is "Read Only", which makes every
     * library read only whatever a path's own access says.
     *
     * It answers the launch-time question, which has no path yet. A path-shaped question
     * goes to {@see verdictFor()}, because a writable install can still hold a read-only
     * library.
     */
    public function isReadOnly(): bool;

    /** Whether the app may write at $path, and the sentence to show when it may not. */
    public function verdictFor(string $path): WriteVerdict;

    /**
     * Whether a tool may change the file at $path where it stands, which writes wherever its
     * links lead. It asks the disk for the real path, so it is asked once per file just before
     * the edit, never per row. The real path must lie in a library, a work folder, or the temp or
     * transcode directory, and both names must pass {@see verdictFor()}.
     */
    public function inPlaceVerdictFor(string $path): WriteVerdict;

    /**
     * Whether the app may place, change, or remove the entry at $path, judged by its name and by
     * where its folder lands. A linked folder in a library that leads into a read-only library, or
     * out of every library and work folder, is refused, because the entry changes where the link
     * leads. It asks the disk, so it is asked just before a write, never per row.
     */
    public function placementVerdictFor(string $path): WriteVerdict;
}
