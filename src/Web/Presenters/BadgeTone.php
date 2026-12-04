<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Tasks\Batch\Results\FileReportTagTone;

/**
 * The tone of a badge, which sets its fill, its edge and its text color.
 *
 * `Data` reads its wash, edge and text from `--badge-tone-bg`, `--badge-tone-border` and
 * `--badge-tone-text`, which a feature sets to a tone's roles when the tone is data, such as a
 * run's state. `AccentHighlight` marks the reader's own unsaved edits, such as a Modified row.
 * `Overlay` is the translucent fill for a badge on artwork. `Accent2` is the gold, for a badge
 * that has to read apart from a teal one beside it, such as a track's Forced flag beside Default.
 */
enum BadgeTone: string
{
    case Neutral = 'neutral';
    case Muted = 'muted';
    case Accent = 'accent';
    case Accent2 = 'accent2';
    case Info = 'info';
    case Success = 'success';
    case Warning = 'warning';
    case Danger = 'danger';
    case AccentHighlight = 'accent-highlight';
    case Data = 'data';
    case Overlay = 'overlay';

    /**
     * The tone a row of file report tags is drawn in: red for removed, green for added, blue
     * for changed, muted for kept, amber for found and plain for context.
     */
    public static function forReportTag(FileReportTagTone $tone): self
    {
        return match ($tone) {
            FileReportTagTone::Removed => self::Danger,
            FileReportTagTone::Added   => self::Success,
            FileReportTagTone::Changed => self::Info,
            FileReportTagTone::Kept    => self::Muted,
            FileReportTagTone::Found   => self::Warning,
            FileReportTagTone::Fact    => self::Neutral,
        };
    }

    /** The tone's modifier class, written out whole so the class guard can read it. */
    public function modifier(): string
    {
        return match ($this) {
            self::Neutral => '',
            self::Muted => 'badge--muted',
            self::Accent => 'badge--accent',
            self::Accent2 => 'badge--accent2',
            self::Info => 'badge--info',
            self::Success => 'badge--success',
            self::Warning => 'badge--warning',
            self::Danger => 'badge--danger',
            self::AccentHighlight => 'badge--accent-highlight',
            self::Data => 'badge--tone',
            self::Overlay => 'badge--overlay',
        };
    }
}
