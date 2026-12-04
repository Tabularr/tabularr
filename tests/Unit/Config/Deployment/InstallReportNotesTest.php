<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\InstallReportNotes;
use PHPUnit\Framework\TestCase;

/**
 * The notes in parentheses of an install's closing report: one column when every noted row fits,
 * and three spaces after each value when one would not.
 */
final class InstallReportNotesTest extends TestCase
{
    private const int LIMIT = 76;

    public function testNotesLineUpThreeSpacesAfterTheLongestNotedValueWhenEveryRowFits(): void
    {
        $rows = InstallReportNotes::align([
            '',
            '    Open it at     http://localhost:7676/',
            ['                   http://10.0.0.5:7676/', '(from another computer)'],
            '',
            ['    Data folder    /srv/tabularr', '(settings, databases, and logs)'],
            '    See its state  systemctl status tabularr',
        ], self::LIMIT);

        self::assertSame([
            '',
            '    Open it at     http://localhost:7676/',
            '                   http://10.0.0.5:7676/   (from another computer)',
            '',
            '    Data folder    /srv/tabularr           (settings, databases, and logs)',
            '    See its state  systemctl status tabularr',
        ], $rows);
        self::assertSame(strpos($rows[2], '('), strpos($rows[4], '('));
    }

    public function testEveryNoteKeepsItsThreeSpacesWhenOneAlignedRowWouldPassTheLimit(): void
    {
        // The report of build 16806 on a Debian 13 guest: lined up, the data folder's row would be
        // 80 characters and the claim code's 84.
        $rows = InstallReportNotes::align([
            ['                   http://192.168.1.211:7676/', '(from another computer)'],
            ['    Data folder    /var/lib/tabularr', '(settings, databases, and logs)'],
            ['    Claim code     ABCD-EFGH-JKLM-NPQR', '(asked for when it is first opened)'],
        ], self::LIMIT);

        self::assertSame([
            '                   http://192.168.1.211:7676/   (from another computer)',
            '    Data folder    /var/lib/tabularr   (settings, databases, and logs)',
            '    Claim code     ABCD-EFGH-JKLM-NPQR   (asked for when it is first opened)',
        ], $rows);
    }

    public function testARowThatEndsExactlyAtTheLimitFitsAndOneCharacterMoreDoesNot(): void
    {
        $note = '(n)';
        $exact = str_repeat('v', self::LIMIT - 3 - strlen($note));
        $fits = InstallReportNotes::align([[$exact, $note], ['short', $note]], self::LIMIT);
        self::assertSame(self::LIMIT, strlen($fits[0]));
        self::assertSame(strpos($fits[0], '('), strpos($fits[1], '('));

        $over = InstallReportNotes::align([[$exact . 'v', $note], ['short', $note]], self::LIMIT);
        self::assertSame('short   (n)', $over[1]);
    }

    public function testWidthIsCountedInCharactersSoAPathWithAccentsLinesUpWithTheRest(): void
    {
        $rows = InstallReportNotes::align([
            ['    Data folder    /srv/médiathèque', '(settings)'],
            ['    Claim code     ABCD', '(asked)'],
        ], self::LIMIT);

        self::assertSame(
            mb_strlen(substr($rows[0], 0, (int) strpos($rows[0], '('))),
            mb_strlen(substr($rows[1], 0, (int) strpos($rows[1], '('))),
        );
    }

    public function testAReportWithOneNoteOrNoneIsLeftAsItWas(): void
    {
        self::assertSame(['a', 'b   (c)'], InstallReportNotes::align(['a', ['b', '(c)']], self::LIMIT));
        self::assertSame(['a', '', 'b'], InstallReportNotes::align(['a', '', 'b'], self::LIMIT));
        self::assertSame([], InstallReportNotes::align([], self::LIMIT));
    }
}
