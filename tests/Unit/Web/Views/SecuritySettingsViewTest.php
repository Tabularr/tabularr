<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Auth\ApiToken;
use App\Auth\ApiTokenService;
use App\Core\Net\IpRange;
use App\Web\Security\AuthMethod;
use App\Web\Security\AuthRequirement;
use App\Web\Security\NetworkAccess;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Pins the Security page's markup contract.
 *
 * The page originally shipped with a layout vocabulary of its own.
 * `.settings-field`, `.settings-label`, `.settings-control`, `.settings-help`,
 * `.settings-callout`. None of which is defined in any stylesheet. It therefore
 * rendered as an unstyled stack of blocks while every other settings page renders
 * as a two-column grid, and the mistake was invisible to the whole test suite
 * because markup that references a nonexistent class is still valid markup.
 *
 * These tests are the missing net: they assert the page speaks the shared
 * vocabulary, that its dropdowns are comboboxes, and that the field ordering that
 * fixed the "revealed row appears mid-form" bug is the ordering that ships.
 */
final class SecuritySettingsViewTest extends TestCase
{
    /**
     * Match the `settings-row` class as a whole token, not a substring.
     * `contains(@class, "settings-row")` also matches `settings-row-key` and
     * `settings-row-value`, which silently turns "the last row" into "the last
     * div inside the last row".
     */
    private const string HAS_ROW_CLASS
        = 'contains(concat(" ", normalize-space(@class), " "), " settings-row ")';

    private ViewRenderer $renderer;

    public function testCredentialRowsStartHiddenWhenAuthenticationIsOff(): void
    {
        foreach ([AuthMethod::None, AuthMethod::Forms] as $method) {
            $xpath = $this->xpath($this->render(['authMethod' => $method]));
            foreach (['row-username', 'row-password', 'row-password-confirmation'] as $id) {
                self::assertSame(
                    $method === AuthMethod::None,
                    $this->element($xpath, '//*[@id="' . $id . '"]')->hasAttribute('hidden'),
                );
            }
        }
    }

    /**
     * Each permission checkbox sits in a group its heading names.
     *
     * Three scopes are labeled "Read", so without the group a screen reader announces
     * three identical checkboxes and the Triggers one as a bare "Fire".
     */
    public function testEveryTokenPermissionIsInAGroupItsHeadingNames(): void
    {
        $service = (new \ReflectionClass(ApiTokenService::class))->newInstanceWithoutConstructor();
        $groups = $service->scopeGroupsForView();
        $xpath = $this->xpath($this->render(['scopeGroups' => $groups]));
        $groupOf = array_column(ApiTokenService::SCOPE_DEFINITIONS, 'group', 'id');
        $labelOf = array_column(ApiTokenService::SCOPE_GROUPS, 'label', 'id');
        $descriptionOf = array_column(ApiTokenService::SCOPE_GROUPS, 'description', 'id');

        $boxes = $xpath->query('//form[@id="api-token-create-form"]//input[@type="checkbox"][@name="scopes"]');
        self::assertNotFalse($boxes);
        self::assertSame(count(ApiTokenService::SCOPE_DEFINITIONS), $boxes->count());
        foreach ($boxes as $box) {
            self::assertInstanceOf(DOMElement::class, $box);
            $group = $this->element($xpath, 'ancestor::*[@role="group"][1]', $box);
            $heading = $this->element($xpath, '//*[@id="' . $group->getAttribute('aria-labelledby') . '"]');
            $groupId = $groupOf[$box->getAttribute('value')] ?? '';
            self::assertSame($labelOf[$groupId] ?? null, trim($heading->textContent), $box->getAttribute('value'));
            self::assertSame($descriptionOf[$groupId] ?? null, trim($this->element($xpath, '//*[@id="' . $group->getAttribute('aria-describedby') . '"]')->textContent));
        }
        self::assertSame(count($groups), $this->countNodes($xpath, '//div[contains(@class, "scope-group-head")]/i[@aria-hidden="true"]'));
    }

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $_SESSION['_csrf_token'] = 'view-test-token';
    }

    protected function tearDown(): void
    {
        unset($_SESSION['_csrf_token']);
    }

    /**
     * Every class the page lays out with must be one the stylesheets actually
     * define. The five listed here were invented by the original page and styled
     * nowhere. Reintroducing any of them silently un-styles the form again.
     */
    public function testPageUsesTheSharedSettingsVocabularyAndNoInventedClasses(): void
    {
        $html = $this->render();

        foreach ([
            'settings-field',
            'settings-label',
            'settings-control',
            'settings-help',
            'settings-callout',
        ] as $inventedClass) {
            self::assertStringNotContainsString(
                'class="' . $inventedClass,
                $html,
                sprintf(
                    'The Security page uses "%s", which no stylesheet defines. Settings pages lay out '
                    . 'with .settings-list / .settings-row / .settings-row-key / .settings-row-value.',
                    $inventedClass,
                ),
            );
        }

        $xpath = $this->xpath($html);
        self::assertGreaterThan(
            0,
            $this->countNodes($xpath, '//form[@id="security-auth-form"]//*[' . self::HAS_ROW_CLASS . ']'),
            'the authentication form should be built from .settings-row rows',
        );
    }

    /**
     * Native `<select>` elements do not look like the app's dropdowns anywhere
     * else, so the three on this page became comboboxes. The `name` in each
     * combo config is what keeps the POST body identical. A combobox without one
     * owns no hidden input and silently drops its field from the save.
     */
    public function testAuthenticationDropdownsAreComboboxesThatStillPostTheirFields(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(
            0,
            $this->countNodes($xpath, '//form[@id="security-auth-form"]//select'),
            'the Security form should contain no native <select> elements',
        );

        foreach (['authentication_method', 'authentication_required', 'certificate_validation'] as $field) {
            $mount = $this->element($xpath, '//*[@id="' . $field . '"]');
            $config = json_decode($mount->getAttribute('data-combo'), true);

            self::assertIsArray($config, $field . ' should carry a data-combo config');
            self::assertSame(
                $field,
                $config['name'] ?? null,
                sprintf('%s must declare name="%s" or the form stops posting it', $field, $field),
            );
            self::assertNotEmpty($config['options'] ?? [], $field . ' should offer options');
        }
    }

    /** Technical proxy and TLS controls stay beside Access Policy, before API Tokens. */
    public function testProxyAndCertificateControlsAreInTheAdvancedNetworkDisclosure(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(0, $this->countNodes($xpath, '//*[@id="security-access-policy"]//*[@id="row-trusted-proxies"]'));
        // A card behind the page's "Show Advanced" switch, not a <details> that labels
        // itself Advanced. One switch answers that question for the whole page. The
        // hiding is CSS-only, so both fields stay in the form and keep posting.
        $advancedCard = '//section[contains(@class,"settings-section")][@data-advanced]';
        self::assertSame(1, $this->countNodes($xpath, $advancedCard . '//*[@id="row-trusted-proxies"]'));
        self::assertSame(1, $this->countNodes($xpath, $advancedCard . '//*[@id="certificate_validation"]'));
        self::assertSame(1, $this->countNodes($xpath, '//*[@id="show-advanced-toggle"]'));

        $html = $this->render();
        self::assertLessThan(
            strpos($html, '<h2>API Tokens'),
            strpos($html, '<h2>Network and Certificates'),
            'The advanced network section must follow the sessions and precede the tokens.',
        );
    }

    public function testLocalAddressWarningOnlyRendersActiveForTheRiskyCombination(): void
    {
        $safe = $this->element(
            $this->xpath($this->render()),
            '//*[@id="security-local-address-warning"]',
        );
        self::assertTrue($safe->hasAttribute('hidden'));

        $risky = $this->element($this->xpath($this->render([
            'authMethod' => AuthMethod::Forms,
            'authRequirement' => AuthRequirement::DisabledForLocalAddresses,
            'trustedProxies' => '',
        ])), '//*[@id="security-local-address-warning"]');
        self::assertFalse($risky->hasAttribute('hidden'));

        $configured = $this->element($this->xpath($this->render([
            'authMethod' => AuthMethod::Forms,
            'authRequirement' => AuthRequirement::DisabledForLocalAddresses,
            'trustedProxies' => '10.0.0.2',
        ])), '//*[@id="security-local-address-warning"]');
        self::assertTrue($configured->hasAttribute('hidden'));
    }

    /**
     * Disabled for Local Addresses takes effect only under Local Network Only, so under Anywhere
     * the page says every visitor signs in and drops the warning about the client address.
     */
    public function testThePageSaysTheLocalExemptionIsOffUnderAnywhere(): void
    {
        $anywhere = $this->xpath($this->render([
            'authMethod'      => AuthMethod::Forms,
            'authRequirement' => AuthRequirement::DisabledForLocalAddresses,
            'networkAccess'   => NetworkAccess::Anywhere,
            'trustedProxies'  => '',
        ]));
        self::assertFalse($this->element($anywhere, '//*[@id="security-local-exemption-off"]')->hasAttribute('hidden'));
        self::assertTrue($this->element($anywhere, '//*[@id="security-local-address-warning"]')->hasAttribute('hidden'));

        $localOnly = $this->xpath($this->render([
            'authMethod'      => AuthMethod::Forms,
            'authRequirement' => AuthRequirement::DisabledForLocalAddresses,
            'networkAccess'   => NetworkAccess::LocalOnly,
        ]));
        self::assertTrue($this->element($localOnly, '//*[@id="security-local-exemption-off"]')->hasAttribute('hidden'));
        self::assertStringContainsString('This choice takes effect only while <span class="option-name">Network Access</span> is', $this->render());
    }

    /** Network Access is the first Access policy row, with the two enum names as options. */
    public function testNetworkAccessRowOffersTheTwoOptions(): void
    {
        $xpath = $this->xpath($this->render(['networkAccess' => NetworkAccess::Anywhere]));

        $combo = json_decode($this->element($xpath, '//*[@id="network_access"]')->getAttribute('data-combo'), true);
        self::assertIsArray($combo);
        self::assertSame('network_access', $combo['name'] ?? null);
        self::assertSame('anywhere', $combo['value'] ?? null);
        self::assertSame(
            [['value' => 'local_only', 'label' => 'Local Network Only'], ['value' => 'anywhere', 'label' => 'Anywhere']],
            $combo['options'] ?? null,
        );

        $firstRow = $this->element($xpath, '//section[@id="security-access-policy"]//div[' . self::HAS_ROW_CLASS . '][1]');
        self::assertSame('security_network_access', $firstRow->getAttribute('data-setting-key'));
    }

    /** A stored Anywhere with no password reads Anywhere with the hint that it waits for one. */
    public function testRemoteAccessHintShowsOnlyForAnywhereWithoutAPassword(): void
    {
        $hidden = fn(NetworkAccess $access, AuthMethod $method): bool => $this->element(
            $this->xpath($this->render(['networkAccess' => $access, 'authMethod' => $method])),
            '//*[@id="network-access-hint"]',
        )->hasAttribute('hidden');

        self::assertFalse($hidden(NetworkAccess::Anywhere, AuthMethod::None));
        self::assertTrue($hidden(NetworkAccess::Anywhere, AuthMethod::Forms));
        self::assertTrue($hidden(NetworkAccess::LocalOnly, AuthMethod::None));
    }

    /**
     * The note under Network Access gives devices outside the network as the reason Anywhere
     * asks once, not this page, because the desktop window always reaches Tabularr over plain
     * HTTP on this computer, where that is safe.
     */
    public function testThePlainHttpNoteNamesDevicesOutsideTheNetwork(): void
    {
        $note = $this->element($this->xpath($this->render(['plainHttpPage' => true])), '//*[@id="security-plain-http-note"]');
        $text = preg_replace('/\s+/', ' ', $note->textContent);

        self::assertSame(
            'Saving Anywhere asks you to confirm once, because Tabularr answers over plain HTTP, and a password typed on a device outside your network would travel unencrypted.',
            $text,
        );
    }

    /** A runtime that gives every visitor one address is named, and the page says so whatever is set. */
    public function testTheRelayedVisitorsCalloutShowsOnlyWhereVisitorsShareAnAddress(): void
    {
        $callout = '//*[@id="security-relayed-visitors"]';

        self::assertSame(0, $this->countNodes($this->xpath($this->render()), $callout));

        $xpath = $this->xpath($this->render(['visitorRelay' => "Podman's slirp4netns network"]));
        $text = preg_replace('/\s+/', ' ', $this->element($xpath, $callout)->textContent);
        self::assertIsString($text);
        self::assertStringContainsString('A password is what protects Tabularr here.', $text);
        self::assertStringContainsString("Podman's slirp4netns network gives every visitor the same address", $text);
        self::assertStringContainsString('cannot tell them apart', $text);
    }

    /** The refused-name notice lists the names it holds and counts the older ones it let go. */
    public function testTheRefusedNameNoticeCountsTheNamesItNoLongerLists(): void
    {
        $notice = '//*[@id="security-refused-host-names"]';

        self::assertStringNotContainsString('older', $this->noticeText($notice, 0));
        self::assertStringContainsString('media.lan', $this->noticeText($notice, 0));
        self::assertStringContainsString('It also refused 37 older names, which this list no longer shows.', $this->noticeText($notice, 37));
        self::assertStringContainsString('It also refused 1 older name, which this list no longer shows.', $this->noticeText($notice, 1));
    }

    /** The notice's text with one refused name and `$older` older ones, its spaces made plain. */
    private function noticeText(string $notice, int $older): string
    {
        $xpath = $this->xpath($this->render(['refusedHostNames' => ['media.lan'], 'olderRefusedNames' => $older]));

        return (string) preg_replace('/[\s\x{00A0}]+/u', ' ', $this->element($xpath, $notice)->textContent);
    }

    /** Allowed Networks sits in the advanced section with both fill buttons. */
    public function testAllowedNetworksRowCarriesBothFillButtons(): void
    {
        $xpath = $this->xpath($this->render([
            'allowedNetworks' => '100.64.0.0/10',
            'serverNetworks'  => ['2001:db8:1::/64', '203.0.113.0/24'],
        ]));

        $input = $this->element($xpath, '//section[@id="network"][@data-advanced]//input[@id="allowed_networks"]');
        self::assertSame('allowed_networks', $input->getAttribute('name'));
        self::assertSame('100.64.0.0/10', $input->getAttribute('value'));

        $server = $this->element($xpath, '//*[@id="allowed-networks-server"]');
        self::assertSame('2001:db8:1::/64, 203.0.113.0/24', $server->getAttribute('data-allowed-networks-preset'));
        self::assertFalse($server->hasAttribute('disabled'));
        self::assertSame(
            IpRange::TAILSCALE_BLOCK,
            $this->element($xpath, '//*[@id="allowed-networks-tailscale"]')->getAttribute('data-allowed-networks-preset'),
        );
        self::assertStringNotContainsString('counts as local already', $this->render(['serverNetworks' => ['2001:db8:1::/64']]));
    }

    /** With every server network local, the server button has nothing to add and says why. */
    public function testServerNetworksButtonIsDisabledWhenEveryNetworkIsLocal(): void
    {
        $html = $this->render(['serverNetworks' => []]);

        self::assertTrue($this->element($this->xpath($html), '//*[@id="allowed-networks-server"]')->hasAttribute('disabled'));
        self::assertStringContainsString('Every network on this server counts as local already.', $html);
    }

    /**
     * Certificate Validation is about outbound HTTPS to Servarr/Plex, not about
     * logging in, so it sits in its own card. But still inside the one form the
     * single Save button submits.
     */
    public function testCertificateValidationIsOutsideTheAccessPolicyCardButInsideTheForm(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(
            1,
            $this->countNodes($xpath, '//form[@id="security-auth-form"]//*[@id="certificate_validation"]'),
            'certificate validation must stay inside the form so Save submits it',
        );
        self::assertSame(
            0,
            $this->countNodes($xpath, '//*[@id="security-access-policy"]//*[@id="certificate_validation"]'),
            'certificate validation is not an access-policy setting and must not hide with it',
        );
    }

    /**
     * The Security page shipped its own Save button: label "Save", no id, always
     * enabled, and a status span called `security-save-status`. Every other settings
     * page renders `#settings-save-btn` / `#settings-save-status`, says "Save",
     * and starts disabled until something is dirty. Behavior that comes from
     * `form.js-settings-form` finding those ids.
     *
     * The button cannot move inside the form (the API Tokens card below it is not part
     * of it), so it associates with `form="security-auth-form"` instead. That is the one
     * shape difference the shared wiring has to tolerate, and it is asserted here.
     */
    public function testTheActionBarSaveButtonMatchesEveryOtherSettingsPage(): void
    {
        $html = $this->render();
        $xpath = $this->xpath($html);

        self::assertSame(
            0,
            $this->countNodes($xpath, '//*[@id="security-save-status"]'),
            'the status pill must use the shared id so the shared wiring targets it',
        );
        self::assertSame(
            1,
            $this->countNodes($xpath, '//*[@id="settings-save-status"]'),
            'the Security page should render the shared #settings-save-status pill',
        );

        $form = $this->element($xpath, '//form[@id="security-auth-form"]');
        self::assertStringContainsString(
            'js-settings-form',
            $form->getAttribute('class'),
            'without js-settings-form the page keeps an always-enabled Save button',
        );
        self::assertSame(
            '#settings-save-status',
            $form->getAttribute('hx-target'),
            'the save response has to land in the shared status pill',
        );

        $button = $this->element($xpath, '//*[@id="settings-save-btn"]');
        self::assertSame('submit', $button->getAttribute('type'));
        self::assertSame(
            'security-auth-form',
            $button->getAttribute('form'),
            'the button sits outside the form, so it must associate with it explicitly',
        );
        self::assertTrue(
            $button->hasAttribute('disabled'),
            'Save starts disabled everywhere else; it must here too',
        );
        self::assertSame(
            'Save',
            trim($button->textContent),
            'the shared label is "Save"',
        );
    }

    /**
     * A token's path mappings are set once at mint time and never editable, so the
     * card is the only place a wrong rule can be spotted. Without this row a token
     * that mistranslates every path it is sent looks exactly like one with no rules
     * at all. In both cases the task launches and quietly matches nothing.
     */
    public function testTheTokenCardShowsAPathMappingItCarries(): void
    {
        $html = $this->render(['tokens' => [
            new ApiToken(
                1,
                'Bazarr',
                'tbr_abcdef0123456789',
                ['tasks:run'],
                null,
                null,
                '',
                '',
                [['remote' => '/data/media', 'local' => '/srv/library/media']],
            ),
        ]]);
        $xpath = $this->xpath($html);

        $chip = $this->element($xpath, '//*[contains(concat(" ", normalize-space(@class), " "), " badge--wrap ")]');
        self::assertStringContainsString('/data/media', $chip->textContent);
        self::assertStringContainsString('/srv/library/media', $chip->textContent);
    }

    /** The row is absent entirely for the ordinary token, which carries no rules. */
    public function testTheTokenCardOmitsThePathRowWhenThereAreNoMappings(): void
    {
        $html = $this->render(['tokens' => [
            new ApiToken(2, 'Sonarr', 'tbr_abcdef0123456789', ['tasks:run'], null, null, '', ''),
        ]]);
        $xpath = $this->xpath($html);

        self::assertSame(
            0,
            $this->countNodes($xpath, '//*[contains(concat(" ", normalize-space(@class), " "), " badge--wrap ")]'),
        );
    }

    /**
     * The two session preferences had registry rows, real readers
     * ({@see \App\Web\Security\AuthPolicyFactory}, {@see \App\Web\Controllers\AuthController})
     * and no control anywhere. Changeable only with a SQL client. Both rows now render
     * inside the one form the page's Save button submits.
     */
    public function testTheSessionsCardRendersBothPreferencesInsideTheSaveForm(): void
    {
        $xpath = $this->xpath($this->render(['sessionIdleMinutes' => 45, 'rememberMeDays' => 14]));

        foreach ([
            'security.session_idle_minutes' => '45',
            'security.remember_me_days'     => '14',
        ] as $field => $expected) {
            $input = $this->element(
                $xpath,
                '//form[@id="security-auth-form"]//*[@id="security-sessions"]//input[@name="' . $field . '"]',
            );
            self::assertSame('number', $input->getAttribute('type'));
            self::assertSame($expected, $input->getAttribute('value'), $field . ' should show its stored value');
        }
    }

    /**
     * The `min`/`max` attributes are read from the registry, not typed into the view. A
     * hand-written pair is free to disagree with the bounds SecurityController enforces,
     * and the symptom is a browser that refuses a value the server would have taken (or,
     * worse, waves through one it then rejects with a raw key name).
     */
    public function testTheSessionFieldsCarryTheRegistryBounds(): void
    {
        $xpath = $this->xpath($this->render());

        foreach (['security.session_idle_minutes', 'security.remember_me_days'] as $key) {
            $bounds = \App\Config\SettingsRegistry::intBounds($key);
            $input = $this->element($xpath, '//input[@name="' . $key . '"]');

            self::assertSame((string) $bounds['min'], $input->getAttribute('min'), $key . ' min');
            self::assertSame((string) $bounds['max'], $input->getAttribute('max'), $key . ' max');
        }
    }

    /**
     * "0 disables" is the only thing that makes the idle field's default legible. A bare
     * 0 in a timeout box reads as "times out immediately". The remember-me copy says where
     * the deadline is enforced, because shortening it does nothing to a session already
     * stamped with the old one.
     */
    public function testTheSessionRowsExplainTheirTwoNonObviousBehaviors(): void
    {
        $xpath = $this->xpath($this->render());

        $idle = $this->element($xpath, '//*[@id="row-session-idle"]');
        self::assertStringContainsString('0 is the default and disables it', $idle->textContent);

        $remember = $this->element($xpath, '//*[@id="row-remember-me"]');
        self::assertStringContainsString('A change applies from the next sign-in.', $remember->textContent);
    }

    /** The Current Password row lists the four things it guards, one item each, under a lead. */
    public function testTheCurrentPasswordRowListsWhatItGuards(): void
    {
        $xpath = $this->xpath($this->render(['authMethod' => AuthMethod::Forms, 'hasCredential' => true, 'username' => 'someone']));
        $row = $this->element($xpath, '//*[@id="row-current-password"]');

        self::assertSame('Tabularr asks for it before you can:', trim($this->element($xpath, './/*[@class="option-lines__lead"]', $row)->textContent));
        $items = $xpath->query('.//*[@role="listitem"]', $row);
        self::assertNotFalse($items);
        $texts = [];
        foreach ($items as $item) {
            self::assertInstanceOf(DOMElement::class, $item);
            $texts[] = trim($item->textContent);
        }
        self::assertSame([
            'change the username or the password',
            'turn sign-in off',
            'let local addresses in without signing in',
            'trust a new proxy while local addresses come in without signing in',
        ], $texts);
    }

    /** Triggers are set up on the Triggers page, so the token section offers New Token alone. */
    public function testTheTokenSectionCarriesNoTriggerWizard(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(0, $this->countNodes($xpath, '//*[@id="webhook-setup-modal"]'));
        self::assertSame(0, $this->countNodes($xpath, '//*[@id="webhook-setup-open"]'));
        self::assertSame(1, $this->countNodes($xpath, '//*[@id="api-tokens"]//*[@id="api-token-create-open"]'));
    }

    /** @param array<string, mixed> $overrides */
    private function render(array $overrides = []): string
    {
        return $this->renderer->render('pages/settings/security.php', array_merge([
            'authMethod'            => AuthMethod::None,
            'authRequirement'       => AuthRequirement::Enabled,
            'trustedProxies'        => '',
            'certificateValidation' => 'enabled',
            'username'              => '',
            'hasCredential'         => false,
            'tokens'                => [],
            'scopeGroups'           => [],
            'apiBasePath'           => '/api/v1',
            'sessionIdleMinutes'    => 0,
            'rememberMeDays'        => 30,
        ], $overrides));
    }

    private function countNodes(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->count();
    }

    private function element(DOMXPath $xpath, string $expression, ?\DOMNode $context = null): DOMElement
    {
        $nodes = $xpath->query($expression, $context);
        self::assertNotFalse($nodes);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
