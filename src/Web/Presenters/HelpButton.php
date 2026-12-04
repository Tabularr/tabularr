<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;
use App\Web\Help\HelpTopic;
use App\Web\Help\HelpTopics;

/**
 * The round question-mark button that opens a help page in the help panel.
 *
 * It draws only for a topic some shipped page claims, so a dialog with no help shows no button.
 * `ModalChrome::help()` draws it in a dialog's header, and `topbar()` draws a page's in the top
 * bar of every page of an install with help. `app/help-panel` opens the topic it names, and F1
 * opens the same topic. See docs/HELP_PAGES.md.
 */
final readonly class HelpButton
{
    public const string LABEL = 'Help';

    /**
     * The button for a topic, or nothing when no page claims it.
     *
     * @param mixed $topics The `helpTopics` template global, which a view holds untyped. A
     *                     render without it, such as a view test, draws no button.
     */
    public static function html(string $topic, mixed $topics): string
    {
        if (!$topics instanceof HelpTopics || !$topics->has($topic)) {
            return '';
        }

        return '<button type="button" class="help-button" data-action="help.open"'
            . ' data-help-topic="' . ViewEscape::escape($topic) . '"'
            . ' aria-label="' . self::LABEL . '" data-tooltip="' . self::LABEL . '">'
            . Icon::Help->html()
            . '</button>';
    }

    /**
     * The button in the top bar, left of the system menu. It opens the help of the page on screen,
     * or the list of every page where that page has none, as Open Help does.
     *
     * @param string $activeNav The page the layout marks, such as `libraries`.
     */
    public static function topbar(string $activeNav, mixed $topics): string
    {
        if (!$topics instanceof HelpTopics || $topics->all() === []) {
            return '';
        }
        $topic  = HelpTopic::ofPage($activeNav);
        $action = $topic !== '' && $topics->has($topic)
            ? 'data-action="help.open" data-help-topic="' . ViewEscape::escape($topic) . '"'
            : 'data-action="help.list"';

        return '<button type="button" class="topbar-help-btn" ' . $action
            . ' aria-label="' . self::LABEL . '" data-tooltip="' . self::LABEL . '">'
            . Icon::Help->html()
            . '</button>';
    }
}
