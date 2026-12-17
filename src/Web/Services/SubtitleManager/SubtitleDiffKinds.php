<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Fixing\FixChangeKind;
use App\Web\Config\Icon;
use App\Web\Presenters\Diff\DiffKind;
use App\Web\Presenters\Diff\DiffTone;

/**
 * The kinds of change each step 2 diff names, in the order its chips list them, with the
 * label, tone and icon its rows and chips share.
 */
final class SubtitleDiffKinds
{
    /** The kind of a Cover row whose gap the bridge closed. */
    public const string BRIDGED = 'bridged';

    /** The kind of a row whose cue a person edited by hand. */
    public const string EDITED = 'edited';

    /** The kind of a Fix row whose change a person left out. */
    public const string UNDONE = 'undone';

    private const string PENCIL = '<i class="fa-solid fa-pencil" aria-hidden="true"></i>';

    private const string SPELL_CHECK = '<i class="fa-solid fa-spell-check" aria-hidden="true"></i>';

    /** @return list<DiffKind> */
    public static function clean(): array
    {
        return [
            new DiffKind('removed', 'Removed', DiffTone::Danger, Icon::DeleteItem->html(), 'Removed from the file', showTooltip: self::shows('the removed cues')),
            new DiffKind('trimmed', 'Trimmed', DiffTone::Danger, Icon::SubtitleTrimmed->html(), 'An ad line removed from a cue whose line of dialogue stays', showTooltip: self::shows('the trimmed cues')),
            new DiffKind('warning', 'Warning', DiffTone::Warning, Icon::SubtitleDiffWarning->html(), 'Scored as a likely ad below the purge threshold, and kept', showTooltip: 'Shows or hides the cues kept with a warning.'),
            new DiffKind('always_warn', 'Always warn', DiffTone::Warning, Icon::SubtitleDiffWarning->html(), 'Matches a pattern that is always flagged, and kept', dashed: true, showTooltip: 'Shows or hides the cues that are always flagged and kept.'),
            new DiffKind('protected', 'Protected', DiffTone::Info, Icon::Security->html(), 'Matches the keep list or was kept by choice, so it is never removed', showTooltip: 'Shows or hides the protected cues, which are never removed.'),
            new DiffKind('corrected', 'Corrected', DiffTone::Info, self::SPELL_CHECK, 'Text repaired by the text corrections, and kept', showTooltip: self::shows('the corrected cues')),
            self::edited(),
        ];
    }

    /** @return list<DiffKind> */
    public static function convert(): array
    {
        return [
            new DiffKind('tags_converted', 'Tags converted', DiffTone::Info, Icon::SubtitleTagsConverted->html(), 'Italics, bold, and line breaks rewritten in the target format'),
            new DiffKind('position_kept', 'Top position kept', DiffTone::Info, '<i class="fa-solid fa-arrow-up" aria-hidden="true"></i>', 'Cues drawn at the top of the picture, which the target format keeps'),
            new DiffKind('effects_dropped', 'Effects dropped', DiffTone::Warning, '<i class="fa-solid fa-eraser" aria-hidden="true"></i>', 'Fonts, colors, karaoke timing, and free positions the target format cannot hold'),
            new DiffKind('dropped', 'Dropped', DiffTone::Warning, Icon::SubtitleCueDropped->html(), 'Comments, drawings, empty cues, and repeats joined to the cue before', dashed: true),
            new DiffKind('removed', 'Removed', DiffTone::Danger, Icon::DeleteItem->html(), 'Removed by the clean the task runs after converting'),
            new DiffKind('corrected', 'Corrected', DiffTone::Info, self::SPELL_CHECK, 'Text repaired by the text corrections a conversion makes'),
        ];
    }

    /**
     * The kinds of the Fix step: the kinds of change Fix makes, a cue a person edited, and a
     * change a person left out.
     *
     * @return list<DiffKind>
     */
    public static function fixStep(): array
    {
        return [
            ...self::fix(),
            self::edited(),
            new DiffKind(self::UNDONE, 'Undone', DiffTone::None, Icon::Undo->html(), 'A change you left out, which the fix does not make', onlyWhenFound: true, showTooltip: 'Shows or hides the changes you undid. A hidden one stays undone.'),
        ];
    }

    /** What a chip of a kind of change says it shows and hides, `$cues` such as "the merged cues". */
    private static function shows(string $cues): string
    {
        return 'Shows or hides ' . $cues . '. A hidden change still applies.';
    }

    private static function edited(): DiffKind
    {
        return new DiffKind(self::EDITED, 'Edited', DiffTone::Info, self::PENCIL, 'A cue you edited, which the run writes as you left it', onlyWhenFound: true, showTooltip: 'Shows or hides the cues you edited. A hidden edit still applies.');
    }

    /** @return list<DiffKind> */
    public static function fix(): array
    {
        return array_map(static fn(FixChangeKind $kind): DiffKind => new DiffKind(
            $kind->value,
            $kind->label(),
            $kind === FixChangeKind::Removed ? DiffTone::Danger : DiffTone::Accent,
            match ($kind) {
                FixChangeKind::Merged => '<i class="fa-solid fa-code-merge" aria-hidden="true"></i>',
                FixChangeKind::Split => '<i class="fa-solid fa-code-fork" aria-hidden="true"></i>',
                FixChangeKind::Wrapped => '<i class="fa-solid fa-paragraph" aria-hidden="true"></i>',
                FixChangeKind::Moved => '<i class="fa-solid fa-up-down" aria-hidden="true"></i>',
                FixChangeKind::Retimed => '<i class="fa-solid fa-stopwatch" aria-hidden="true"></i>',
                FixChangeKind::Rewritten => '<i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>',
                FixChangeKind::Cleaned => '<i class="fa-solid fa-broom" aria-hidden="true"></i>',
                FixChangeKind::Removed => Icon::DeleteItem->html(),
            },
            showTooltip: self::shows('the ' . strtolower($kind->label()) . ' cues'),
        ), FixChangeKind::cases());
    }

    /** @return list<DiffKind> */
    public static function cover(): array
    {
        return [
            ...self::fix(),
            new DiffKind(self::BRIDGED, 'Bridged', DiffTone::Info, Icon::SubtitleBridged->html()),
        ];
    }
}
