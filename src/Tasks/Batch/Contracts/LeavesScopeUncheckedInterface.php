<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Core\ScriptTaskApi;

/**
 * A processor whose run can leave part of its scope unchecked, such as a finder whose search cannot
 * see some of the files in its folders, which its closing note then names. Asked after the closing
 * note, its answer marks the run as one that covered less than it was asked to, so the run needs
 * attention without failing, and keeps its sentence on its Task Dashboard row and in its monitor.
 */
#[ScriptTaskApi('A run that could not check part of its folders says so, and needs attention without failing.')]
interface LeavesScopeUncheckedInterface
{
    /** Whether the run left part of its scope unchecked, asked after {@see ClosingNoteInterface::closingNote()}. */
    public function leftScopeUnchecked(): bool;
}
