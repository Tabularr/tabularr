<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The supervisors write the line that says Tabularr Server is waiting as a paragraph of its own,
 * after an empty line, so the tray's startup problem dialog and Setup's page about a held port
 * show the startup issue as it is written.
 *
 * Both once moved the line onto a line of its own, because the supervisors wrote it indented by
 * two spaces under the report. Nothing writes that indent any more, so a rewrite that looks for it
 * would only hide that the layout it expects is gone.
 */
final class StartupIssueWaitingLineReadersTest extends TestCase
{
    private const string INDENTED = '  Tabularr Server is waiting';

    public function testTheSupervisorsWriteTheWaitingLineAsAParagraphOfItsOwn(): void
    {
        self::assertStringContainsString(
            '$report + [Environment]::NewLine + [Environment]::NewLine + $StartupIssueWaitingLine',
            $this->read('deploy/run-app.ps1'),
        );
        self::assertSame(2, substr_count($this->read('deploy/run-app.sh'), "\$PORT_REPORT\n\nTabularr Server is waiting"));
        self::assertStringContainsString(
            "\$StartupIssueWaitingLine = 'Tabularr Server is waiting",
            $this->read('deploy/windows/startup-issue.ps1'),
        );
    }

    public function testTheTrayShowsTheStartupIssueAsItIsWritten(): void
    {
        $tray = $this->read('deploy/windows/shell/tray/TrayIcon.cs');
        self::assertStringNotContainsString(self::INDENTED, $tray);
        self::assertMatchesRegularExpression(
            '/string issue = LastIssue\(\);\s+if \(issue != ""\)\s+\{\s+TrayDialog\.Tell\(AppName, "Tabularr Server could not start", issue,/',
            $tray,
        );
    }

    public function testSetupShowsTheStartupIssueAsItIsWritten(): void
    {
        $setup = $this->read('deploy/windows/installer/tabularr.iss');
        self::assertStringNotContainsString("'  {#AppName} Server is waiting'", $setup);
        self::assertMatchesRegularExpression(
            "/IssueText := StartupIssueText\\(\\);\\s+if SelectedShapeIsTask\\(\\) then/",
            $setup,
        );
    }

    private function read(string $path): string
    {
        $text = file_get_contents(dirname(__DIR__, 3) . '/' . $path);
        self::assertIsString($text, $path . ' has moved, so this test checks nothing.');

        return str_replace("\r\n", "\n", $text);
    }
}
