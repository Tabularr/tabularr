<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Setup;

use App\Config\Config;
use App\Core\Lifecycle\InstallShape;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Web\Controllers\SecurityController;
use App\Web\Setup\SetupSecurityStep;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * The Security step reads Sign-In and Who Can Connect from the settings of a disposable
 * install, and what it posts is what the Security page's save takes.
 */
final class SetupSecurityStepTest extends SettingsControllerFixture
{
    private const string PASSWORD = 'setup-step-three-password';

    private string|false $previousShape;

    protected function setUp(): void
    {
        parent::setUp();
        // The saver is local, so Local Network Only never refuses the browser making the save.
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
        $this->previousShape = getenv(InstallShape::ENV);
        putenv(InstallShape::ENV);
        // The machine that runs the test can be a container itself.
        $this->replace(HostPackageManager::class, new HostPackageManager(HostDistribution::Debian, 'Debian GNU/Linux 13 (trixie)'));
    }

    protected function tearDown(): void
    {
        putenv($this->previousShape === false ? InstallShape::ENV : InstallShape::ENV . '=' . $this->previousShape);
        parent::tearDown();
    }

    public function testAServiceShowsTheTwoChoicesThatExistAndWhyTheThirdIsMissing(): void
    {
        $view = $this->service(SetupSecurityStep::class)->view();

        self::assertFalse($view['desktop']);
        self::assertSame(['local_network', 'anywhere'], array_column($view['choices'], 'value'));
        self::assertSame([true, false], array_column($view['choices'], 'checked'));
        self::assertSame(['network_access' => 'anywhere'], $view['choices'][1]['sets']);
        self::assertSame(
            'This Computer Only is a choice in the Mac app, and on Windows where Setup installed Tabularr in your Windows account. Here Tabularr runs as a service, which answers on every network address.',
            $view['missingChoice'],
        );
        self::assertSame(['authentication_method', 'authentication_required', 'network_access'], $view['hidden']);
    }

    public function testADesktopServerOffersThisComputerOnlyAndWritesReachableFromWithEachChoice(): void
    {
        putenv(InstallShape::ENV . '=' . InstallShape::Desktop->value);

        $view = $this->service(SetupSecurityStep::class)->view();

        self::assertTrue($view['desktop']);
        self::assertSame('', $view['missingChoice']);
        self::assertSame(['this_computer', 'local_network', 'anywhere'], array_column($view['choices'], 'value'));
        self::assertSame(
            [
                ['listen_scope' => 'this_computer', 'network_access' => 'local_only'],
                ['listen_scope' => 'network', 'network_access' => 'local_only'],
                ['listen_scope' => 'network', 'network_access' => 'anywhere'],
            ],
            array_column($view['choices'], 'sets'),
        );
        self::assertSame(['authentication_method', 'authentication_required', 'listen_scope', 'network_access'], $view['hidden']);
        self::assertSame(
            [false, true, true],
            array_map(static fn(string $desc): bool => str_contains($desc, 'Needs a password.'), array_column($view['choices'], 'desc')),
            'A Desktop server answers the network only while every visitor signs in.',
        );
        self::assertSame([true, false, false], array_column($view['choices'], 'checked'));
    }

    public function testAPasswordTypedOnAFreshInstallTurnsSignInOnThroughTheSecuritySave(): void
    {
        $this->changeConfig(static function (array $document): array {
            $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
            $global['security_trusted_proxies'] = '10.0.0.0/8';
            $document['global_config'] = $global;

            return $document;
        });
        $view = $this->service(SetupSecurityStep::class)->view();
        self::assertFalse($view['signInOn']);
        self::assertFalse($view['asksCurrentPassword']);
        self::assertStringStartsWith('At least 8 characters. Leaving both password fields blank keeps sign-in off', $view['accountDesc']);

        $fields = array_replace($view['signInSets'], [
            'who_can_connect' => 'local_network',
            'username' => 'owner',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ]);
        $response = $this->service(SecurityController::class)->save($this->post('/settings/security/save', $fields));

        self::assertStringContainsString('inline-status--success', $response->getBody());
        $this->rereadConfig();
        $config = $this->service(Config::class);
        self::assertSame(
            ['forms', 'enabled', 'local_only', '10.0.0.0/8'],
            [
                $config->getSecurityAuthenticationMethod(),
                $config->getSecurityAuthenticationRequired(),
                $config->getSecurityNetworkAccess(),
                $config->getSecurityTrustedProxies(),
            ],
        );
    }

    public function testWithSignInOnTheStepKeepsItOnAndAsksForTheCurrentPassword(): void
    {
        $this->service(SecurityController::class)->save($this->post('/settings/security/save', [
            'authentication_method' => 'forms',
            'authentication_required' => 'enabled',
            'certificate_validation' => 'enabled',
            'username' => 'owner',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ]));
        $this->rereadConfig();

        $view = $this->service(SetupSecurityStep::class)->view();

        self::assertTrue($view['signInOn']);
        self::assertTrue($view['asksCurrentPassword']);
        self::assertSame('Sign-in is on. Leave both password fields blank to keep the current password.', $view['accountDesc']);
        self::assertSame('owner', $view['username']);
        self::assertSame([], $view['signInSets']);
        self::assertSame(['network_access'], $view['hidden'], 'a password typed now changes no rule');
    }

    /** A visitor on the local network skips the sign-in under this rule, and under Anywhere none does. */
    public function testTheStepSaysWhenTheLocalNetworkSkipsTheSignIn(): void
    {
        foreach (['local_only' => true, 'anywhere' => false] as $access => $skips) {
            $this->changeConfig(static function (array $document) use ($access): array {
                $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
                $document['global_config'] = [
                    'security_authentication_method' => 'forms',
                    'security_authentication_required' => 'disabled_for_local_addresses',
                    'security_network_access' => $access,
                ] + $global;

                return $document;
            });
            $this->rereadConfig();

            $desc = $this->service(SetupSecurityStep::class)->view()['accountDesc'];

            self::assertSame($skips, str_contains($desc, 'a device on your local network skips it'), $access);
        }
    }

    public function testAnywhereFromThisPageIsRefusedWithoutAPassword(): void
    {
        $view = $this->service(SetupSecurityStep::class)->view();
        $fields = array_replace($view['choices'][1]['sets'], ['who_can_connect' => 'anywhere', 'username' => '']);

        $response = $this->service(SecurityController::class)->save($this->post('/settings/security/save', $fields));

        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString('Set a password before allowing remote access.', $response->getBody());
        $this->rereadConfig();
        self::assertSame('local_only', $this->service(Config::class)->getSecurityNetworkAccess());
    }

    /** What the step posts is what its fields set, so every other key is as another tab left it. */
    public function testASaveKeepsWhatAnotherTabChangedMeanwhile(): void
    {
        $this->service(SecurityController::class)->save($this->post('/settings/security/save', [
            'authentication_method' => 'forms',
            'authentication_required' => 'enabled',
            'certificate_validation' => 'enabled',
            'username' => 'owner',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ]));
        $this->rereadConfig();
        $stored = [
            'security_authentication_method' => 'basic',
            'security_authentication_required' => 'disabled_for_local_addresses',
            'security_trusted_proxies' => '172.16.0.0/12',
            'security_certificate_validation' => 'disabled_for_local_addresses',
            'security_network_access' => 'anywhere',
        ];
        $this->changeConfig(static function (array $document) use ($stored): array {
            $document['global_config'] = [...(is_array($document['global_config'] ?? null) ? $document['global_config'] : []), ...$stored];

            return $document;
        });

        // The tab loaded before that change, with sign-in on, and types a new password.
        $response = $this->service(SecurityController::class)->save($this->post('/settings/security/save', [
            'who_can_connect' => 'local_network',
            'current_password' => self::PASSWORD,
            'password' => self::PASSWORD . '-2',
            'password_confirmation' => self::PASSWORD . '-2',
        ]));

        self::assertStringContainsString('inline-status--success', $response->getBody(), $response->getBody());
        $document = json_decode((string) file_get_contents($this->root . '/config.json'), true);
        $global = $this->arrayValue($this->arrayValue($document)['global_config'] ?? null);
        self::assertEquals($stored, array_intersect_key($global, $stored));
        self::assertSame('owner', $this->service(SetupSecurityStep::class)->view()['username']);
    }

    /** A name another tab gave the account stays, because an unchanged name is not posted. */
    public function testASaveWithoutAUsernameKeepsTheStoredOne(): void
    {
        $this->save(['authentication_method' => 'forms', 'authentication_required' => 'enabled', 'username' => 'owner', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]);
        $this->rereadConfig();
        $renamed = $this->save(['username' => 'renamed', 'current_password' => self::PASSWORD, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]);
        self::assertStringContainsString('inline-status--success', $renamed);

        $answer = $this->save(['network_access' => 'anywhere', 'accept_plain_http' => '1']);

        self::assertStringContainsString('inline-status--success', $answer);
        self::assertSame('renamed', $this->service(SetupSecurityStep::class)->view()['username']);
        $this->rereadConfig();
        self::assertSame(['forms', 'anywhere'], [$this->service(Config::class)->getSecurityAuthenticationMethod(), $this->service(Config::class)->getSecurityNetworkAccess()]);
    }

    public function testAnUnreadableMethodIsStillRefused(): void
    {
        foreach ([['authentication_method' => ''], ['authentication_required' => 'sometimes'], ['certificate_validation' => '']] as $fields) {
            $answer = $this->service(SecurityController::class)->save($this->post('/settings/security/save', $fields))->getBody();

            self::assertStringContainsString('inline-status--error', $answer);
            self::assertStringContainsString('Unrecognized', $answer);
        }
    }

    /** @param array<string, mixed> $fields */
    private function save(array $fields): string
    {
        return $this->service(SecurityController::class)->save($this->post('/settings/security/save', $fields))->getBody();
    }

    /** Loads config.json again, as the next request would after a save wrote it. */
    private function rereadConfig(): void
    {
        $this->changeConfig(static fn(array $document): array => $document);
    }
}
