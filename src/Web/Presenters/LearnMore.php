<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Help\HelpTopics;

/**
 * The Learn More link that opens the help page behind a short piece of help in the help panel.
 *
 * A help tip and a group heading that shortens a help page draw it rather than restating the
 * page. It draws only for a topic some shipped page claims, as `HelpButton` does, so help with
 * no page yet shows no link. `app/help-panel` opens the topic it names. See docs/HELP_PAGES.md.
 */
final readonly class LearnMore
{
    public const string LABEL = 'Learn More';

    /**
     * The link for a topic, or nothing when no page claims it.
     *
     * @param mixed $topics The `helpTopics` template global, which a view holds untyped. A
     *                     render without it, such as a view test, draws no link.
     * @param string $label The link's text, Learn More unless the link answers a question of its
     *                      own, such as "Why do I need to save watch history?", which the heading
     *                      it opens at starts with.
     */
    public static function html(string $topic, mixed $topics, string $label = self::LABEL): string
    {
        if (!$topics instanceof HelpTopics || !$topics->has($topic)) {
            return '';
        }

        return '<button type="button" class="btn btn--link" data-action="help.open"'
            . ' data-help-topic="' . ViewEscape::escape($topic) . '">' . ViewEscape::escape($label) . '</button>';
    }
}
