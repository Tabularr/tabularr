<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * The classification outcome for one file processed during a scan.
 *
 * It is the discriminant in FileClassification, so a caller switches on the file's disposition
 * rather than comparing strings.
 */
enum FileClass: string
{
    case Unreadable = 'unreadable';
    case Unanswered = 'unanswered';
    case InTrade = 'in_trade';
    case Held = 'held';
    case FastPath = 'fast_path';
    case Restored = 'restored';
    case Renamed = 'renamed';
    case Moved = 'moved';
    case Relinked = 'relinked';
    case Changed = 'changed';
    case New = 'new';
}
