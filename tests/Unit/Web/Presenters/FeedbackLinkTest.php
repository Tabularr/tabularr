<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\AppVersion;
use App\Core\Lifecycle\InstallShape;
use App\Core\Platform\HostPlatform;
use App\Core\Platform\WindowsVersion;
use App\Tools\Provisioning\AppInstall;
use App\Tools\Provisioning\HostPackageManager;
use App\Web\Presenters\FeedbackLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds the feedback link to its address, and to what it says of each install.
 */
final class FeedbackLinkTest extends TestCase
{
    private const string DEBIAN = "PRETTY_NAME=\"Debian GNU/Linux 13 (trixie)\"\nID=debian\n";


    /** @return iterable<string, array{HostPackageManager, InstallShape|null, bool, string, string}> */
    public static function installs(): iterable
    {
        yield 'Debian' => [HostPackageManager::forHost(HostPlatform::Linux, self::DEBIAN, false), null, true, 'Debian GNU/Linux 13 (trixie)', '.deb package'];
        yield 'Fedora' => [HostPackageManager::forHost(HostPlatform::Linux, "PRETTY_NAME=\"Fedora Linux 44\"\nID=fedora\n", false), null, true, 'Fedora Linux 44', '.rpm package'];
        yield 'Arch' => [HostPackageManager::forHost(HostPlatform::Linux, "PRETTY_NAME=\"Arch Linux\"\nID=arch\n", false), null, true, 'Arch Linux', 'Arch package'];
        yield 'another Linux' => [HostPackageManager::forHost(HostPlatform::Linux, "PRETTY_NAME=\"Void\"\nID=void\n", false), null, true, 'Void', 'package'];
        yield 'Docker' => [HostPackageManager::forHost(HostPlatform::Linux, self::DEBIAN, true, AppInstall::Docker), null, true, 'Linux', 'Docker'];
        yield 'Podman' => [HostPackageManager::forHost(HostPlatform::Linux, self::DEBIAN, true, AppInstall::Podman), null, true, 'Linux', 'Podman'];
        yield 'a Windows service' => [HostPackageManager::forHost(HostPlatform::Windows, '', false), InstallShape::Service, true, 'Windows 11 Pro build 22631', 'Tabularr Server (Windows service)'];
        yield 'Windows Desktop' => [HostPackageManager::forHost(HostPlatform::Windows, '', false), InstallShape::Desktop, true, 'Windows 11 Pro build 22631', 'Tabularr Desktop'];
        yield 'Windows with no shape' => [HostPackageManager::forHost(HostPlatform::Windows, '', false), null, true, 'Windows 11 Pro build 22631', 'Windows installer'];
        yield 'the Mac app' => [HostPackageManager::forHost(HostPlatform::MacOs, '', false, AppInstall::MacApp), null, true, 'macOS (Darwin 26.1.0)', 'Mac app'];
        yield 'Homebrew' => [HostPackageManager::forHost(HostPlatform::MacOs, '', false), null, true, 'macOS (Darwin 26.1.0)', 'Homebrew'];
        yield 'a checkout' => [HostPackageManager::forHost(HostPlatform::Windows, '', false), InstallShape::Desktop, false, 'Windows 11 Pro build 22631', 'source'];
    }

    #[DataProvider('installs')]
    public function testEachInstallIsNamedBehindTheHash(HostPackageManager $host, ?InstallShape $shape, bool $isPackaged, string $system, string $install): void
    {
        $url = FeedbackLink::of('0.1.0.12600-beta', $host, $shape, $isPackaged, new WindowsVersion('Windows 11 Pro', '23H2', 22631, 4460), '26.1.0')->url();

        self::assertStringStartsWith(AppVersion::FEEDBACK_URL . '#version=', $url);
        self::assertSame('/feedback', parse_url($url, PHP_URL_PATH));
        self::assertNull(parse_url($url, PHP_URL_QUERY), 'A server receives the query.');
        parse_str((string) parse_url($url, PHP_URL_FRAGMENT), $details);
        self::assertSame(['version' => '0.1.0.12600-beta', 'system' => $system, 'install' => $install], $details);
    }

    public function testAValueIsHeldToWhatTheFormTakes(): void
    {
        $host = HostPackageManager::forHost(HostPlatform::Linux, 'PRETTY_NAME="Bad & <b> ' . str_repeat('long ', 20) . "\"\nID=void\n", false);
        $url  = FeedbackLink::of('0.1.0', $host, null, true, null, '')->url();
        parse_str((string) parse_url($url, PHP_URL_FRAGMENT), $details);

        self::assertIsString($details['system']);
        self::assertStringStartsWith('Bad b long long', $details['system']);
        self::assertMatchesRegularExpression('~^[\w .()+/-]{1,60}$~D', $details['system']);
        self::assertStringContainsString('/^[\w .()+/-]{1,60}$/', (string) file_get_contents(dirname(__DIR__, 4) . '/feedback/public/assets/feedback.js'), 'The form takes other values than the link sends.');
    }

    public function testThisInstallHasALink(): void
    {
        parse_str((string) parse_url(FeedbackLink::ofThisInstall()->url(), PHP_URL_FRAGMENT), $details);

        self::assertSame(['version', 'system', 'install'], array_keys($details));
        self::assertSame(AppVersion::full(), $details['version']);
    }
}
