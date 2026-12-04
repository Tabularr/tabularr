<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * A Setup that Tabularr's own updater started never installs a version older than the installed one.
 *
 * A person who runs Setup by hand may downgrade when the data allows it, because they chose the
 * file. The updater chose the file from the feed's word alone, so a download that holds an older
 * version than the feed named is refused, and the installed version keeps running. Setup knows
 * that the updater started it by `/UPDATEOUTCOME=`, which only `UpdateInstaller::launch()` passes.
 */
final class UpdateNeverDowngradesTest extends TestCase
{
    private const string ISS = 'deploy/windows/installer/tabularr.iss';

    public function testSetupRefusesAnOlderVersionWhenTheUpdaterStartedIt(): void
    {
        $refusal = $this->routine('UpdateDowngradeRefusal');

        self::assertStringContainsString("ExpandConstant('{param:UPDATEOUTCOME|}') = ''", $refusal, 'Only a Setup that the updater started is refused.');
        self::assertStringContainsString("CompareVersions('{#AppVersion}', ExistingVersion) >= 0", $refusal, 'The same or a newer version is installed as before.');
        self::assertStringContainsString('is older than the installed version', $refusal);
        self::assertStringNotContainsString('MsgBox', $refusal, 'A silent Setup has nobody to ask.');
    }

    public function testTheRefusalComesBeforeSetupSaysThatItCheckedAndBeforeAnythingStops(): void
    {
        $prepare = $this->routine('StopAndPrepare');
        $refused = strpos($prepare, 'UpdateDowngradeRefusal()');
        $checked = strpos($prepare, "ReportUpdateOutcome('checked'");
        $compatibility = strpos($prepare, 'DowngradeCompatibilityError()');

        self::assertNotFalse($refused, 'StopAndPrepare asks whether the update holds an older version.');
        self::assertNotFalse($checked);
        self::assertNotFalse($compatibility);
        self::assertLessThan($checked, $refused, 'The updater waits for the outcome, so the refusal is decided before it reads checked.');
        self::assertLessThan($compatibility, $refused, 'An update that is refused needs no look at the data.');
    }

    /** The body of one top-level routine of the installer's [Code] section. */
    private function routine(string $name): string
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/' . self::ISS);
        $found = preg_match('/^(?:function|procedure) ' . preg_quote($name, '/') . '\b.*?^end;/ms', $script, $match);
        self::assertSame(1, $found, "tabularr.iss has no routine {$name}.");

        return $match[0];
    }
}
