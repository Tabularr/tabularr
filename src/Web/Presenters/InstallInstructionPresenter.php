<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Tools\Provisioning\InstallInstruction;

/**
 * Draws an install instruction as sentences inside a line of text, each command in `<code>`.
 *
 * Settings → Media Tools and the update card on Settings → Status both use it, so a command
 * reads the same wherever the app names one.
 */
final readonly class InstallInstructionPresenter
{
    /** The instruction and its notes as inline HTML, each sentence ending in a period. */
    public static function html(InstallInstruction $instruction): string
    {
        if ($instruction->commands === []) {
            $html = ViewEscape::escape($instruction->otherwise) . '.';
        } else {
            $commands = array_map(
                static fn(string $command): string => '<code>' . ViewEscape::escape($command) . '</code>',
                $instruction->commands,
            );
            $html = ViewEscape::escape($instruction->lead) . ' ' . implode(', then ', $commands) . '.';
        }

        foreach ($instruction->notes as $note) {
            $html .= ' ' . ViewEscape::escape($note);
        }

        return $html;
    }
}
