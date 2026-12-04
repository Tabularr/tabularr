<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Tools\Provisioning\HostDistribution;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The distribution read from `/etc/os-release`. The Debian, Rocky, Fedora, Arch and openSUSE files
 * are the lab templates' own, and the others are their published shapes.
 */
final class HostDistributionTest extends TestCase
{
    /** @return array<string, array{string, HostDistribution}> */
    public static function osReleaseProvider(): array
    {
        return [
            'Debian 13' => [
                "PRETTY_NAME=\"Debian GNU/Linux 13 (trixie)\"\nNAME=\"Debian GNU/Linux\"\nVERSION_ID=\"13\"\nID=debian\n",
                HostDistribution::Debian,
            ],
            'Ubuntu 24.04' => [
                "PRETTY_NAME=\"Ubuntu 24.04.3 LTS\"\nNAME=\"Ubuntu\"\nVERSION_ID=\"24.04\"\nID=ubuntu\nID_LIKE=debian\n",
                HostDistribution::Debian,
            ],
            'Linux Mint, like Ubuntu' => ["ID=linuxmint\nID_LIKE=\"ubuntu debian\"\nVERSION_ID=\"22.1\"\n", HostDistribution::Debian],
            'Raspberry Pi OS' => ["ID=raspbian\nID_LIKE=debian\nVERSION_ID=\"12\"\n", HostDistribution::Debian],
            'Rocky 9.8' => [
                "NAME=\"Rocky Linux\"\nVERSION=\"9.8 (Blue Onyx)\"\nID=\"rocky\"\nID_LIKE=\"rhel centos fedora\"\nVERSION_ID=\"9.8\"\nPLATFORM_ID=\"platform:el9\"\n",
                HostDistribution::El9,
            ],
            'AlmaLinux 9.6' => [
                "NAME=\"AlmaLinux\"\nID=\"almalinux\"\nID_LIKE=\"rhel centos fedora\"\nVERSION_ID=\"9.6\"\n",
                HostDistribution::El9,
            ],
            'CentOS Stream 9' => [
                "NAME=\"CentOS Stream\"\nID=\"centos\"\nID_LIKE=\"rhel fedora\"\nVERSION_ID=\"9\"\n",
                HostDistribution::El9,
            ],
            'RHEL 9.6' => [
                "NAME=\"Red Hat Enterprise Linux\"\nID=\"rhel\"\nID_LIKE=\"fedora\"\nVERSION_ID=\"9.6\"\n",
                HostDistribution::Rhel9,
            ],
            'Fedora 44' => [
                "NAME=\"Fedora Linux\"\nVERSION=\"44 (Cloud Edition)\"\nID=fedora\nVERSION_ID=44\n",
                HostDistribution::Fedora,
            ],
            'Rocky 8.10' => [
                "NAME=\"Rocky Linux\"\nVERSION=\"8.10 (Green Obsidian)\"\nID=\"rocky\"\nID_LIKE=\"rhel centos fedora\"\nVERSION_ID=\"8.10\"\nPLATFORM_ID=\"platform:el8\"\n",
                HostDistribution::El8,
            ],
            'AlmaLinux 8.10' => [
                "NAME=\"AlmaLinux\"\nID=\"almalinux\"\nID_LIKE=\"rhel centos fedora\"\nVERSION_ID=\"8.10\"\nPRETTY_NAME=\"AlmaLinux 8.10 (Cerulean Leopard)\"\n",
                HostDistribution::El8,
            ],
            'RHEL 8.10' => [
                "NAME=\"Red Hat Enterprise Linux\"\nID=\"rhel\"\nID_LIKE=\"fedora\"\nVERSION_ID=\"8.10\"\n",
                HostDistribution::Rhel8,
            ],
            'Oracle Linux 8, which names no rhel, is not covered' => [
                "NAME=\"Oracle Linux Server\"\nID=\"ol\"\nID_LIKE=\"fedora\"\nVERSION_ID=\"8.10\"\n",
                HostDistribution::Uncovered,
            ],
            'Rocky 7 is not covered' => ["ID=\"rocky\"\nID_LIKE=\"rhel centos fedora\"\nVERSION_ID=\"7.9\"\n", HostDistribution::Uncovered],
            'Rocky 10 is not covered' => [
                "ID=\"rocky\"\nID_LIKE=\"rhel centos fedora\"\nVERSION_ID=\"10.0\"\n",
                HostDistribution::Uncovered,
            ],
            'RHEL 10 is not covered' => ["ID=\"rhel\"\nID_LIKE=\"fedora\"\nVERSION_ID=\"10.0\"\n", HostDistribution::Uncovered],
            'openSUSE Leap 15.6' => [
                "NAME=\"openSUSE Leap\"\nVERSION=\"15.6\"\nID=\"opensuse-leap\"\nID_LIKE=\"suse opensuse\"\nVERSION_ID=\"15.6\"\n",
                HostDistribution::OpenSuseLeap,
            ],
            'openSUSE Leap 16.0' => [
                "ID=\"opensuse-leap\"\nID_LIKE=\"suse opensuse\"\nVERSION_ID=\"16.0\"\nPRETTY_NAME=\"openSUSE Leap 16.0\"\n",
                HostDistribution::OpenSuseLeap,
            ],
            'openSUSE Tumbleweed' => [
                "NAME=\"openSUSE Tumbleweed\"\nID=\"opensuse-tumbleweed\"\nID_LIKE=\"opensuse suse\"\nVERSION_ID=\"20261110\"\n",
                HostDistribution::OpenSuseTumbleweed,
            ],
            'openSUSE Leap 42.3 is not covered' => ["ID=\"opensuse\"\nID_LIKE=\"suse\"\nVERSION_ID=\"42.3\"\n", HostDistribution::Uncovered],
            'openSUSE Leap 17 is not covered' => ["ID=\"opensuse-leap\"\nID_LIKE=\"suse opensuse\"\nVERSION_ID=\"17.0\"\n", HostDistribution::Uncovered],
            'Slowroll, like Tumbleweed, is not covered' => [
                "ID=\"opensuse-slowroll\"\nID_LIKE=\"suse opensuse opensuse-tumbleweed\"\nVERSION_ID=\"20261101\"\n",
                HostDistribution::Uncovered,
            ],
            'Arch' => ["NAME=\"Arch Linux\"\nPRETTY_NAME=\"Arch Linux\"\nID=arch\nBUILD_ID=rolling\n", HostDistribution::Arch],
            'Manjaro, like Arch, is not covered' => ["NAME=\"Manjaro Linux\"\nID=manjaro\nID_LIKE=arch\n", HostDistribution::Uncovered],
            'EndeavourOS, like Arch, is not covered' => ["NAME=\"EndeavourOS\"\nID=\"endeavouros\"\nID_LIKE=\"arch\"\n", HostDistribution::Uncovered],
            'an unreadable file' => ['', HostDistribution::Uncovered],
            'CRLF line endings' => [
                "ID=rocky\r\nID_LIKE=\"rhel centos fedora\"\r\nVERSION_ID=9.8\r\n",
                HostDistribution::El9,
            ],
            'a version 90 is not 9' => [
                "ID=\"rocky\"\nID_LIKE=\"rhel\"\nVERSION_ID=\"90\"\n",
                HostDistribution::Uncovered,
            ],
            'rhel inside another word is not rhel' => [
                "ID=\"other\"\nID_LIKE=\"notrhel\"\nVERSION_ID=\"9\"\n",
                HostDistribution::Uncovered,
            ],
            'debian inside another word is not debian' => ["ID=\"other\"\nID_LIKE=\"notdebian\"\n", HostDistribution::Uncovered],
        ];
    }

    #[DataProvider('osReleaseProvider')]
    public function testItReadsTheDistributionFromOsRelease(string $contents, HostDistribution $expected): void
    {
        self::assertSame($expected, HostDistribution::fromOsRelease($contents));
    }

    public function testOnlyEl8El9AndTheirRhelAreEnterpriseLinux(): void
    {
        $el = array_values(array_filter(
            HostDistribution::cases(),
            static fn(HostDistribution $case): bool => $case->isEnterpriseLinux(),
        ));

        self::assertSame([HostDistribution::El8, HostDistribution::Rhel8, HostDistribution::El9, HostDistribution::Rhel9], $el);
    }

    public function testOnlyEl8AndRhel8AreEnterpriseLinux8(): void
    {
        $el8 = array_values(array_filter(
            HostDistribution::cases(),
            static fn(HostDistribution $case): bool => $case->isEnterpriseLinux8(),
        ));

        self::assertSame([HostDistribution::El8, HostDistribution::Rhel8], $el8);
    }

    public function testOnlyRhel8AndRhel9AreRhel(): void
    {
        $rhel = array_values(array_filter(
            HostDistribution::cases(),
            static fn(HostDistribution $case): bool => $case->isRhel(),
        ));

        self::assertSame([HostDistribution::Rhel8, HostDistribution::Rhel9], $rhel);
    }

    public function testDnfInstallsOnFedoraEl8AndEl9Only(): void
    {
        $dnf = array_values(array_filter(
            HostDistribution::cases(),
            static fn(HostDistribution $case): bool => $case->usesDnf(),
        ));

        self::assertSame(
            [HostDistribution::Fedora, HostDistribution::El8, HostDistribution::Rhel8, HostDistribution::El9, HostDistribution::Rhel9],
            $dnf,
        );
    }

    public function testTheRpmReportNamesEl8AndEl9ByTheirShortNames(): void
    {
        self::assertSame(
            ['EL8', 'EL8', 'EL9', 'EL9'],
            [HostDistribution::El8->shortName(), HostDistribution::Rhel8->shortName(), HostDistribution::El9->shortName(), HostDistribution::Rhel9->shortName()],
        );
    }

    public function testZypperInstallsOnOpenSuseOnly(): void
    {
        $zypper = array_values(array_filter(
            HostDistribution::cases(),
            static fn(HostDistribution $case): bool => $case->usesZypper(),
        ));

        self::assertSame([HostDistribution::OpenSuseLeap, HostDistribution::OpenSuseTumbleweed], $zypper);
    }
}
