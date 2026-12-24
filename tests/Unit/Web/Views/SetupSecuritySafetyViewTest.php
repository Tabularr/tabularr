<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\Cast;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackage;
use App\Tools\Provisioning\HostPackageManager;
use App\Web\Config\Icon;
use App\Web\Setup\SetupSecurityStep;
use App\Web\Setup\SetupStep;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The setup's Security and Safety steps as the visitor reads them: which choices show on each
 * install shape, what each card writes, which form posts where, and the Media Tools list where
 * the installer downloads builds and where the system's package manager installs them.
 */
final class SetupSecuritySafetyViewTest extends TestCase
{
    public function testAServiceOffersTwoChoicesAndSaysWhyThisComputerOnlyIsMissing(): void
    {
        $xpath = $this->xpath($this->security());

        self::assertSame(['local_network', 'anywhere'], $this->values($xpath, '//input[@name="who_can_connect"]'));
        self::assertSame('local_network', $this->attribute($xpath, '//input[@name="who_can_connect"][@checked]', 'value'));
        self::assertStringContainsString(
            'Here Tabularr runs as a service, which answers on every network address.',
            $this->text($xpath, '//p[contains(@class, "setup-why")]'),
        );
        self::assertSame(
            ['network_access' => 'anywhere'],
            json_decode($this->attribute($xpath, '//input[@value="anywhere"]', 'data-setup-sets'), true),
        );
        self::assertSame(0, $this->hits($xpath, '//input[@name="listen_scope"]'));
        self::assertSame('Sets Network Access on the Security page.', $this->text($xpath, '//section[2]/p[@class="setup-section__desc"]'));
    }

    public function testADesktopServerOffersThreeChoicesEachWritingBothKeys(): void
    {
        $xpath = $this->xpath($this->security([
            'desktop' => true,
            'missingChoice' => '',
            'hidden' => [...self::HIDDEN, 'listen_scope'],
            'choices' => [
                self::choice('this_computer', 'This Computer Only', true, ['listen_scope' => 'this_computer', 'network_access' => 'local_only']),
                self::choice('local_network', 'Local Network Only', false, ['listen_scope' => 'network', 'network_access' => 'local_only']),
                self::choice('anywhere', 'Anywhere', false, ['listen_scope' => 'network', 'network_access' => 'anywhere']),
            ],
        ]));

        self::assertSame(['this_computer', 'local_network', 'anywhere'], $this->values($xpath, '//input[@name="who_can_connect"]'));
        self::assertSame(1, $this->hits($xpath, '//input[@type="hidden"][@name="listen_scope"][@disabled]'));
        self::assertSame(0, $this->hits($xpath, '//p[contains(@class, "setup-why")]'));
        self::assertStringContainsString('takes effect when Tabularr restarts', $this->text($xpath, '//section[2]/p[@class="setup-section__desc"]'));
    }

    /** A field nothing set posts nothing, so the save keeps what another tab stored meanwhile. */
    public function testAFieldTheStepDoesNotSetPostsNothing(): void
    {
        $xpath = $this->xpath($this->security());

        self::assertSame('/settings/security/save', $this->attribute($xpath, '//form[@data-setup-form]', 'data-save-url'));
        self::assertSame(self::HIDDEN, $this->values($xpath, '//input[@type="hidden"][@disabled]', 'name'));
        self::assertSame(0, $this->hits($xpath, '//input[@type="hidden"][not(@disabled)]'));
        self::assertSame(1, $this->hits($xpath, '//input[@name="username"][@data-setup-when-changed]'));
    }

    public function testAPasswordTypedWhileSignInIsOffTurnsItOnWithTheLoginPage(): void
    {
        $xpath = $this->xpath($this->security());

        self::assertSame(
            ['authentication_method' => 'forms', 'authentication_required' => 'enabled'],
            json_decode($this->attribute($xpath, '//input[@name="password"]', 'data-setup-sets'), true),
        );
        self::assertStringContainsString('Leaving both password fields blank keeps sign-in off', $this->text($xpath, '//section[1]/p'));
        self::assertSame(0, $this->hits($xpath, '//input[@name="current_password"]'));
    }

    public function testWithSignInOnBlankFieldsKeepThePasswordAndNothingTurnsItOff(): void
    {
        $html = $this->security([
            'signInOn' => true,
            'signInSaved' => true,
            'asksCurrentPassword' => true,
            'accountDesc' => 'Sign-in is on. Leave both password fields blank to keep the current password.',
            'username' => 'alex',
            'signInSets' => [],
            'hidden' => ['network_access'],
        ]);
        $xpath = $this->xpath($html);

        self::assertSame('Sign-in is on. Leave both password fields blank to keep the current password.', $this->text($xpath, '//section[1]/p'));
        self::assertSame(1, $this->hits($xpath, '//input[@type="password"][@name="current_password"]'));
        self::assertSame('New Password', $this->text($xpath, '//label[@for="setup-password"]'));
        self::assertSame('', $this->attribute($xpath, '//input[@name="password"]', 'data-setup-sets'));
        self::assertSame(SetupSecurityStep::SAVED_SIGN_IN_HINT, $this->attribute($xpath, '//input[@name="password"]', 'placeholder'));
        self::assertSame('alex', $this->attribute($xpath, '//input[@name="username"]', 'value'));
        self::assertStringNotContainsString('"none"', $html);
        self::assertStringNotContainsString('value="none"', $html);
    }

    public function testAnywhereOverPlainHttpShowsTheWarningAndAsksOnSaveOnlyForThatChoice(): void
    {
        $xpath = $this->xpath($this->security(['plainHttpWarning' => true]));

        $section = $this->element($xpath, '//section[@data-setup-when="network_access=anywhere"]');
        self::assertTrue($section->hasAttribute('hidden'));
        self::assertStringContainsString('HTTPS, Cloudflare Tunnel, or a VPN such as Tailscale', $section->textContent);
        // The risk is a device outside the network, not this page, because the desktop window
        // always talks to Tabularr over plain HTTP on this computer, which is safe.
        self::assertStringContainsString('Tabularr answers over plain HTTP, so a password typed on a device outside your network', $section->textContent);
        self::assertStringNotContainsString('This page', $section->textContent);
        self::assertStringContainsString('asks you to confirm once', $section->textContent);
        self::assertSame(1, $this->hits($xpath, '//form[@data-setup-plain-http]'));
        self::assertSame(0, $this->hits($xpath, '//input[@name="accept_plain_http"]'));

        self::assertSame(0, $this->hits($this->xpath($this->security()), '//form[@data-setup-plain-http]'));
    }

    public function testARelayedInstallSaysAPasswordIsWhatProtectsIt(): void
    {
        $xpath = $this->xpath($this->security(['relay' => 'Docker Desktop']));

        self::assertStringContainsString(
            'Docker Desktop gives every visitor the same address',
            $this->text($xpath, '//section[2]//div[contains(@class, "callout")]'),
        );
    }

    public function testEachSafetyPartPostsToTheSaveOfThePageThatHoldsIt(): void
    {
        $xpath = $this->xpath($this->safety());

        self::assertSame(
            ['/settings/general/save', '/partials/settings/install-tool', '/settings/trash/save'],
            $this->values($xpath, '//form[@data-setup-form]', 'data-save-url'),
        );
        self::assertSame('package', $this->attribute($xpath, '//form[@data-setup-each]', 'data-setup-each'));
        self::assertSame(1, $this->hits($xpath, '//form[@data-setup-each][@data-setup-pending]'));
        self::assertSame(['1', '0'], $this->values($xpath, '//input[@name="library_read_only"]'));
        self::assertSame(['0', '1'], $this->values($xpath, '//input[@name="tasks_outside_libraries"]'));
        self::assertSame(
            ['install', 'wait-when-unsure', 'always-wait'],
            $this->values($xpath, '//form[@data-save-url="/settings/general/save"]//div[@data-setup-muted-when="library_read_only=1"]//input[@name="tasks.default_finished_output"]'),
            'Finished Output posts with the General page, dimmed while nothing can write.',
        );
        self::assertSame('trash_dir', $this->attribute($xpath, '//form[@data-save-url="/settings/trash/save"]//input[@type="text"]', 'name'));
    }

    /**
     * The Trash Directory field carries a Recommended badge, and its help says that without it
     * each library gets a .trash folder of its own.
     */
    public function testTheTrashDirectoryIsRecommendedAndSaysWhatBlankDoes(): void
    {
        $xpath = $this->xpath($this->safety());

        self::assertSame(1, $this->hits($xpath, '//form[@data-save-url="/settings/trash/save"]//h3[label[@for="setup-trash-dir"]]/span[contains(@class, "badge")][normalize-space()="Recommended"]'));
        $help = trim(Cast::toString($xpath->evaluate('string(//form[@data-save-url="/settings/trash/save"]//p[contains(@class, "setup-section__desc")])')));
        self::assertStringContainsString('Without one, each library gets a hidden .trash folder of its own at the top of its folder', $help);
    }

    public function testReadOnlyKeepsEveryToolInViewAndCheckable(): void
    {
        $xpath = $this->xpath($this->safety());

        self::assertSame(['mediainfo', 'ffmpeg', 'mkvtoolnix'], $this->values($xpath, '//input[@name="package"]'));
        self::assertSame(['mediainfo', 'ffmpeg'], $this->values($xpath, '//input[@name="package"][@checked]'));
        self::assertSame(['ffmpeg'], $this->values($xpath, '//input[@name="package"][@disabled]'));
        self::assertSame(0, $this->hits($xpath, '//label[@data-setup-muted-when]'), 'Read Only uses every tool, so it dims none.');
        self::assertSame(1, $this->hits($xpath, '//div[@data-setup-muted-when="library_read_only=1"]//input[@name="trash_dir"]'));
        self::assertSame(
            [' FFmpeg works under Read Only.', ' MKVToolNix works under Read Only.'],
            $this->texts($xpath, '//label//span[@data-setup-when="library_read_only=1"]'),
        );
        self::assertSame(['mkvtoolnix'], $this->values($xpath, '//input[@data-setup-checks-when="library_read_only=0"]'));
        self::assertStringContainsString('Not installed, 28.33 MB', $this->text($xpath, '//input[@value="mkvtoolnix"]/following-sibling::span'));
        self::assertStringContainsString('Installed', $this->text($xpath, '//input[@value="ffmpeg"]/following-sibling::span'));
    }

    /** A missing FFmpeg starts checked and stays as the visitor leaves it, whatever Library Access says. */
    public function testOnlyMkvToolNixFollowsLibraryAccess(): void
    {
        $tools = [];
        foreach (['mediainfo' => [true, false], 'ffmpeg' => [true, false], 'mkvtoolnix' => [false, true]] as $package => [$checked, $follows]) {
            $tools[] = ['package' => $package, 'label' => $package, 'desc' => '', 'readOnlyUse' => '', 'installed' => false, 'size' => '1 MB', 'checked' => $checked, 'followsAccess' => $follows];
        }
        $xpath = $this->xpath($this->safety(data: ['tools' => $tools]));

        self::assertSame(['mediainfo', 'ffmpeg'], $this->values($xpath, '//input[@name="package"][@checked]'));
        self::assertSame(['mkvtoolnix'], $this->values($xpath, '//input[@data-setup-checks-when]'));
    }

    public function testASetupOpenedAgainLeavesTheToolBoxesAlone(): void
    {
        $xpath = $this->xpath($this->safety(firstRun: false));

        self::assertSame(0, $this->hits($xpath, '//input[@data-setup-checks-when]'));
    }

    public function testReadAndWriteSetsScanRequestsOnTheMediaServersAtOff(): void
    {
        $xpath = $this->xpath($this->safety(data: ['scanRequestServers' => [
            ['id' => 'plex', 'name' => 'Plex'],
            ['id' => 'jellyfin', 'name' => 'Jellyfin'],
        ]]));

        self::assertStringContainsString(
            "Read and Write also sets Scan Requests on Plex and Jellyfin to Tabularr's Changes",
            $this->text($xpath, '//p[@data-setup-when="library_read_only=0"]'),
        );
        self::assertSame(2, $this->hits($xpath, '//form[@data-save-url="/setup/safety/scan-requests"]'));
        $form = $this->element($xpath, '//form[@data-save-url="/setup/safety/scan-requests"]');
        self::assertSame('library_read_only=0', $form->getAttribute('data-setup-when'));
        self::assertTrue($form->hasAttribute('data-setup-pending'));
        self::assertTrue($form->hasAttribute('hidden'));
        self::assertSame(['plex', 'jellyfin'], $this->values($xpath, '//form[@data-save-url="/setup/safety/scan-requests"]/input'), 'the server is named and nothing of it is posted');
    }

    public function testWhereThePackageManagerInstallsToolsTheStepGivesTheCommandAndTheBasics(): void
    {
        $debian = new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)');
        $xpath = $this->xpath($this->safety(data: [
            'installable' => false,
            'instruction' => $debian->instruction([HostPackage::MediaInfo, HostPackage::MkvToolNix]),
        ]));

        self::assertSame(0, $this->hits($xpath, '//input[@name="package"]'));
        self::assertSame(0, $this->hits($xpath, '//form[@data-setup-each]'));
        self::assertSame(['Installed'], $this->texts($xpath, '//div[@class="setup-tool"]//span[contains(@class, "badge--success")]'));
        self::assertSame(['sudo apt install mediainfo mkvtoolnix'], $this->texts($xpath, '//div[contains(@class, "callout")]//code'));
        self::assertSame('New to the command line?', $this->text($xpath, '//details/summary'));
        self::assertStringContainsString('sudo', $this->text($xpath, '//details'));
    }

    public function testAContainerNamesTheImageAndNeedsNoFold(): void
    {
        $container = new HostPackageManager(HostDistribution::Container, 'the container image');
        $xpath = $this->xpath($this->safety(data: [
            'installable' => false,
            'instruction' => $container->instruction([HostPackage::MediaInfo]),
        ]));

        self::assertStringContainsString('The published image includes mediainfo', $this->text($xpath, '//div[contains(@class, "callout")]'));
        self::assertSame(0, $this->hits($xpath, '//details'));
    }

    public function testWithEveryToolInstalledTheStepSaysSo(): void
    {
        $xpath = $this->xpath($this->safety(data: ['installable' => false, 'instruction' => null]));

        self::assertSame('Every tool is installed.', $this->text($xpath, '//section[p[@class="setup-section__desc"] and h3[.="Media Tools"]]/p[last()]'));
    }

    /** The fields the cards and the password field set. */
    private const array HIDDEN = ['authentication_method', 'authentication_required', 'network_access'];

    /**
     * @param array<string, string> $sets
     * @return array{value: string, label: string, desc: string, iconHtml: string, checked: bool, sets: array<string, string>}
     */
    private static function choice(string $value, string $label, bool $checked, array $sets): array
    {
        return ['value' => $value, 'label' => $label, 'desc' => $label . ' reaches it.', 'iconHtml' => Icon::ReachAnywhere->html(), 'checked' => $checked, 'sets' => $sets];
    }

    /** @param array<string, mixed> $data Values over a service install with sign-in off. */
    private function security(array $data = []): string
    {
        return $this->render('partials/setup/security.php', SetupStep::Security, ['security' => $data + [
            'username' => '',
            'signInOn' => false,
            'signInSaved' => false,
            'asksCurrentPassword' => false,
            'accountDesc' => 'At least 8 characters. Leaving both password fields blank keeps sign-in off, and any device that reaches Tabularr can use it.',
            'signInSets' => ['authentication_method' => 'forms', 'authentication_required' => 'enabled'],
            'hidden' => self::HIDDEN,
            'choices' => [
                self::choice('local_network', 'Local Network Only', true, ['network_access' => 'local_only']),
                self::choice('anywhere', 'Anywhere', false, ['network_access' => 'anywhere']),
            ],
            'desktop' => false,
            'missingChoice' => 'Here Tabularr runs as a service, which answers on every network address.',
            'relay' => '',
            'plainHttpWarning' => false,
        ]]);
    }

    /** @param array<string, mixed> $data Values over a Windows install in Read Only with FFmpeg installed. */
    private function safety(bool $firstRun = true, array $data = []): string
    {
        $card = static fn(string $value, string $label, bool $checked): array
            => ['value' => $value, 'label' => $label, 'desc' => $label . '.', 'iconHtml' => Icon::LibraryReadOnly->html(), 'checked' => $checked];
        $tool = static fn(string $package, string $label, bool $installed, bool $checked, string $size): array
            => ['package' => $package, 'label' => $label, 'desc' => $label . ' does its work.', 'readOnlyUse' => $package === 'mediainfo' ? '' : $label . ' works under Read Only.', 'installed' => $installed, 'size' => $size, 'checked' => $checked, 'followsAccess' => $package === 'mkvtoolnix'];

        return $this->render('partials/setup/safety.php', SetupStep::Safety, ['firstRun' => $firstRun, 'safety' => $data + [
            'readOnly' => true,
            'access' => [$card('1', 'Read Only', true), $card('0', 'Read and Write', false)],
            'outside' => [$card('0', 'Refused', true), $card('1', 'Allowed', false)],
            'finishedOutput' => [$card('install', 'Automatic', true), $card('wait-when-unsure', 'Wait When Unsure', false), $card('always-wait', 'Always Wait', false)],
            'trashDir' => '',
            'installable' => true,
            'tools' => [
                $tool('mediainfo', 'MediaInfo', false, true, '3.95 MB'),
                $tool('ffmpeg', 'FFmpeg', true, true, '32.78 MB'),
                $tool('mkvtoolnix', 'MKVToolNix', false, false, '28.33 MB'),
            ],
            'instruction' => null,
            'toolsFrom' => 'On this system the media tools come from its package manager, which also updates them.',
            'scanRequestServers' => [],
        ]]);
    }

    /** @param array<string, mixed> $data */
    private function render(string $template, SetupStep $step, array $data): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render($template, ['step' => $step] + $data);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR);

        return new DOMXPath($document);
    }

    /** @return list<string> Each matched element's attribute, `value` by default. */
    private function values(DOMXPath $xpath, string $query, string $attribute = 'value'): array
    {
        $values = [];
        foreach ($xpath->query($query) ?: [] as $node) {
            if ($node instanceof DOMElement) {
                $values[] = $node->getAttribute($attribute);
            }
        }

        return $values;
    }

    private function attribute(DOMXPath $xpath, string $query, string $attribute): string
    {
        return $this->element($xpath, $query)->getAttribute($attribute);
    }

    private function text(DOMXPath $xpath, string $query): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $this->element($xpath, $query)->textContent));
    }

    /** The first element the query matches, failing the test when it matches none. */
    private function element(DOMXPath $xpath, string $query): DOMElement
    {
        $nodes = $xpath->query($query);
        $node = $nodes === false ? null : $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node, $query);

        return $node;
    }

    private function hits(DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);

        return $nodes === false ? 0 : $nodes->length;
    }

    /** @return list<string> */
    private function texts(DOMXPath $xpath, string $query): array
    {
        $texts = [];
        foreach ($xpath->query($query) ?: [] as $node) {
            if ($node instanceof DOMElement) {
                $texts[] = (string) preg_replace('/\s+/', ' ', $node->textContent);
            }
        }

        return $texts;
    }
}
