<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * Setup's page for an installed Tabularr lists Upgrade or Reinstall, Remove, and below Remove the
 * checkbox that deletes the data. The checkbox's caption wraps to two lines at the default size,
 * and a list of a fixed height cut off its second line, so the first click on the checkbox only
 * scrolled the list. The list's height is measured from its rows instead, because the number of
 * lines the caption wraps to depends on the font and the display's scale, which Setup does not own.
 */
final class SetupMaintenancePageTest extends TestCase
{
    private const string ISS = __DIR__ . '/../../../deploy/windows/installer/tabularr.iss';

    public function testTheListIsAsTallAsItsRowsWithTheCheckboxCaptionWrapped(): void
    {
        $iss = (string) file_get_contents(self::ISS);

        self::assertDoesNotMatchRegularExpression('/MaintenancePage\.CheckListBox\.Height := ScaleY\(\d+\);/', $iss, 'A fixed height cuts off a caption that wraps.');
        self::assertStringContainsString("DeleteDataIndex := MaintenancePage.CheckListBox.AddCheckBox(DeleteDataCaption, '', 1, False, True, False, False, nil);", $iss);
        self::assertStringContainsString('MaintenancePage.CheckListBox.Height := MaintenanceListHeight(MaintenancePage, DeleteDataCaption);', $iss);

        $start = strpos($iss, 'function MaintenanceListHeight(');
        self::assertIsInt($start);
        $body = substr($iss, $start, (int) strpos($iss, "\nend;", $start) - $start);
        // The checkbox's caption is measured at no more than the width the list gives it, wrapped as the list wraps it.
        self::assertStringContainsString('Probe.WordWrap := True;', $body);
        self::assertStringContainsString('Probe.AutoSize := True;', $body);
        self::assertStringContainsString('Probe.Width := Page.CheckListBox.Width - ScaleX(64);', $body);
        self::assertStringContainsString('Probe.Caption := CheckCaption;', $body);
        // Two rows of one line, the checkbox's row of every line its caption wraps to, and the border.
        self::assertStringContainsString('Result := 2 * (OneLine + ScaleY(8)) + Probe.Height + ScaleY(8) + ScaleY(6);', $body);
        self::assertStringContainsString('Probe.Free;', $body);

        // The notes below the list start under it, at the height it was given.
        self::assertLessThan(
            strpos($iss, 'DataNote.Top := MaintenancePage.CheckListBox.Top + MaintenancePage.CheckListBox.Height + ScaleY(10);'),
            (int) strpos($iss, 'MaintenancePage.CheckListBox.Height := MaintenanceListHeight('),
        );
    }
}
