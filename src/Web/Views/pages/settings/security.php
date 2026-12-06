<?php
declare(strict_types=1);

use App\Auth\ApiToken;
use App\Auth\ApiTokenExpiry;
use App\Config\Deployment\ListenScope;
use App\Config\SettingsRegistry;
use App\Core\Net\IpRange;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Controllers\SecurityController;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\ViewEscape;
use App\Web\Security\AuthMethod;
use App\Web\Security\AuthRequirement;
use App\Web\Security\NetworkAccess;
use App\Web\Services\SettingsValueLabels;

/**
 * The Security settings page: sign-in, the access policy, sessions, the network settings
 * and the API tokens. Tokens are listed under a mask and revealed on demand, so the page
 * source holds none of them.
 *
 * It is on the settings shell (docs/SETTINGS_UI.md) with one form wrapping the
 * header, the five sections and the rail. The form is not a `SettingsPage` case, because
 * `SecurityController::save()` validates the policy fields as one unit, so the header
 * carries Save and no Reset, and the Show advanced switch renders unconditionally. The API
 * tokens section carries `data-settings-form-exclude`, because its buttons post on their
 * own. The New Token modal sits after the form in `partials/settings/security/modals.php`.
 *
 * Expected variables injected by SecurityController::index():
 * @var AuthMethod $authMethod Currently configured authentication method.
 * @var AuthRequirement $authRequirement Which requests authentication applies to.
 * @var string $trustedProxies Raw comma-separated CIDR list.
 * @var NetworkAccess $networkAccess Which networks the app serves.
 * @var string $allowedNetworks Raw comma-separated CIDR list that counts as local for Network Access.
 * @var string $visitorRelay What gives every visitor the same address, or '' where each keeps their own.
 * @var bool $plainHttpPage Whether this page reached the browser over plain HTTP.
 * @var string $apiAllowedOrigins Raw comma-separated web origins whose pages may call the API.
 * @var string $allowedHostNames Raw comma-separated host names the app answers to beside its own.
 * @var list<string> $refusedHostNames Host names the app refused a visit under, for the notice.
 * @var int $olderRefusedNames How many older refused names the notice no longer lists.
 * @var list<string> $serverNetworks This server's subnets outside the local blocks, for the fill button.
 * @var string $certificateValidation Outbound-TLS strictness setting.
 * @var int $sessionIdleMinutes Stored `security.session_idle_minutes` (0 = no idle timeout).
 * @var int $sessionMaxAgeDays Stored `security.session_max_age_days` (0 = no absolute lifetime).
 * @var int $rememberMeDays Stored `security.remember_me_days`.
 * @var string $username Configured account name, or ''.
 * @var bool $hasCredential Whether a password is already stored.
 * @var list<ApiToken> $tokens Existing tokens (newest first).
 * @var list<array{id: string, label: string, icon: string, description: string, scopes: list<array{id: string, label: string, description: string}>}> $scopeGroups
 *      Grantable scopes grouped by category, for the create-token picker.
 * @var string $apiBasePath Base path of the external API (e.g. "/api/v1").
 * @var bool $showAdvancedSettings Stored state of the "Show advanced" switch.
 */

/** @var list<ApiToken> $tokens */
$tokens = $tokens ?? [];
/** @var list<array{id: string, label: string, icon: string, description: string, scopes: list<array{id: string, label: string, description: string}>}> $scopeGroups */
$scopeGroups = $scopeGroups ?? [];
$apiBasePath = Cast::toString($apiBasePath ?? '/api/v1');

$csrf = $_SESSION['_csrf_token'] ?? '';
$csrfEsc = ViewEscape::escape(Cast::toString($csrf));

$dateFormatter = $dateFormatter ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */

// A token that no longer authenticates is hidden by default and revealed on demand,
// whether it was revoked or its date passed. Both are the same thing to a reader of this
// list: a name that will not work. Usable tokens are always shown.
$activeRows = array_values(array_filter($tokens, static fn(ApiToken $t): bool => $t->isUsable()));
$revokedRows = array_values(array_filter($tokens, static fn(ApiToken $t): bool => !$t->isUsable()));

// Scope id to friendly label, so a granted-scope chip shows "Tasks Run" rather than the raw
// "tasks:run". The chip names its group because three groups each have a Read. Anything not
// in the registry falls back to the raw id, so an unknown scope still shows something.
$scopeLabels = [];
foreach ($scopeGroups as $group) {
    foreach ($group['scopes'] as $scope) {
        $scopeLabels[$scope['id']] = $group['label'] . ' ' . $scope['label'];
    }
}

// Authentication block.
$authMethod = ($authMethod ?? null) instanceof AuthMethod ? $authMethod : AuthMethod::None;
$authRequirement = ($authRequirement ?? null) instanceof AuthRequirement ? $authRequirement : AuthRequirement::Enabled;
$trustedProxies = Cast::toString($trustedProxies ?? '');
// What the "Use Private Networks" button writes into the field. Read from IpRange
// rather than typed out here, because this list and the one `isLocal()` tests against
// have to be the same set, or the local-address exemption would wave through an address
// whose forwarded header the app then refuses to believe.
$trustedProxyPreset = implode(', ', IpRange::localBlocks());
$certificateValidation = Cast::toString($certificateValidation ?? 'enabled');
$networkAccess = ($networkAccess ?? null) instanceof NetworkAccess ? $networkAccess : NetworkAccess::LocalOnly;
$allowedNetworks = Cast::toString($allowedNetworks ?? '');
$apiAllowedOrigins = Cast::toString($apiAllowedOrigins ?? '');
$allowedHostNames = Cast::toString($allowedHostNames ?? '');
$refusedHostNames = Cast::toStringList($refusedHostNames ?? []);
$olderRefusedNames = Cast::toInt($olderRefusedNames ?? 0);
// What the two fill buttons add to Allowed Networks. Both come from the server, so the
// button and the gate read one table: ServerNetworks for this machine and IpRange for Tailscale.
$serverNetworkPreset = implode(', ', Cast::toStringList($serverNetworks ?? []));
$tailscalePreset = IpRange::TAILSCALE_BLOCK;

// Session knobs. The bounds are read from the registry rather than typed into the
// `min`/`max` attributes, so the browser's own refusal and the server's refusal in
// SecurityController::save() cannot disagree about what the range is.
$sessionIdleBounds = SettingsRegistry::intBounds('security.session_idle_minutes');
$sessionMaxAgeBounds = SettingsRegistry::intBounds('security.session_max_age_days');
$sessionMaxAgeDays = isset($sessionMaxAgeDays)
    ? Cast::toInt($sessionMaxAgeDays)
    : SettingsRegistry::defaultInt('security.session_max_age_days');
$rememberMeBounds = SettingsRegistry::intBounds('security.remember_me_days');
$sessionIdleMinutes = isset($sessionIdleMinutes)
    ? Cast::toInt($sessionIdleMinutes)
    : SettingsRegistry::defaultInt('security.session_idle_minutes');
$rememberMeDays = isset($rememberMeDays)
    ? Cast::toInt($rememberMeDays)
    : SettingsRegistry::defaultInt('security.remember_me_days');
$username = Cast::toString($username ?? '');
$hasCredential = (bool) ($hasCredential ?? false);
$authEnabled = $authMethod->isEnabled();
$showLocalAddressWarning = $authEnabled
    && $authRequirement === AuthRequirement::DisabledForLocalAddresses
    && $networkAccess === NetworkAccess::LocalOnly
    && trim($trustedProxies) === '';
// Disabled for Local Addresses takes effect only under Local Network Only, so the page says
// so while the two are chosen together.
$showLocalExemptionOff = $authEnabled
    && $authRequirement === AuthRequirement::DisabledForLocalAddresses
    && $networkAccess === NetworkAccess::Anywhere;
$showRemoteAccessHint = !$authEnabled && $networkAccess === NetworkAccess::Anywhere;
$visitorRelay = Cast::toString($visitorRelay ?? '');
$plainHttpPage = (bool) ($plainHttpPage ?? false);

// These three are comboboxes, like every other dropdown in the app. `name` makes each
// own a hidden input, so the form posts the same fields a <select> would. Option lists
// are built from the enums themselves, so adding a method is one case in one file.
$methodComboOptions = [];
foreach (AuthMethod::cases() as $case) {
    $methodComboOptions[] = ['value' => $case->value, 'label' => $case->label()];
}
$methodComboConfig = [
    'name'    => 'authentication_method',
    'options' => $methodComboOptions,
    'value'   => $authMethod->value,
];

$networkAccessComboOptions = [];
foreach (NetworkAccess::cases() as $case) {
    $networkAccessComboOptions[] = ['value' => $case->value, 'label' => $case->label()];
}
$networkAccessComboConfig = [
    'name'    => 'network_access',
    'options' => $networkAccessComboOptions,
    'value'   => $networkAccess->value,
];

// Null outside a Desktop Server, which hides the Reachable From row.
$listenScope = ($listenScope ?? null) instanceof ListenScope ? $listenScope : null;
$listenScopeComboConfig = null;
if ($listenScope !== null) {
    $listenScopeComboOptions = [];
    foreach (ListenScope::cases() as $case) {
        $listenScopeComboOptions[] = ['value' => $case->value, 'label' => $case->label()];
    }
    $listenScopeComboConfig = [
        'name'    => 'listen_scope',
        'options' => $listenScopeComboOptions,
        'value'   => $listenScope->value,
    ];
}

$requirementComboOptions = [];
foreach (AuthRequirement::cases() as $case) {
    $requirementComboOptions[] = ['value' => $case->value, 'label' => $case->label()];
}
$requirementComboConfig = [
    'name'    => 'authentication_required',
    'options' => $requirementComboOptions,
    'value'   => $authRequirement->value,
];

// The mint form's Expires field. The enum owns the vocabulary, so the option list is built
// from it rather than restated here, and the default is the enum's own.
$expiryComboOptions = [];
foreach (ApiTokenExpiry::all() as $case) {
    $expiryComboOptions[] = ['value' => $case->value, 'label' => $case->label()];
}
$expiryComboConfig = [
    'name'    => 'expires',
    'options' => $expiryComboOptions,
    'value'   => ApiTokenExpiry::DEFAULT->value,
];

// Certificate validation is a plain setting rather than an enum, because it is consumed
// by TlsVerificationPolicy in the Core HTTP layer, which has no business importing a
// web-layer enum just to name three strings.
$certificateComboOptions = [];
foreach (SettingsValueLabels::CERTIFICATE_VALIDATION as $value => $label) {
    $certificateComboOptions[] = ['value' => $value, 'label' => $label];
}
$certificateComboConfig = [
    'name'    => 'certificate_validation',
    'options' => $certificateComboOptions,
    'value'   => $certificateValidation,
];

$showAdvancedSettings = (bool) ($showAdvancedSettings ?? false);

// $advancedToggleHtml is used because Security has no SettingsPage case (see the enum's
// docblock), so it renders the switch directly rather than asking a page for its
// advanced keys.
require __DIR__ . '/../../partials/settings/_advanced.php';
/** @var callable(bool): string $advancedToggleHtml */

// Password bounds come from the developer-curated constants, so this copy cannot drift
// from what PasswordHasher::validate() enforces.
$passwordRules = SecurityController::passwordRules();
$passwordMin = $passwordRules['min'];
$passwordMax = $passwordRules['max'];

$shellSections = [
    'authentication'         => ['title' => 'Authentication', 'icon' => Icon::Security->glyph(), 'description' => 'Whether reaching Tabularr takes a sign-in, and the account it takes.', 'help' => HelpSubject::SignInMethods->topic()],
    'security-access-policy' => ['title' => 'Access Policy', 'icon' => 'fa-network-wired', 'description' => 'Which networks and host names reach Tabularr, and which requests have to sign in.'],
    'security-sessions'      => ['title' => 'Sessions', 'icon' => Icon::Time->glyph(), 'description' => 'How long a sign-in from the sign-in page lasts.'],
    'network'                => ['title' => 'Network and Certificates', 'icon' => 'fa-diagram-project', 'description' => 'Which proxies Tabularr trusts to report the address of a visitor, which networks count as local, which web pages may call the API, and how strictly Tabularr checks the HTTPS addresses it calls.', 'tag' => 'Advanced', 'advanced' => true, 'help' => HelpSubject::NetworkAndCertificates->topic()],
    'api-tokens'             => ['title' => 'API Tokens', 'icon' => 'fa-key', 'description' => 'What Sonarr, Radarr, Lidarr, or a script sends to call a trigger URL or ' . $apiBasePath . '.'],
];
require __DIR__ . '/../../partials/settings/_shell.php';
/** @var callable(string, string=): string $sectionHead */
/** @var callable(string=): string $shellRail */
?>

<div class="settings-page"<?= $showAdvancedSettings ? '' : ' data-hide-advanced' ?>>

    <?php /*
         One form, five sections. It wraps the header too, so the single Save button owns
         every policy field. The button keeps `form="security-auth-form"` as the explicit
         association settingsSaveButton() in settings-defaults.js resolves.
    */ ?>
    <form id="security-auth-form"
          class="settings-auth-form js-settings-form"
          hx-post="/settings/security/save"
          hx-target="#settings-save-status"
          hx-swap="innerHTML" method="post">
        <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">

        <header class="settings-action-bar" data-page-head>
            <div class="settings-header-text">
                <h1 class="settings-action-bar-title">Security</h1>
                <p class="settings-header-sub">Who can reach Tabularr, and what an external app authenticates with.</p>
            </div>
            <div class="settings-action-bar-actions">
                <?= $advancedToggleHtml($showAdvancedSettings) ?>
                <button id="settings-save-btn" type="submit" form="security-auth-form"
                        class="btn btn--primary" disabled>
                    <i class="<?= Icon::Save->classes() ?>" aria-hidden="true"></i>
                    Save
                </button>
                <span id="settings-save-status" class="settings-save-status" role="status" aria-live="polite"></span>
            </div>
        </header>

        <div class="settings-page-main">
            <?php include __DIR__ . '/../../partials/settings/security/section-authentication.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/security/section-access-policy.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/security/section-sessions.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/security/section-network.php'; ?>
            <?php include __DIR__ . '/../../partials/settings/security/section-api-tokens.php'; ?>
        </div>

        <?= $shellRail() ?>
    </form>

    <?php include __DIR__ . '/../../partials/settings/security/modals.php'; ?>

</div><?php // /.settings-page
