<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Core\AppVersion;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackage;
use App\Tools\Provisioning\HostPackageManager;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The install commands Settings → Media Tools and the update card show, per distribution.
 *
 * Both read {@see HostPackageManager}, so a `.rpm` host reads dnf where both used to say apt.
 */
final class SettingsInstallInstructionTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views');
    }

    /** @return iterable<string, array{HostDistribution, string}> */
    public static function mediaToolCallouts(): iterable
    {
        yield 'Debian' => [HostDistribution::Debian, 'Install them with <code>sudo apt install ffmpeg mediainfo mkvtoolnix</code>.'];
        yield 'Fedora' => [
            HostDistribution::Fedora,
            'Install them with <code>sudo dnf install https://mirrors.rpmfusion.org/free/fedora/rpmfusion-free-release-$(rpm -E %fedora).noarch.rpm</code>, then <code>sudo dnf install --allowerasing ffmpeg mediainfo mkvtoolnix</code>. dnf&nbsp;asks you to accept the signing key of RPM Fusion, the repository these commands add. This&nbsp;question is expected, so answer y.',
        ];
        yield 'EL9' => [
            HostDistribution::El9,
            'Install them with <code>sudo dnf install epel-release</code>, then <code>sudo crb enable</code>, then <code>sudo dnf install https://mirrors.rpmfusion.org/free/el/rpmfusion-free-release-9.noarch.rpm</code>, then <code>sudo dnf install https://mkvtoolnix.download/almalinux/bunkus-org-repo-2-4.noarch.rpm</code>, then <code>sudo dnf install ffmpeg mediainfo mkvtoolnix</code>. dnf&nbsp;asks you to accept the signing key of each repository these commands add, which are those of EPEL, RPM Fusion, and MKVToolNix. These&nbsp;questions are expected, so answer y to each of them. The&nbsp;EPEL repository is signed by the Fedora EPEL 9&nbsp;key 0x3228467C, fingerprint FF8A D134 4597 106E CE81 3B91 8A38 72BF 3228 467C. The&nbsp;RPM Fusion repository is signed by the RPM Fusion free key for EL 9, 0x296458F3, fingerprint EDC0 0FE7 418C 9DF7 EF49 91A4 7403&nbsp;EA33 2964 58F3. The&nbsp;MKVToolNix repository is signed by the bunkus.org RPM signing key 0x10C052A6, fingerprint EB24 BCA1 4BA6 A24F 1427 6FEE 16D2 F5DC 10C0 52A6.',
        ];
        yield 'the container image' => [
            HostDistribution::Container,
            'The&nbsp;published image includes ffmpeg, mediainfo, and mkvtoolnix, so pull it again or add them to your own image.',
        ];
        yield 'EL10, not covered' => [
            HostDistribution::Uncovered,
            'Install ffmpeg, mediainfo, and mkvtoolnix with your system&#039;s package manager. Tabularr has no commands for Rocky Linux 10.0 (Red Quartz).',
        ];
    }

    #[DataProvider('mediaToolCallouts')]
    public function testTheMediaToolsCalloutNamesThisHostsCommands(HostDistribution $distribution, string $expected): void
    {
        $manager = new HostPackageManager($distribution, 'Rocky Linux 10.0 (Red Quartz)');
        $html = $this->renderer->render('partials/settings-managed-tools.php', [
            'supported'       => false,
            'rows'            => [],
            'anythingMissing' => true,
            'instruction'     => $manager->instruction(HostPackage::mediaTools()),
            'csrfToken'       => 'csrf-token',
        ]);

        self::assertStringContainsString($expected, self::collapse($html));
        self::assertSame($distribution === HostDistribution::Debian, str_contains($html, 'apt install'));
    }

    /** With every tool present the callout says where tools come from and names no command. */
    public function testTheMediaToolsCalloutWithNothingMissingNamesNoCommand(): void
    {
        $html = self::collapse($this->renderer->render('partials/settings-managed-tools.php', [
            'supported'       => false,
            'rows'            => [],
            'anythingMissing' => false,
            'instruction'     => null,
            'csrfToken'       => 'csrf-token',
        ]));

        self::assertStringContainsString('FFmpeg, MediaInfo, and MKVToolNix come from the system or the container image', $html);
        self::assertStringNotContainsString('<code>', $html);
        self::assertStringNotContainsString('Install', $html);
    }

    /** The closing line names the install buttons only while a row offers one for a tool of the user's own. */
    public function testTheAvailableLineNamesTheInstallButtonsOnlyWhenARowOffersOne(): void
    {
        $row = ['label' => 'FFmpeg', 'package' => 'ffmpeg', 'runnable' => true, 'actionLabel' => 'Install'];
        $data = ['supported' => true, 'anythingMissing' => false, 'instruction' => null, 'csrfToken' => 'csrf-token'];

        $ownCopy = self::collapse($this->renderer->render('partials/settings-managed-tools.php', [
            'rows' => [['actionable' => true, 'providedBySystem' => true] + $row],
        ] + $data));
        $managed = self::collapse($this->renderer->render('partials/settings-managed-tools.php', [
            'rows' => [['actionable' => false, 'providedBySystem' => false] + $row],
        ] + $data));

        self::assertStringContainsString('FFmpeg, MediaInfo, and MKVToolNix are available. The install buttons above', $ownCopy);
        self::assertStringContainsString('FFmpeg, MediaInfo, and MKVToolNix are available.', $managed);
        self::assertStringNotContainsString('The install buttons above', $managed);
    }

    /** The badge names the copy that runs, whatever this app installed beside it. */
    public function testTheBadgeNamesTheCopyThatRuns(): void
    {
        $badge = function (array $row): string {
            $html = $this->renderer->render('partials/settings-managed-tools.php', [
                'supported' => true, 'instruction' => null, 'anythingMissing' => false, 'csrfToken' => 'csrf-token',
                'rows' => [['label' => 'MediaInfo', 'package' => 'mediainfo', 'state' => 'up-to-date', 'runnable' => true, 'installedVersion' => '26.05', ...$row]],
            ]);

            return preg_match('/Ready, [^<]+/', self::collapse($html), $match) === 1 ? trim($match[0]) : '';
        };

        self::assertSame('Ready, your own copy', $badge(['runsManagedCopy' => false, 'version' => '']));
        // The version is the tool's, so the chip names who installed the copy and holds no number.
        self::assertSame('Ready, installed by Tabularr', $badge(['runsManagedCopy' => true, 'version' => '26.05']));
    }

    /** One missing tool is the one the callout names. */
    public function testTheMediaToolsCalloutNamesOnlyTheMissingTool(): void
    {
        $manager = new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)');
        $html = self::collapse($this->renderer->render('partials/settings-managed-tools.php', [
            'supported'       => false,
            'rows'            => [],
            'anythingMissing' => true,
            'instruction'     => $manager->instruction([HostPackage::MkvToolNix]),
            'csrfToken'       => 'csrf-token',
        ]));

        self::assertStringContainsString('Install it with <code>sudo apt install mkvtoolnix</code>.', $html);
        self::assertStringNotContainsString('ffmpeg', $html);
    }

    /** @return iterable<string, array{HostDistribution, string}> */
    public static function updateNotices(): iterable
    {
        yield 'Debian' => [HostDistribution::Debian, 'Run <code>cd &quot;$(mktemp -d)&quot;</code>, then <code>wget -O Tabularr.0.2.0.5-beta.amd64.deb https://example.test/Tabularr.0.2.0.5-beta.amd64.deb</code>, then <code>echo &#039;0000000000000000000000000000000000000000000000000000000000000000 *Tabularr.0.2.0.5-beta.amd64.deb&#039; | sha256sum --check &amp;&amp; sudo apt install ./Tabularr.0.2.0.5-beta.amd64.deb</code>.'];
        yield 'EL9' => [HostDistribution::El9, 'Run <code>cd &quot;$(mktemp -d)&quot;</code>, then <code>curl -fLo Tabularr.0.2.0.5-beta.x86_64.rpm https://example.test/Tabularr.0.2.0.5-beta.x86_64.rpm</code>, then <code>echo &#039;0000000000000000000000000000000000000000000000000000000000000000 *Tabularr.0.2.0.5-beta.x86_64.rpm&#039; | sha256sum --check &amp;&amp; sudo dnf install ./Tabularr.0.2.0.5-beta.x86_64.rpm</code>.'];
        yield 'the container image' => [HostDistribution::Container, 'In the folder that holds compose.yaml, run <code>docker compose pull</code>, then <code>docker compose up -d</code>.'];
    }

    #[DataProvider('updateNotices')]
    public function testTheUpdateCardNamesThisHostsWayToInstallARelease(HostDistribution $distribution, string $expected): void
    {
        $html = $this->renderer->render('partials/settings/status/update-card.php', [
            'state'          => 'available',
            'currentVersion' => '0.1.0-beta',
            'latestVersion'  => '0.2.0-beta',
            'channel'        => AppVersion::channelKey(),
            'checkedAt'      => '',
            'notesUrl'       => '',
            'error'          => '',
            'canApply'       => false,
            'byHandOff'      => false,
            'manualUpdate'   => new HostPackageManager($distribution, 'the host')->appUpdate(match ($distribution) {
                HostDistribution::Debian => 'https://example.test/Tabularr.0.2.0.5-beta.amd64.deb',
                HostDistribution::El9    => 'https://example.test/Tabularr.0.2.0.5-beta.x86_64.rpm',
                default                  => '',
            }, str_repeat('0', 64)),
            'feedHost'       => 'example.test',
            'configured'     => true,
            'channelPin'     => '',
            'channelChoices' => [],
            'csrfToken'      => 'csrf-token',
        ]);

        self::assertStringContainsString($expected, self::collapse($html));
        self::assertStringNotContainsString('apt upgrade', $html);
        self::assertStringContainsString('The request names no version, account, or library, and example.test sees only the internet address it comes from.', self::collapse($html));
    }

    /** The Desktop shape and a service on a scoped account share one sentence, true for both. */
    public function testAHandOffInstallSaysItGivesTheVerifiedFileAndWhy(): void
    {
        $html = $this->renderer->render('partials/settings/status/update-card.php', [
            'state'          => 'available',
            'currentVersion' => '0.1.0-beta',
            'latestVersion'  => '0.2.0-beta',
            'channel'        => AppVersion::channelKey(),
            'checkedAt'      => '',
            'notesUrl'       => '',
            'error'          => '',
            'canApply'       => true,
            'byHandOff'      => true,
            'manualUpdate'   => null,
            'configured'     => true,
            'channelPin'     => '',
            'channelChoices' => [],
            'csrfToken'      => 'csrf-token',
        ]);

        self::assertStringContainsString(
            'Downloads and verifies the update, then gives you the verified file to run, because this '
            . 'installation does not run with the administrator rights the installer needs.',
            self::collapse($html),
        );
        self::assertStringNotContainsString('your Windows account', $html);
    }

    private static function collapse(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $html));
    }
}
