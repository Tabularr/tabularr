<?php

declare(strict_types=1);

namespace App\Web\Presenters\MediaInfoCompare;

use App\Web\Config\Icon;
use App\Web\Presenters\Diff\DiffKind;
use App\Web\Presenters\Diff\DiffTone;

/**
 * The kinds of row a track map has, in the order its chips show them, and the tone of each.
 * An unchanged row is `same`, which folds.
 */
final class MediaInfoCompareKinds
{
    public const string SAME = 'same';
    public const string REMOVED = 'removed';
    public const string ADDED = 'added';
    public const string CHANGED = 'changed';
    public const string MOVED = 'moved';

    /** @return list<DiffKind> */
    public static function all(): array
    {
        return [
            new DiffKind(self::REMOVED, 'Removed', DiffTone::Danger, Icon::DeleteItem->html(), 'Tracks the original has and the new file lacks'),
            new DiffKind(self::ADDED, 'Added', DiffTone::Success, Icon::AddedItem->html(), 'Tracks only the new file has'),
            new DiffKind(self::CHANGED, 'Changed', DiffTone::Accent, Icon::EditItem->html(), 'Tracks whose fields changed'),
            new DiffKind(self::MOVED, 'Moved', DiffTone::Info, Icon::SwapPlaces->html(), 'Tracks that kept their fields at another track number'),
        ];
    }

    public static function tone(string $kind): DiffTone
    {
        return match ($kind) {
            self::REMOVED => DiffTone::Danger,
            self::ADDED   => DiffTone::Success,
            self::CHANGED => DiffTone::Accent,
            self::MOVED   => DiffTone::Info,
            default       => DiffTone::None,
        };
    }
}
