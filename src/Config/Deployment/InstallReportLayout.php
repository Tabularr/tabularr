<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Core\Diagnostics\FirewallGap;

/**
 * Where the lines of an install's closing report, bin/install-summary.php, start and wrap.
 *
 * The report opens with one sentence two spaces in, such as "Tabularr ... is installed and
 * running.", and the rows below it start four spaces in, each a label and a value, such as
 * "Open it at" and an address. A sentence that belongs to the rows, such as the one that says
 * a firewall turns other computers away, starts in the rows' column, and the commands it
 * introduces start two spaces further in than the sentence. A sentence wraps so that it ends
 * within the width of the rules that frame the report.
 *
 * It stays extension-free, as the report does, because the report runs on a bare bundle with
 * no php.ini.
 */
final readonly class InstallReportLayout
{
    /**
     * The width of the rules that frame the report, where a sentence ends. With the report's
     * own indent and the four characters dnf 5 puts before each line, a full line is 80 columns.
     */
    public const int WIDTH = 74;

    /** The indent of the report's opening sentence. */
    public const string HEADLINE_INDENT = '  ';

    /** The indent of every row and of every sentence that belongs to the rows. */
    public const string ROW_INDENT = '    ';

    /** The indent of a command under a sentence, two spaces further in than the sentence. */
    public const string COMMAND_INDENT = self::ROW_INDENT . '  ';

    private function __construct() {}

    /**
     * A sentence that belongs to the rows, wrapped so that it ends within {@see WIDTH}.
     *
     * @return list<string>
     */
    public static function rowSentence(string $sentence): array
    {
        return array_map(
            static fn(string $line): string => self::ROW_INDENT . $line,
            explode("\n", wordwrap($sentence, self::WIDTH - strlen(self::ROW_INDENT))),
        );
    }

    /**
     * The lines that say a firewall turns other computers away, after a blank line: the
     * sentence, and the commands that open the port under it, or none when only overriding a
     * rule would open it.
     *
     * @return list<string>
     */
    public static function firewallNote(FirewallGap $gap): array
    {
        // A gap with no command is a rule that turns computers away, which the report leaves alone.
        $sentence = $gap->commands === []
            ? sprintf('Other computers cannot reach it, because %s. Change or remove that rule to let them in.', $gap->reason)
            : sprintf(
                'Other computers cannot reach it yet, because %s. %s that port:',
                $gap->reason,
                count($gap->commands) === 1 ? 'This command opens' : 'These commands open',
            );
        $lines = ['', ...self::rowSentence($sentence)];
        if ($gap->commands !== []) {
            $lines[] = '';
        }
        foreach ($gap->commands as $command) {
            $lines[] = self::COMMAND_INDENT . $command;
        }

        return $lines;
    }
}
