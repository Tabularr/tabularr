<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Core\AppVersion;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackage;
use App\Tools\Provisioning\HostPackageManager;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMXPath;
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

    /** @return iterable<string, array{HostDistribution, string, list<string>}> */
    public static function mediaToolCallouts(): iterable
    {
        yield 'Debian' => [HostDistribution::Debian, 'Install them with this command:', ['sudo apt install ffmpeg mediainfo mkvtoolnix']];
        yield 'Fedora' => [HostDistribution::Fedora, 'Install them with these commands:', [
            'sudo dnf install https://mirrors.rpmfusion.org/free/fedora/rpmfusion-free-release-$(rpm -E %fedora).noarch.rpm',
            'sudo dnf install --allowerasing ffmpeg mediainfo mkvtoolnix',
        ]];
        yield 'EL9' => [HostDistribution::El9, 'Install them with these commands:', [
            'sudo dnf install epel-release',
            'sudo crb enable',
            'sudo dnf install https://mirrors.rpmfusion.org/free/el/rpmfusion-free-release-9.noarch.rpm',
            'sudo dnf install https://mkvtoolnix.download/almalinux/bunkus-org-repo-2-4.noarch.rpm',
            'sudo dnf install ffmpeg mediainfo mkvtoolnix',
        ]];
    }

    /** @param list<string> $commands */
    #[DataProvider('mediaToolCallouts')]
    public function testTheMediaToolsCalloutNamesThisHostsCommands(HostDistribution $distribution, string $lead, array $commands): void
    {
        $manager = new HostPackageManager($distribution, 'Rocky Linux 10.0 (Red Quartz)');
        $html = $this->renderer->render('partials/settings-managed-tools.php', [
            'supported'       => false,
            'rows'            => [],
            'anythingMissing' => true,
            'instruction'     => $manager->instruction(HostPackage::mediaTools()),
            'csrfToken'       => 'csrf-token',
        ]);

        $xpath = self::xpath($html);
        self::assertSame([$lead], self::texts($xpath, '//span[@class="command-lead__text"]'));
        self::assertSame($commands, self::texts($xpath, '//code[@class="command-block__line"]'));
        self::assertSame($distribution === HostDistribution::Debian, str_contains($html, 'apt install'));
    }

    /** The key questions dnf asks and the keys' fingerprints open from the help icon beside the commands. */
    public function testTheKeyNotesOpenFromTheHelpIcon(): void
    {
        $html = $this->renderer->render('partials/settings-managed-tools.php', [
            'supported'       => false,
            'rows'            => [],
            'anythingMissing' => true,
            'instruction'     => new HostPackageManager(HostDistribution::El9, 'Rocky Linux 9')->instruction(HostPackage::mediaTools()),
            'csrfToken'       => 'csrf-token',
        ]);

        $notes = self::texts(self::xpath($html), '//span[@data-help-body]/span');
        self::assertCount(4, $notes);
        self::assertStringContainsString('These questions are expected, so answer y to each of them.', $notes[0]);
        self::assertStringContainsString('fingerprint FF8A D134 4597 106E CE81 3B91 8A38 72BF 3228 467C', $notes[1]);
    }

    /** @return iterable<string, array{HostDistribution, string}> */
    public static function mediaToolSentences(): iterable
    {
        yield 'the container image' => [
            HostDistribution::Container,
            'The&nbsp;published image includes ffmpeg, mediainfo, and mkvtoolnix, so pull it again or add them to your own image.',
        ];
        yield 'EL10, not covered' => [
            HostDistribution::Uncovered,
            'Install ffmpeg, mediainfo, and mkvtoolnix with your system&#039;s package manager. Tabularr has no commands for Rocky Linux 10.0 (Red Quartz).',
        ];
    }

    #[DataProvider('mediaToolSentences')]
    public function testAHostWithoutCommandsReadsItsSentence(HostDistribution $distribution, string $expected): void
    {
        $html = $this->renderer->render('partials/settings-managed-tools.php', [
            'supported'       => false,
            'rows'            => [],
            'anythingMissing' => true,
            'instruction'     => new HostPackageManager($distribution, 'Rocky Linux 10.0 (Red Quartz)')->instruction(HostPackage::mediaTools()),
            'csrfToken'       => 'csrf-token',
        ]);

        self::assertStringContainsString($expected, self::collapse($html));
        self::assertStringNotContainsString('command-block', $html);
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

        self::assertSame(['sudo apt install mkvtoolnix'], self::texts(self::xpath($html), '//code[@class="command-block__line"]'));
        self::assertStringNotContainsString('ffmpeg', $html);
    }

    /** @return iterable<string, array{HostDistribution, list<string>}> */
    public static function updateNotices(): iterable
    {
        yield 'Debian' => [HostDistribution::Debian, [
            'cd "$(mktemp -d)"',
            'wget -O Tabularr.0.2.0.5-beta.amd64.deb https://example.test/Tabularr.0.2.0.5-beta.amd64.deb',
            "echo '0000000000000000000000000000000000000000000000000000000000000000 *Tabularr.0.2.0.5-beta.amd64.deb' | sha256sum --check && sudo apt install ./Tabularr.0.2.0.5-beta.amd64.deb",
        ]];
        yield 'EL9' => [HostDistribution::El9, [
            'cd "$(mktemp -d)"',
            'curl -fLo Tabularr.0.2.0.5-beta.x86_64.rpm https://example.test/Tabularr.0.2.0.5-beta.x86_64.rpm',
            "echo '0000000000000000000000000000000000000000000000000000000000000000 *Tabularr.0.2.0.5-beta.x86_64.rpm' | sha256sum --check && sudo dnf install ./Tabularr.0.2.0.5-beta.x86_64.rpm",
        ]];
        yield 'the container image' => [HostDistribution::Container, ['docker compose pull', 'docker compose up -d']];
    }

    /** @param list<string> $commands */
    #[DataProvider('updateNotices')]
    public function testTheUpdateCardNamesThisHostsWayToInstallARelease(HostDistribution $distribution, array $commands): void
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
            'throughTray'      => false,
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

        self::assertSame($commands, self::texts(self::xpath($html), '//code[@class="command-block__line"]'));
        self::assertStringNotContainsString('apt upgrade', $html);
        self::assertStringContainsString('The request names no version, account, or library, and example.test sees only the internet address it comes from.', self::collapse($html));
    }

    /** A service on an account that is not an administrator says what Install Update does there, as every other installation does. */
    public function testAnInstallThroughTheTraySaysWhatInstallUpdateDoes(): void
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
            'throughTray'    => true,
            'installSentence' => 'Install Update downloads the installer and checks it against the signed update feed, and then the Tabularr tray icon asks a person signed in to Windows to allow it.',
            'manualUpdate'   => null,
            'configured'     => true,
            'channelPin'     => '',
            'channelChoices' => [],
            'csrfToken'      => 'csrf-token',
        ]);

        self::assertStringContainsString(
            'Install Update downloads the installer and checks it against the signed update feed, and then the Tabularr tray icon asks a person signed in to Windows to allow it.',
            self::collapse($html),
        );
        self::assertStringNotContainsString('gives you the verified file to run, because', $html);
    }

    private static function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NOERROR);

        return new DOMXPath($document);
    }

    /** @return list<string> */
    private static function texts(DOMXPath $xpath, string $query): array
    {
        $texts = [];
        foreach ($xpath->query($query) ?: [] as $node) {
            self::assertInstanceOf(\DOMNode::class, $node);
            $texts[] = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $node->nodeValue));
        }

        return $texts;
    }

    private static function collapse(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $html));
    }
}
