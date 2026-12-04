<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Core\AppVersion;
use App\Tools\Provisioning\AppPackageRepository;
use App\Tools\Provisioning\HostDistribution;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class AppPackageRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string APT = "Types: deb\nURIs: https://packages.tabularr.com/apt\nSuites: stable\nComponents: main\nSigned-By: /etc/apt/keyrings/tabularr.gpg\n";

    private const string RPM = "[tabularr]\nname=Tabularr\nbaseurl=https://packages.tabularr.com/rpm/\$basearch\nenabled=1\n";

    /** @return iterable<string, array{HostDistribution, array<string, string>, bool}> */
    public static function configurations(): iterable
    {
        $debian = HostDistribution::Debian;
        $sources = '/etc/apt/sources.list.d/tabularr.sources';
        yield 'apt, as the guide adds it' => [$debian, [$sources => self::APT], true];
        yield 'apt with nothing' => [$debian, [], false];
        yield 'apt, the emptied file of a failed download' => [$debian, [$sources => ''], false];
        yield 'apt, turned off' => [$debian, [$sources => self::APT . "Enabled: no\n"], false];
        yield 'apt, turned off in other words' => [$debian, [$sources => "enabled: False\n" . self::APT], false];
        yield 'apt, commented out' => [$debian, [$sources => '#' . str_replace("\n", "\n#", self::APT)], false];
        yield 'apt, source packages alone' => [$debian, [$sources => str_replace('Types: deb', 'Types: deb-src', self::APT)], false];
        yield 'apt, the second stanza' => [$debian, [$sources => "Types: deb\nURIs: https://deb.debian.org/debian\n\n" . self::APT], true];
        yield 'apt, off in another stanza' => [$debian, [$sources => "Types: deb\nURIs: https://deb.debian.org/debian\nEnabled: no\n\n" . self::APT], true];
        yield 'apt, an address on a line of its own' => [$debian, [$sources => str_replace('URIs: ', "URIs:\n ", self::APT)], true];
        yield 'apt, a file apt ignores' => [$debian, [$sources . '.new' => self::APT], false];
        yield 'apt, one line' => [$debian, ['/etc/apt/sources.list.d/own.list' => "deb [signed-by=/k] https://packages.tabularr.com/apt stable main\n"], true];
        yield 'apt, one line commented out' => [$debian, ['/etc/apt/sources.list' => "# deb https://packages.tabularr.com/apt stable main\n"], false];
        yield 'apt, through a proxy' => [$debian, [$sources => str_replace('https://', 'http://cache:3142/', self::APT)], true];
        yield 'apt, another host' => [$debian, [$sources => str_replace('packages.tabularr.com', 'packages.tabularr.com.example.test', self::APT)], false];
        yield 'apt, another host and a comment' => [$debian, ['/etc/apt/sources.list' => "deb https://deb.debian.org/debian trixie main # https://packages.tabularr.com/apt\n"], false];
        yield 'apt, a name apt ignores' => [$debian, ['/etc/apt/sources.list.d/tabularr (1).sources' => self::APT], false];
        yield 'apt, for another architecture' => [$debian, [$sources => self::APT . "Architectures: arm64\n"], false];
        yield 'apt, for this architecture' => [$debian, [$sources => self::APT . "Architectures: arm64 amd64\n"], true];
        yield 'apt on a dnf host' => [HostDistribution::Fedora, [$sources => self::APT], false];

        $fedora = HostDistribution::Fedora;
        $repo = '/etc/yum.repos.d/tabularr.repo';
        $override = '/etc/dnf/repos.override.d/99-config_manager.repo';
        yield 'dnf, as the guide adds it' => [$fedora, [$repo => self::RPM], true];
        yield 'dnf on EL 8' => [HostDistribution::El8, [$repo => self::RPM], true];
        yield 'dnf, turned off' => [$fedora, [$repo => str_replace('enabled=1', 'enabled = 0', self::RPM)], false];
        yield 'dnf, on without saying so' => [$fedora, [$repo => str_replace("enabled=1\n", '', self::RPM)], true];
        yield 'dnf, another section is off' => [$fedora, [$repo => "[other]\nbaseurl=https://example.test\nenabled=0\n" . self::RPM], true];
        yield 'dnf, commented out' => [$fedora, [$repo => '#' . str_replace("\n", "\n#", self::RPM)], false];
        yield 'dnf, a second address' => [$fedora, [$repo => "[tabularr]\nbaseurl=https://example.test/rpm\n  https://packages.tabularr.com/rpm/x86_64\n"], true];
        yield 'dnf5, turned off by an override' => [$fedora, [$repo => self::RPM, $override => "[tabularr]\nenabled=0\n"], false];
        yield 'dnf5, an override of every repository' => [$fedora, [$repo => self::RPM, $override => "[*]\nenabled=false\n"], false];
        yield 'dnf5, an override of another' => [$fedora, [$repo => self::RPM, $override => "[updates]\nenabled=0\n"], true];
        yield 'dnf5, an override that hides another' => [$fedora, [$repo => self::RPM, '/usr/share/dnf5/repos.override.d/50-off.repo' => "[tabularr]\nenabled=0\n", '/etc/dnf/repos.override.d/50-off.repo' => "\n"], true];
        yield 'dnf5, turned on by an override' => [$fedora, [$repo => str_replace('enabled=1', 'enabled=0', self::RPM), $override => "[tabularr]\nenabled=1\n"], true];

        $leap = HostDistribution::OpenSuseLeap;
        $zypper = '/etc/zypp/repos.d/tabularr.repo';
        yield 'zypper, as the guide adds it' => [$leap, [$zypper => self::RPM], true];
        yield 'zypper on Tumbleweed' => [HostDistribution::OpenSuseTumbleweed, [$zypper => self::RPM], true];
        yield 'zypper, turned off' => [$leap, [$zypper => str_replace('enabled=1', 'enabled=0', self::RPM)], false];
        yield "zypper with dnf's file" => [$leap, [$repo => self::RPM], false];

        yield 'Arch' => [HostDistribution::Arch, [$sources => self::APT, $repo => self::RPM, $zypper => self::RPM], false];
        yield 'a container' => [HostDistribution::Container, [$sources => self::APT, $repo => self::RPM], false];
    }

    /** @param array<string, string> $files */
    #[DataProvider('configurations')]
    public function testTheHostsOwnConfigurationDecides(HostDistribution $distribution, array $files, bool $used): void
    {
        $root = $this->host($files);

        self::assertSame($used, new AppPackageRepository($root, $root . '/opt/tabularr', 'x86_64')->isUsedOn($distribution));
    }

    public function testAnArmComputerReadsItsOwnArchitecture(): void
    {
        $root = $this->host(['/etc/apt/sources.list.d/tabularr.sources' => self::APT . "Architectures: arm64\n"]);

        self::assertTrue(new AppPackageRepository($root, $root . '/opt/tabularr', 'aarch64')->isUsedOn(HostDistribution::Debian));
    }

    /** The package manager does not update a copy that runs from another folder. */
    public function testAProgramThePackageDidNotInstallNeverUsesIt(): void
    {
        $root = $this->host(['/etc/apt/sources.list.d/tabularr.sources' => self::APT]);
        mkdir($root . '/srv/tabularr', 0o777, true);

        self::assertFalse(new AppPackageRepository($root, $root . '/srv/tabularr')->isUsedOn(HostDistribution::Debian));
        self::assertFalse(new AppPackageRepository($root)->isUsedOn(HostDistribution::Debian));
        rmdir($root . '/opt/tabularr');
        self::assertFalse(new AppPackageRepository($root, $root . '/opt/tabularr')->isUsedOn(HostDistribution::Debian));
    }

    /** The host the app looks for is the one the repository is built for. */
    public function testTheBuildServesTheHostTheAppLooksFor(): void
    {
        $builder = (string) file_get_contents(dirname(__DIR__, 4) . '/deploy/repository/build_repository.py');

        self::assertStringContainsString('BASE_URL = "https://' . AppVersion::PACKAGE_HOST . '"', $builder);
    }

    /** @param array<string, string> $files */
    private function host(array $files): string
    {
        $root = $this->createTemporaryDirectory('host');
        mkdir($root . '/opt/tabularr', 0o777, true);
        foreach ($files as $path => $text) {
            is_dir(dirname($root . $path)) || mkdir(dirname($root . $path), 0o777, true);
            file_put_contents($root . $path, $text);
        }

        return $root;
    }
}
