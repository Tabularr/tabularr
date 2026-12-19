<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Core\Utils\NameMark;
use App\Tools\Provisioning\AppInstall;
use App\Tools\Provisioning\GoingBack;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Tools/Provisioning/GoingBack.php
 *
 * The page of a stopped update and the manual's "Go back to an older version" table give the same
 * commands, because the table's rows are the steps of each kind of install, and the page fills
 * the version a database last opened with into them.
 */
final class GoingBackTest extends TestCase
{
    private const string MANUAL = __DIR__ . '/../../../../site/content/manual/reference/updates-and-versions.md';

    public function testTheManualsTableIsTheStepsOfEachKindOfInstall(): void
    {
        $text = (string) file_get_contents(self::MANUAL);
        $section = substr($text, (int) strpos($text, '## Go back to an older version'));
        $rows = [];
        foreach (preg_split('/\R/', $section) ?: [] as $line) {
            if (preg_match('/^\| (?!System \||---)(.+?) \| (.+) \|$/', $line, $match) === 1) {
                $rows[$match[1]] = $match[2];
            }
            if ($rows !== [] && !str_starts_with($line, '|')) {
                break;
            }
        }

        $expected = [];
        foreach (GoingBack::cases() as $kind) {
            // The manual writes a name between asterisks where the app marks it.
            $expected[$kind->value] = NameMark::stars($kind->manualHow());
        }
        self::assertSame($expected, $rows);
    }

    public function testThePageFillsTheVersionInBothItsForms(): void
    {
        $instruction = GoingBack::Debian->instruction('0.2.0.24851-beta');

        self::assertSame(['sudo apt install --allow-downgrades ./tabularr_0.2.0.24851~beta_*.deb'], $instruction->commands);
        self::assertStringContainsString('Download the .deb package of Tabularr 0.2.0.24851-beta from https://tabularr.com/download', $instruction->lead);
        self::assertSame(['docker compose up -d'], GoingBack::Docker->instruction('0.2.0-beta')->commands);
        self::assertStringContainsString('change the tag of the image to 0.2.0-beta', GoingBack::Docker->instruction('0.2.0-beta')->lead);
    }

    public function testEachInstallFindsItsKind(): void
    {
        $host = static fn(HostDistribution $distribution, AppInstall $install = AppInstall::Package): ?GoingBack => GoingBack::forHost(new HostPackageManager($distribution, 'host', $install));

        self::assertSame(GoingBack::Debian, $host(HostDistribution::Debian));
        self::assertSame(GoingBack::Rpm, $host(HostDistribution::Fedora));
        self::assertSame(GoingBack::Rpm, $host(HostDistribution::El9));
        self::assertSame(GoingBack::OpenSuse, $host(HostDistribution::OpenSuseLeap));
        self::assertSame(GoingBack::Arch, $host(HostDistribution::Arch));
        self::assertSame(GoingBack::Windows, $host(HostDistribution::Windows));
        self::assertSame(GoingBack::Homebrew, $host(HostDistribution::Homebrew));
        self::assertSame(GoingBack::MacApp, $host(HostDistribution::Homebrew, AppInstall::MacApp));
        self::assertSame(GoingBack::Docker, $host(HostDistribution::Container, AppInstall::Docker));
        self::assertSame(GoingBack::Podman, $host(HostDistribution::Container, AppInstall::Podman));
        self::assertNull($host(HostDistribution::Uncovered));
    }
}
