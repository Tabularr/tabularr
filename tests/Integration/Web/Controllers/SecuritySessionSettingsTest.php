<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Auth\UserRepository;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Config\SettingsRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Web\Controllers\SecurityController;
use App\Web\Http\Request;
use App\Web\Security\AuthPolicyFactory;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssertsResults;
use Tests\Support\ReadsFolders;
use Tests\Support\Web\SettingsControllerFixture;

/** Pins Security form persistence and the policy read after a settings reload. */
#[ReadsFolders('src/Web/Views')]
final class SecuritySessionSettingsTest extends SettingsControllerFixture
{
    use AssertsResults;

    protected function setUp(): void
    {
        parent::setUp();
        // A save from outside the local network meets the check that a save never refuses the
        // browser making it, so the saver is local.
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
    }

    /** @return array<string, array{int}> */
    public static function acceptedMaxAges(): array
    {
        return ['finite lifetime' => [17], 'no limit' => [0], 'upper bound' => [3650]];
    }

    #[DataProvider('acceptedMaxAges')]
    public function testMaximumAgeIsSavedRenderedAndConsumedByThePolicy(int $days): void
    {
        self::assertSucceeded($this->service(AppSettingsRepository::class)->upsertRaw('security.session_max_age_days', '93'));
        $factory = $this->service(AuthPolicyFactory::class);
        $response = $this->service(SecurityController::class)->save($this->request([
            'security.session_max_age_days' => (string) $days,
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('inline-status--success', $response->getBody());
        $stored = self::assertSucceeded($this->service(AppSettingsRepository::class)->getByKey('security.session_max_age_days'));
        self::assertSame($days, $stored['value']);
        $controls = $this->controls($this->reloadPage());
        self::assertSame((string) $days, $controls['security.session_max_age_days']);
        self::assertSame($days, $factory->current()->maxAgeDays);
    }

    /** @return array<string, array{string, string}> */
    public static function refusedSessionValues(): array
    {
        $cases = [];
        foreach (['security.session_idle_minutes', 'security.session_max_age_days', 'security.remember_me_days'] as $key) {
            $bounds = SettingsRegistry::intBounds($key);
            foreach (['below minimum' => (string) ($bounds['min'] - 1), 'above maximum' => (string) ($bounds['max'] + 1), 'empty' => '', 'fraction' => '1.5', 'text' => 'forever'] as $label => $value) {
                $cases[$key . ' ' . $label] = [$key, $value];
            }
        }
        return $cases;
    }

    #[DataProvider('refusedSessionValues')]
    public function testInvalidSessionValuesRefuseTheWholeSave(string $key, string $value): void
    {
        $repository = $this->service(AppSettingsRepository::class);
        self::assertSucceeded($repository->upsertRaw('security.session_max_age_days', '93'));
        $beforeSettings = self::assertSucceeded($repository->getAll());
        $beforePolicy = file_get_contents($this->root . '/config.json');
        $response = $this->service(SecurityController::class)->save($this->request([
            'trusted_proxies' => '10.0.0.0/8',
            'username' => 'new-owner',
            'password' => 'session-test-password',
            'password_confirmation' => 'session-test-password',
            'security.session_idle_minutes' => '45',
            'security.session_max_age_days' => '17',
            'security.remember_me_days' => '14',
            $key => $value,
        ]));

        $error = SettingsRegistry::intBoundError($key, $value, (new \App\Web\Services\SettingsSearchIndex(__DIR__ . '/../../../../src/Web/Views'))->labelOf($key));
        self::assertNotNull($error);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('inline-status--error', $response->getBody());
        self::assertStringContainsString($error, $response->getBody());
        self::assertStringNotContainsString('Saved.', $response->getBody());
        self::assertSame($beforeSettings, self::assertSucceeded($repository->getAll()));
        self::assertSame($beforePolicy, file_get_contents($this->root . '/config.json'));
        self::assertNull(self::assertSucceeded($this->service(UserRepository::class)->findFirst()));
    }

    public function testEverySecuritySaveFormFieldHasAPersistenceContract(): void
    {
        $this->assertFormFieldsPersist($this->controls($this->persistencePage()));
    }

    public function testThePersistenceCheckRejectsAPlantedUnwrittenField(): void
    {
        $html = str_replace(
            '<header class="settings-action-bar" data-page-head>',
            '<input name="ui.bulk_rename_confirm_threshold" value="42"><header class="settings-action-bar" data-page-head>',
            $this->persistencePage(),
        );
        $controls = $this->controls($html);
        self::assertArrayHasKey('ui.bulk_rename_confirm_threshold', $controls);
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('ui.bulk_rename_confirm_threshold');
        $this->assertFormFieldsPersist($controls);
    }

    /**
     * Checks stored values and the reloaded controls for every submitted field.
     * @param array<string, string> $controls
     */
    private function assertFormFieldsPersist(array $controls): void
    {
        self::assertGreaterThanOrEqual(11, count($controls));
        self::assertArrayHasKey('_csrf', $controls);
        self::assertArrayHasKey('security.session_max_age_days', $controls);
        // Anywhere over plain HTTP is confirmed in a dialog, so the page holds no control for it.
        self::assertArrayNotHasKey('accept_plain_http', $controls);
        $policyKeys = [
            'authentication_method' => 'security_authentication_method',
            'authentication_required' => 'security_authentication_required',
            'trusted_proxies' => 'security_trusted_proxies',
            'certificate_validation' => 'security_certificate_validation',
            'network_access' => 'security_network_access',
            'allowed_networks' => 'security_allowed_networks',
            'api_allowed_origins' => 'security_api_allowed_origins',
            'allowed_host_names' => 'security_allowed_host_names',
        ];
        $submitted = [
            'authentication_method' => 'none',
            'authentication_required' => 'disabled_for_local_addresses',
            'trusted_proxies' => '10.0.0.0/8',
            'certificate_validation' => 'disabled_for_local_addresses',
            'network_access' => 'local_only',
            'allowed_networks' => '100.64.0.0/10',
            'api_allowed_origins' => 'https://tools.example.com',
            'allowed_host_names' => 'tabularr.example.com',
            'username' => 'session-owner',
            'password' => 'session-test-password',
            'password_confirmation' => 'session-test-password',
        ];
        foreach ($controls as $name => $value) {
            if ($name === '_csrf' || array_key_exists($name, $submitted)) {
                continue;
            }
            self::assertArrayHasKey($name, SettingsRegistry::SETTING_DEFAULTS, 'Uncovered Security field: ' . $name);
            self::assertSame('db', SettingsRegistry::storeFor($name), $name);
            self::assertSame('int', SettingsRegistry::typeFor($name), $name);
            $submitted[$name] = (string) ((int) SettingsRegistry::intBounds($name)['min'] + 1);
        }

        $response = $this->service(SecurityController::class)->save($this->request($submitted));
        self::assertStringContainsString('inline-status--success', $response->getBody());
        $document = Json::decodeObjectOrEmpty((string) file_get_contents($this->root . '/config.json'));
        $global = $this->arrayValue($document['global_config']);
        $user = self::assertSucceeded($this->service(UserRepository::class)->findFirst());
        self::assertNotNull($user);
        $reloaded = $this->controls($this->reloadPage());
        foreach ($controls as $name => $value) {
            if ($name === '_csrf') {
                continue;
            }
            $expected = $submitted[$name];
            self::assertNotSame($value, $expected, 'The posted value must change ' . $name);
            if ($name === 'password' || $name === 'password_confirmation') {
                self::assertTrue(password_verify($expected, $user->passwordHash), $name);
                self::assertSame('', $reloaded[$name], $name);
                continue;
            }
            if ($name === 'username') {
                self::assertSame($expected, $user->username);
            } elseif (isset($policyKeys[$name])) {
                self::assertSame($expected, $global[$policyKeys[$name]], $name);
            } else {
                $stored = self::assertSucceeded($this->service(AppSettingsRepository::class)->getByKey($name));
                self::assertSame((int) $expected, $stored['value'] ?? null, $name);
            }
            self::assertSame($expected, $reloaded[$name], $name);
        }
    }

    /** @param array<string, string> $values */
    private function request(array $values): Request
    {
        return $this->post('/settings/security/save', array_replace([
            'authentication_method' => 'none',
            'authentication_required' => 'enabled',
            'certificate_validation' => 'enabled',
        ], $values));
    }

    /** Renders a stored method and Network Access that differ from the test's submitted ones. */
    private function persistencePage(): string
    {
        $this->changeConfig(function (array $document): array {
            $global = $this->arrayValue($document['global_config']);
            $global['security_authentication_method'] = 'basic';
            $global['security_network_access'] = 'anywhere';
            $document['global_config'] = $global;
            return $document;
        });
        return $this->reloadPage();
    }

    /** Refreshes request caches and renders the page from persisted settings. */
    private function reloadPage(): string
    {
        $this->service(VersionedCache::class)->beginRequest();
        self::assertSucceeded($this->service(ConfigSettingsHydrator::class)->hydrate($this->service(Config::class)));
        $this->service(SecurityController::class)->index(new Request('GET', '/settings/security'));
        $data = [];
        foreach ($this->rendered['pages/settings/security.php'] as $key => $value) {
            self::assertIsString($key);
            $data[$key] = $value;
        }
        return $this->realRenderer->render('pages/settings/security.php', $data);
    }

    /**
     * Reads native controls and the combobox names that become hidden inputs in the browser.
     * @return array<string, string>
     */
    private function controls(string $html): array
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $nodes = (new DOMXPath($document))->query('//form[@id="security-auth-form"]//*[@name or @data-combo] | //*[@form="security-auth-form"][@name or @data-combo]');
        self::assertNotFalse($nodes);
        $controls = [];
        foreach ($nodes as $node) {
            self::assertInstanceOf(DOMElement::class, $node);
            if ($node->hasAttribute('name')) {
                $controls[$node->getAttribute('name')] = $node->getAttribute('value');
                continue;
            }
            $combo = Json::decodeObjectOrEmpty($node->getAttribute('data-combo'));
            $name = Cast::toString($combo['name'] ?? '');
            if ($name !== '') {
                $controls[$name] = Cast::toString($combo['value'] ?? '');
            }
        }
        return $controls;
    }
}
