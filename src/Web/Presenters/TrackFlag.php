<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/**
 * A track flag and the toggle that draws it, a `label.track-flag` around an invisible
 * checkbox and the flag's glyph.
 *
 * Edit Tracks and Edit Subtitles' Label table draw every flag from here, so a flag has one
 * glyph and one name in both, in the order the cases list them. The value is the flag's
 * name in an Edit Tracks plan.
 */
enum TrackFlag: string
{
    case Enabled = 'enabled';
    case Forced = 'forced';
    case Default = 'default';
    case HearingImpaired = 'hearing_impaired';
    case Commentary = 'commentary';
    case VisualImpaired = 'visual_impaired';
    case Original = 'original';

    /** The flag's glyph class. */
    public function glyph(): string
    {
        return match ($this) {
            self::Enabled => 'fa-toggle-on',
            self::Forced => Icon::ForcedTrack->glyph(),
            self::Default => Icon::DefaultTrack->glyph(),
            self::HearingImpaired => Icon::HearingImpairedTrack->glyph(),
            self::Commentary => Icon::CommentaryTrack->glyph(),
            self::VisualImpaired => 'fa-universal-access',
            self::Original => 'fa-crown',
        };
    }

    /** The flag's name, as a tooltip shows it. */
    public function title(): string
    {
        return match ($this) {
            self::Enabled => 'Enabled',
            self::Forced => 'Forced',
            self::Default => 'Default',
            self::HearingImpaired => 'Hearing Impaired (SDH)',
            self::Commentary => 'Commentary',
            self::VisualImpaired => 'Visually Impaired (AD)',
            self::Original => 'Original',
        };
    }

    /**
     * The tone of the flag's badge. Forced takes the gold and every other flag the teal, so a
     * track's Forced badge reads apart from its Default badge beside it, and the toggles, the
     * Edit Tracks selector, and the Flags columns light the two in the same pair of colors.
     */
    public function badgeTone(): BadgeTone
    {
        return $this === self::Forced ? BadgeTone::Accent2 : BadgeTone::Accent;
    }

    /**
     * The toggle of `$flag`. Forced carries `track-flag--forced`, which lights it in the gold of
     * its badge. An attribute whose value is `true` is written bare.
     *
     * @param array<string, string|true> $input   The checkbox's attributes, such as its field.
     * @param string                     $tooltip The tooltip, or the flag's name when empty.
     * @param string                     $extra   Further classes on the label, such as a state.
     */
    public static function toggle(self $flag, bool $checked, array $input = [], string $tooltip = '', string $extra = ''): string
    {
        $classes = 'track-flag' . ($flag === self::Forced ? ' track-flag--forced' : '') . ($checked ? ' is-on' : '') . ($extra === '' ? '' : ' ' . $extra);
        $tooltip = $tooltip === '' ? $flag->title() : $tooltip;

        return '<label class="' . ViewEscape::escape($classes) . '" data-tooltip="' . ViewEscape::escape($tooltip) . '">'
            . '<input type="checkbox" aria-label="' . ViewEscape::escape($flag->title()) . '"' . self::attributes($input) . ($checked ? ' checked' : '') . '>'
            . '<i class="fa-solid ' . ViewEscape::escape($flag->glyph()) . '" aria-hidden="true"></i>'
            . '</label>';
    }

    /** @param array<string, string|true> $attributes */
    private static function attributes(array $attributes): string
    {
        $html = '';
        foreach ($attributes as $name => $value) {
            $html .= ' ' . ViewEscape::escape($name) . ($value === true ? '' : '="' . ViewEscape::escape($value) . '"');
        }

        return $html;
    }
}
