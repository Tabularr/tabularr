<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Config\Deployment\ClaimCodeCommand;
use App\Config\Deployment\ClaimCodeSwitch;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\TestCase;

/**
 * Holds the guide page on the optional claim code to what Tabularr prints and reads, and every
 * install guide to the sentence that the first person who opens a new install sets up its sign-in,
 * with a link to the page and none of the claim code's steps, because the claim code is off by default.
 */
final class ClaimCodeGuideTest extends TestCase
{
    private const string GUIDES = __DIR__ . '/../../../site/content/guides/getting-started';

    /** The guide pages that end with a new install's first visit. */
    private const array INSTALL_GUIDES = [
        'debian-and-ubuntu.md',
        'fedora-rocky-and-rhel.md',
        'opensuse.md',
        'arch-linux.md',
        'windows-installer.md',
        'docker-desktop-on-windows.md',
        'mac-app.md',
        'homebrew-on-a-mac.md',
        'docker-desktop-on-a-mac.md',
        'install-with-docker.md',
        'install-with-rootless-podman.md',
    ];

    public function testThePageNamesEveryCommandThatPrintsTheCode(): void
    {
        $page = $this->read('claim-code.md');

        foreach ([
            ClaimCodeCommand::forFile(ClaimCodeCommand::LINUX_PACKAGE_FILE, HostPlatform::Linux, ''),
            ClaimCodeCommand::forFile('C:\\ProgramData\\Tabularr\\claim-code.txt', HostPlatform::Windows, ''),
            ClaimCodeCommand::forFile('/Users/someone/Library/Application Support/Tabularr/claim-code.txt', HostPlatform::MacOs, '/Users/someone'),
            ClaimCodeCommand::forContainer('/data/claim-code.txt', false),
        ] as $command) {
            self::assertStringContainsString($command, $page, 'The claim code page does not name the command Tabularr prints.');
        }
        self::assertStringContainsString('*Enter the Claim Code*', $page);
    }

    /** Each kind of install has its one way to turn the claim code on before the first start. */
    public function testThePageNamesEveryWayToTurnTheClaimCodeOn(): void
    {
        $page = $this->read('claim-code.md');

        foreach ([
            'echo ' . ClaimCodeSwitch::ENV_VAR . '=1 | sudo tee /etc/default/tabularr',
            'echo ' . ClaimCodeSwitch::ENV_VAR . '=1 | sudo tee /etc/sysconfig/tabularr',
            '/CLAIMCODE',
            'launchctl setenv ' . ClaimCodeSwitch::ENV_VAR . ' 1',
            ClaimCodeSwitch::ENV_VAR . ': "1"',
            '-e ' . ClaimCodeSwitch::ENV_VAR . '=1',
            'Environment=' . ClaimCodeSwitch::ENV_VAR . '=1',
        ] as $way) {
            self::assertStringContainsString($way, $page);
        }
    }

    public function testEveryInstallGuideSaysWhoSetsUpSignInAndLinksToThePage(): void
    {
        $missing = [];
        $steps = [];
        foreach (self::INSTALL_GUIDES as $guide) {
            $text = $this->read($guide);
            if (!str_contains($text, '(claim-code.md') || !str_contains($text, 'The first person who opens a new install sets up its sign-in')) {
                $missing[] = $guide;
            }
            if (str_contains($text, 'claim-code.txt') || str_contains($text, '*Claim*') || str_contains($text, 'Once claimed')) {
                $steps[] = $guide;
            }
        }

        self::assertSame([], $missing, 'These install guides do not say who sets up sign-in, or do not link to the claim code page.');
        self::assertSame([], $steps, 'These install guides still walk through the claim code, which is off by default.');
    }

    /**
     * The claim code page tells a person to remove the `#` before the claim code line of a compose
     * file or a quadlet, so every whole compose file and quadlet a guide pastes carries that line
     * commented out, exactly as the shipped `deploy/docker/compose.yaml` and
     * `deploy/podman/tabularr.container` carry it. A guide's file without it leaves a newcomer who
     * copied the guide with nothing to uncomment. Every guide page is read, not only the install
     * guides, because a page such as the one on a reverse proxy gives a whole compose file that a
     * new install can start from as well.
     */
    public function testEveryFileAGuidePastesHasTheClaimCodeLineThePageSaysToUncomment(): void
    {
        $root = __DIR__ . '/../../..';
        $shapes = [
            'compose' => [
                'shipped' => $root . '/deploy/docker/compose.yaml',
                'line' => '# ' . ClaimCodeSwitch::ENV_VAR . ': "1"',
                'block' => '/```yaml title="compose\.yaml"\n(services:\n  tabularr:\n.*?)```/s',
            ],
            'quadlet' => [
                'shipped' => $root . '/deploy/podman/tabularr.container',
                'line' => '# Environment=' . ClaimCodeSwitch::ENV_VAR . '=1',
                'block' => '/```ini title="tabularr\.container"\n(\[Unit\].*?\[Container\].*?)```/s',
            ],
        ];

        $page = $this->read('claim-code.md');
        self::assertStringContainsString('the file has the line ready under `environment:`, so remove the `#` before it', $page);
        self::assertStringContainsString('remove the `#` before the line `Environment=' . ClaimCodeSwitch::ENV_VAR . '=1`', $page);

        $missing = [];
        $blocks = 0;
        foreach ($shapes as $shape => $spec) {
            $shipped = file_get_contents($spec['shipped']);
            self::assertIsString($shipped);
            self::assertMatchesRegularExpression(
                '/^\s*' . preg_quote($spec['line'], '/') . '$/m',
                $shipped,
                "The shipped {$shape} no longer carries the claim code line the page says to uncomment.",
            );
            foreach ($this->everyGuide() as $guide) {
                preg_match_all($spec['block'], $this->read($guide), $found);
                foreach ($found[1] as $index => $block) {
                    $blocks++;
                    if (preg_match('/^\s*' . preg_quote($spec['line'], '/') . '$/m', $block) !== 1) {
                        $missing[] = "{$guide}, {$shape} " . ($index + 1);
                    }
                }
            }
        }

        self::assertGreaterThanOrEqual(4, $blocks, 'The guides no longer hold the compose files and the quadlet this test reads.');
        self::assertSame([], $missing, 'These files a guide pastes lack the commented claim code line the claim code page says to uncomment.');
    }

    /** @return list<string> Every guide page, as a path under the guides folder's getting-started/ */
    private function everyGuide(): array
    {
        $guides = [];
        $root = dirname(self::GUIDES);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'md') {
                $guides[] = '../' . strtr(substr($file->getPathname(), strlen($root) + 1), chr(92), '/');
            }
        }
        sort($guides);
        self::assertContains('../getting-started/install-with-docker.md', $guides, 'The guides folder could not be read, so this test reads nothing.');

        return $guides;
    }

    private function read(string $file): string
    {
        $text = file_get_contents(self::GUIDES . '/' . $file);
        self::assertIsString($text, "{$file} has moved.");

        return $text;
    }
}
