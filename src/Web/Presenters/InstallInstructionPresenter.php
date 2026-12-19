<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Tools\Provisioning\InstallInstruction;

/**
 * Draws an install instruction as its lead sentence and a block of its commands.
 *
 * The block holds one command a line, in the order they run, with a Copy button that copies them
 * all, each on a line of its own, so a person who pastes the block into a terminal runs them in
 * order. The notes that explain the commands open from a help icon beside the lead, so what stands
 * on the page is only what to run. A host with no commands reads one sentence instead.
 *
 * Settings → Media Tools, the Safety step of Setup, and the update card on Settings → Status all
 * use it, so a command reads the same wherever the app names one. Every element is a `<span>`,
 * because each caller draws it inside a line of text, whose content model is phrasing, and
 * `command-block.css` makes the block a block.
 */
final readonly class InstallInstructionPresenter
{
    /** The instruction as HTML, its sentence ending in a period or its lead in a colon. */
    public static function html(InstallInstruction $instruction): string
    {
        if ($instruction->commands === []) {
            return ViewEscape::escape($instruction->otherwise) . '.' . self::notes($instruction->notes, 'About this step');
        }

        $several = count($instruction->commands) > 1;
        $lead = trim($instruction->lead . ($several ? ' these commands:' : ' this command:'));
        $lines = implode('', array_map(
            static fn(string $command): string => '<code class="command-block__line">' . ViewEscape::escape($command) . '</code>',
            $instruction->commands,
        ));

        return '<span class="command-lead"><span class="command-lead__text">' . ViewEscape::escape($lead) . '</span>'
            . self::notes($instruction->notes, $several ? 'About these commands' : 'About this command') . '</span>'
            . '<span class="command-block"><span class="command-block__lines">' . $lines . '</span>'
            . '<button type="button" class="btn btn--sm command-block__copy" data-action="clipboard.copy"'
            . ' data-copy-text="' . ViewEscape::escape(implode("\n", $instruction->commands)) . '"'
            . ' aria-label="' . ($several ? 'Copy the commands' : 'Copy the command') . '">Copy</button></span>';
    }

    /** @param list<string> $notes */
    private static function notes(array $notes, string $heading): string
    {
        return $notes === [] ? '' : ' ' . HelpIcon::popover($heading, $notes);
    }
}
