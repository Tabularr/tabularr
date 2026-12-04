<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\InstallReportLayout;
use App\Core\Diagnostics\FirewallGap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The firewall note of an install's closing report starts in the column of the rows it
 * belongs to, such as "Open it at", ends within the width of the report's rules, and puts the
 * commands that open the port two spaces further in than its sentence.
 */
final class InstallReportLayoutTest extends TestCase
{
    /** @return iterable<string, array{FirewallGap}> */
    public static function gaps(): iterable
    {
        yield 'a ufw rule that turns the network away, with no command' => [new FirewallGap(
            'the ufw rule "DENY IN Anywhere from 192.168.1.0/24" turns them away from port 7676',
            [],
        )];
        yield 'ufw needs one command' => [new FirewallGap(
            'ufw does not allow port 7676',
            ['sudo ufw allow 7676/tcp'],
        )];
        yield 'firewalld needs two commands' => [new FirewallGap(
            "firewalld's public zone does not allow port 7676",
            ['sudo firewall-cmd --zone=public --add-port=7676/tcp', 'sudo firewall-cmd --zone=public --add-port=7676/tcp --permanent'],
        )];
    }

    #[DataProvider('gaps')]
    public function testTheSentenceStartsInTheRowsColumnAndEndsWithinTheRules(FirewallGap $gap): void
    {
        $lines = InstallReportLayout::firewallNote($gap);
        $sentence = array_values(array_filter(
            $lines,
            static fn(string $line): bool => $line !== '' && !str_contains($line, 'sudo '),
        ));

        self::assertSame('', $lines[0], 'A blank line sets the note apart from the rows above it.');
        self::assertGreaterThan(1, count($sentence), 'Each of these sentences takes more than one line.');
        foreach ($sentence as $line) {
            self::assertStringStartsWith('    ', $line, 'The sentence starts in the column of "Open it at".');
            self::assertNotSame(' ', $line[4], 'The sentence starts in the column of "Open it at", not past it.');
            self::assertLessThanOrEqual(74, strlen($line), 'The sentence ends within the rules: ' . $line);
        }
        self::assertStringStartsWith('    Other computers cannot reach it', $sentence[0]);
        foreach ($gap->commands as $command) {
            self::assertContains('      ' . $command, $lines, 'The commands start two spaces further in than the sentence.');
        }
    }

    /** The words wrap as one sentence, so nothing is cut and nothing is added. */
    public function testTheWrappedSentenceKeepsEveryWord(): void
    {
        $gap = new FirewallGap('the ufw rule "DENY IN Anywhere from 192.168.1.0/24" turns them away from port 7676', []);

        $lines = InstallReportLayout::firewallNote($gap);

        self::assertSame(
            'Other computers cannot reach it, because the ufw rule "DENY IN Anywhere from 192.168.1.0/24" turns them away from port 7676. Change or remove that rule to let them in.',
            implode(' ', array_map(trim(...), array_slice($lines, 1))),
        );
    }

    /** The rows a sentence belongs to and the rows' own column are one column. */
    public function testARowStartsInTheColumnOfTheSentencesThatBelongToTheRows(): void
    {
        self::assertSame(InstallReportLayout::ROW_INDENT, substr(InstallReportLayout::rowSentence('A sentence.')[0], 0, 4));
        self::assertSame('    ', InstallReportLayout::ROW_INDENT);
        self::assertSame('  ', InstallReportLayout::HEADLINE_INDENT);
    }
}
