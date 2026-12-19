<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\NameMark;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;

/**
 * The link from a Read Only refusal to the Library Access switch, and the notice that carries it.
 *
 * Every control that Read Only turns off says why where the user meets it and links here, so
 * the safe default is explained in place. `app/library-access` is the twin for a script, and
 * `LibraryAccessLinkTest` keeps the two URLs equal. See docs/LIBRARY_ACCESS.md.
 */
final class LibraryAccessLink
{
    /** The General page's section that holds the switch, and the anchor every refusal opens. */
    public const string SECTION = 'safety';

    /** The setting the link highlights. */
    public const string SETTING = 'library_read_only';

    /** The name of a button or a link that opens the switch. */
    public const string ACTION_LABEL = 'Open Library Access';

    /** The switch's address. */
    public static function url(): string
    {
        return AppLink::url(SettingsDestination::General, setting: self::SETTING, section: self::SECTION);
    }

    /** `Settings → General`, linked to the switch. */
    public static function html(): string
    {
        return AppLink::html(SettingsDestination::General, setting: self::SETTING, section: self::SECTION);
    }

    /**
     * The refusal as markup: what Read Only turned off and where to change it.
     *
     * @param string $consequence What is off, as a sentence-case clause such as "tasks that change files are off".
     */
    public static function noticeHtml(string $consequence): string
    {
        return NameMark::fromStars('*Library Access* is read only, so ') . ViewEscape::escape($consequence) . '. Change it in ' . self::html() . '.';
    }

    /**
     * The refusal as a small accent callout, for a page section, a panel or a dialog body.
     *
     * @param string                     $consequence What is off, as for `noticeHtml()`.
     * @param array<string, string|bool> $attributes  The callout's own attributes.
     */
    public static function callout(string $consequence, array $attributes = [], string $extra = ''): string
    {
        return Callout::html(self::noticeHtml($consequence), CalloutTone::Accent, Icon::Locked, small: true, attributes: $attributes, extra: $extra);
    }
}
