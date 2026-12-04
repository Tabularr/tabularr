<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The Experimental badge of a feature that may change or fail, beside the title of its section, of
 * its dialogs, and of the dialog that asks before it is turned on, which says what can go wrong.
 *
 * It follows the Experimental notice catalog entry in docs/STYLE_GUIDELINES.md. The badge is a
 * {@see Badge} with the notice's own class beside the component's, so it is drawn the same in
 * every place that marks a feature experimental.
 */
final readonly class ExperimentalNotice
{
    public const string LABEL = 'Experimental';

    /** The badge beside a section's or a dialog's title. */
    public static function badge(): string
    {
        return Badge::html(self::LABEL, BadgeTone::Warning, small: true, extra: 'experimental-notice__badge');
    }
}
