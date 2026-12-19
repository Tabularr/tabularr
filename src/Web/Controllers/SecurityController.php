<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Utils\NameMark;
use App\Auth\ApiToken;
use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Auth\UserRepository;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Deployment\ListenScope;
use App\Config\SettingsRegistry;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Lifecycle\DesktopServer;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Net\IpRange;
use App\Core\Net\ServerNetworks;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\StatusTone;
use App\Web\Security\ApiCors;
use App\Web\Security\AppHostNames;
use App\Web\Security\AuthMethod;
use App\Web\Security\AuthPolicy;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\AuthRequirement;
use App\Web\Security\CsrfService;
use App\Web\Security\CurrentPasswordCheck;
use App\Web\Security\HostNameGuard;
use App\Web\Security\KnownBrowser;
use App\Web\Security\NetworkAccess;
use App\Web\Security\NetworkAccessDecision;
use App\Web\Security\NetworkAccessGuard;
use App\Web\Security\PasswordHasher;
use App\Web\Security\PlainHttpVisitor;
use App\Web\Security\RelayedVisitors;
use App\Web\Security\SessionAuthenticator;
use App\Web\Services\SettingsSearchIndex;
use App\Web\Templating\ViewRenderer;

/**
 * The Security settings page.
 *
 * It hosts the sign-in method and credential, the access policy with Network Access, the
 * session knobs, the network and certificate settings, and the API tokens.
 *
 * The JSON token endpoints stay on {@see ApiTokenController}, and this controller owns the
 * page and the authentication save.
 */
class SecurityController
{
    public function __construct(
        private readonly Config               $config,
        private readonly ConfigJsonStore      $configJsonStore,
        private readonly UserRepository       $userRepository,
        private readonly PasswordHasher       $passwordHasher,
        private readonly SessionAuthenticator $sessionAuthenticator,
        private readonly ApiTokenService      $apiTokenService,
        private readonly ApiTokenRepository   $apiTokenRepository,
        private readonly CsrfService          $csrfService,
        private readonly ViewRenderer         $viewRenderer,
        private readonly ResultHandler        $resultHandler,
        private readonly LoggerInterface      $logger,
        private readonly MercureSettings      $mercureSettings,
        private readonly AppSettingsRepository $appSettingsRepository,
        private readonly NetworkAccessGuard   $networkAccessGuard,
        private readonly ServerNetworks       $serverNetworks,
        private readonly PlainHttpVisitor     $plainHttpVisitor,
        private readonly HostNameGuard        $hostNameGuard,
        private readonly CurrentPasswordCheck $currentPasswordCheck,
        private readonly AuthPolicyFactory    $authPolicyFactory,
        private readonly KnownBrowser         $knownBrowser,
        private readonly SettingsSearchIndex  $settingLabels,
        private readonly RelayedVisitors      $relayedVisitors = new RelayedVisitors(),
    ) {}

    /**
     * GET /settings/security renders the page.
     */
    public function index(Request $request): Response
    {
        $tokensResult = $this->apiTokenRepository->listAll()->log($this->resultHandler, __METHOD__);
        // This is the filter the JSON list endpoint uses. An internal token is plumbing
        // rather than a credential the user created. See ApiToken::isInternal().
        $tokens = $tokensResult->isSuccess()
            ? array_values(array_filter(
                $tokensResult->getValue(),
                static fn(#[\SensitiveParameter] ApiToken $token): bool => !$token->isInternal(),
            ))
            : [];

        $userResult = $this->userRepository->findFirst()->log($this->resultHandler, __METHOD__);
        $user = $userResult->isSuccess() ? $userResult->getValue() : null;

        $content = $this->viewRenderer->render('pages/settings/security.php', [
            'tokens'                => $tokens,
            'scopeGroups'           => $this->apiTokenService->scopeGroupsForView(),
            'csrfToken'             => $this->csrfService->ensureSessionToken(),
            'apiBasePath'           => '/api/v1',
            'authMethod'            => AuthMethod::fromSetting($this->config->getSecurityAuthenticationMethod()),
            'authRequirement'       => AuthRequirement::fromSetting($this->config->getSecurityAuthenticationRequired()),
            'trustedProxies'        => $this->config->getSecurityTrustedProxies(),
            'networkAccess'         => NetworkAccess::fromSetting($this->config->getSecurityNetworkAccess()),
            // Null outside a Desktop Server, where the row is not shown because it means nothing.
            'listenScope'           => DesktopServer::runsHere()
                ? ListenScope::fromSetting($this->config->fileSettingString(ListenScope::SETTING))
                : null,
            'allowedNetworks'       => $this->config->getSecurityAllowedNetworks(),
            'apiAllowedOrigins'     => $this->config->getSecurityApiAllowedOrigins(),
            'allowedHostNames'      => $this->hostNameGuard->allowedSetting(),
            'refusedHostNames'      => $this->hostNameGuard->refusedNames(),
            'olderRefusedNames'     => $this->hostNameGuard->olderRefusedNameCount(),
            'serverNetworks'        => $this->serverNetworks->outsideLocal(),
            'visitorRelay'          => $this->relayedVisitors->relayName(),
            'plainHttpPage'         => !$this->plainHttpVisitor->requestIsEncrypted(),
            'certificateValidation' => $this->config->getSecurityCertificateValidation(),
            'username'              => $user->username ?? '',
            'hasCredential'         => $user !== null,
            'showAdvancedSettings'  => $this->config->settingBool('ui.show_advanced_settings'),
            // All three are app_settings rows, read through the registry-backed wrapper so the
            // page cannot show a different default from the one AuthPolicyFactory and
            // AuthController resolve at request time.
            'sessionIdleMinutes'    => $this->config->settingInt('security.session_idle_minutes'),
            'sessionMaxAgeDays'     => $this->config->settingInt('security.session_max_age_days'),
            'rememberMeDays'        => $this->config->settingInt('security.remember_me_days'),
        ]);

        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'  => 'Security Settings',
            'activeNav'  => 'security',
            'contentHtml'    => $content,
            'csrfToken'  => $this->csrfService->ensureSessionToken(),
            'mercureUrl' => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]);

        return Response::html($html);
    }

    /**
     * POST /settings/security/save persists the authentication and TLS settings.
     *
     * They are validated as one unit and persisted once everything checks out. A partial
     * save here is how an owner locks themselves out, because writing `method = forms` and
     * then failing on the password leaves authentication on with no credential to satisfy
     * it.
     *
     * A field the request did not carry keeps its stored value, so Setup's Security step, which
     * shows a few of them, undoes no change another tab made to the rest.
     */
    public function save(Request $request): Response
    {
        $method = $request->getInputParam('authentication_method') === null
            ? AuthMethod::fromSetting($this->config->getSecurityAuthenticationMethod())
            : AuthMethod::tryFrom(strtolower(trim($request->getStringInput('authentication_method'))));
        $requirement = $request->getInputParam('authentication_required') === null
            ? AuthRequirement::fromSetting($this->config->getSecurityAuthenticationRequired())
            : AuthRequirement::tryFrom(strtolower(trim($request->getStringInput('authentication_required'))));
        if ($method === null || $requirement === null) {
            $this->logger->notice('save rejected: unrecognized authentication option.', LogCategory::forClass(self::class));
            return Response::html($this->saveStatusHtml('Unrecognized authentication option.', true));
        }

        $certificateValidation = $request->getInputParam('certificate_validation') === null
            ? $this->config->getSecurityCertificateValidation()
            : strtolower(trim($request->getStringInput('certificate_validation')));
        if (!in_array($certificateValidation, ['enabled', 'disabled_for_local_addresses', 'disabled'], true)) {
            $this->logger->notice('save rejected: unrecognized certificate validation option.', LogCategory::forClass(self::class));
            return Response::html($this->saveStatusHtml('Unrecognized certificate validation option.', true));
        }

        // Trusted proxies are validated at save time because request time is too late
        // to complain: IpRange fails closed on an unparseable block, which is safe but
        // gives no sign of it. The local-address exemption behind the proxy stops
        // applying, and the user stares at a login page wondering why.
        $trustedProxies = $request->getInputParam('trusted_proxies') === null
            ? $this->config->getSecurityTrustedProxies()
            : trim($request->getStringInput('trusted_proxies'));
        $invalidBlocks = IpRange::invalidBlocks($trustedProxies);
        if ($invalidBlocks !== []) {
            $this->logger->notice('save rejected: unparseable trusted proxy entries.', LogCategory::forClass(self::class));
            return Response::html($this->saveStatusHtml(sprintf(
                'Unrecognized trusted proxy entry: %s. Use IP addresses or CIDR blocks like 172.16.0.0/12.',
                implode(', ', $invalidBlocks),
            ), true));
        }

        $storedAccess = NetworkAccess::fromSetting($this->config->getSecurityNetworkAccess());
        $access = $storedAccess;
        if ($request->getInputParam('network_access') !== null) {
            $access = NetworkAccess::tryFrom(strtolower(trim($request->getStringInput('network_access'))));
            if ($access === null) {
                $this->logger->notice('save rejected: unrecognized network access option.', LogCategory::forClass(self::class));
                return Response::html($this->saveStatusHtml('Unrecognized network access option.', true));
            }
        }

        $allowedNetworks = $request->getInputParam('allowed_networks') === null
            ? $this->config->getSecurityAllowedNetworks()
            : trim($request->getStringInput('allowed_networks'));
        $invalidNetworks = IpRange::invalidBlocks($allowedNetworks);
        if ($invalidNetworks !== []) {
            $this->logger->notice('save rejected: unparseable allowed network entries.', LogCategory::forClass(self::class));
            return Response::html($this->saveStatusHtml(sprintf(
                'Unrecognized allowed network entry: %s. Use IP addresses or CIDR blocks like %s.',
                implode(', ', $invalidNetworks),
                IpRange::TAILSCALE_BLOCK,
            ), true));
        }

        $everyAddress = array_values(array_filter(IpRange::parseList($allowedNetworks), IpRange::coversEveryAddress(...)));
        if ($everyAddress !== []) {
            $this->logger->notice('save rejected: an allowed network covers every address.', LogCategory::forClass(self::class));
            return Response::html($this->saveStatusHtml(sprintf(
                NameMark::fromStars('Not saved, because %s covers every address. To allow every network, set a password and set *Network Access* to *Anywhere*.'),
                implode(', ', $everyAddress),
            ), true));
        }

        // Each entry is checked here, because ApiCors drops one it cannot read and the page
        // calling the API would only see the browser refuse it.
        $apiAllowedOrigins = $request->getInputParam('api_allowed_origins') === null
            ? $this->config->getSecurityApiAllowedOrigins()
            : trim($request->getStringInput('api_allowed_origins'));
        $invalidOrigins = ApiCors::invalidEntries($apiAllowedOrigins);
        if ($invalidOrigins !== []) {
            $this->logger->notice('save rejected: unparseable allowed origin entries.', LogCategory::forClass(self::class));
            return Response::html($this->saveStatusHtml(sprintf(
                'Unrecognized allowed origin: %s. Use an origin like https://tools.example.com, with no path.',
                implode(', ', $invalidOrigins),
            ), true));
        }
        $apiAllowedOrigins = implode(', ', ApiCors::parseList($apiAllowedOrigins));

        // A list that leaves out the name this page is open under is refused, because the next
        // request from it would be.
        $allowedHostNames = $request->getInputParam('allowed_host_names') === null
            ? $this->hostNameGuard->allowedSetting()
            : trim($request->getStringInput('allowed_host_names'));
        $invalidHostNames = AppHostNames::invalidEntries($allowedHostNames);
        if ($invalidHostNames !== []) {
            $this->logger->notice('save rejected: unreadable allowed host name entries.', LogCategory::forClass(self::class));
            return Response::html($this->saveStatusHtml(sprintf(
                'Unrecognized host name: %s. Use a name like tabularr.example.com, with no scheme or port.',
                implode(', ', $invalidHostNames),
            ), true));
        }
        $allowedHostNames = implode(', ', AppHostNames::parseList($allowedHostNames));
        if (!$this->hostNameGuard->servesUnder($request, $allowedHostNames, $trustedProxies)) {
            $this->logger->notice('save rejected: the host names would refuse this page.', LogCategory::forClass(self::class));
            return Response::html($this->saveStatusHtml(
                'Not saved, because this page is open under a host name the list leaves out. Open Tabularr by its IP address to remove it.',
                true,
            ));
        }

        $listenResult = $this->resolveListenScope($request, $method, $requirement);
        $listenResult->log($this->resultHandler, __METHOD__);
        if ($listenResult->isFailure()) {
            return Response::html($this->saveStatusHtml(ReaderMessage::of($listenResult), true));
        }
        $listenScope = $listenResult->getValue();
        $storedListenScope = ListenScope::fromSetting($this->config->fileSettingString(ListenScope::SETTING));

        $storedPasswordSet = AuthMethod::fromSetting($this->config->getSecurityAuthenticationMethod())->isEnabled();
        $accessResult = $this->resolveNetworkAccess($request, $method, $access, $storedAccess, $storedPasswordSet, $trustedProxies, $allowedNetworks);
        $accessResult->log($this->resultHandler, __METHOD__);
        if ($accessResult->isFailure()) {
            return Response::html($this->saveStatusHtml(ReaderMessage::of($accessResult), true));
        }
        $access = $accessResult->getValue();

        // Opening the app to every network from a page served over plain HTTP is allowed once
        // the saver confirms that passwords from other networks then travel unencrypted. The
        // page's confirm dialog sends `accept_plain_http` with that one save, and nothing stores it.
        $opensOverPlainHttp = $access === NetworkAccess::Anywhere
            && $storedAccess !== NetworkAccess::Anywhere
            && !$this->plainHttpVisitor->requestIsEncrypted();
        if ($opensOverPlainHttp && $request->getStringInput('accept_plain_http') !== '1') {
            $this->logger->debug('save refused: Anywhere over plain HTTP was not accepted.', LogCategory::forClass(self::class));
            return Response::html($this->saveStatusHtml(
                'Not saved, because Tabularr is served over plain HTTP, so passwords from other networks would travel unencrypted. '
                . NameMark::fromStars('Save again and confirm to allow *Anywhere* anyway, or serve Tabularr over HTTPS first.'),
                true,
            ));
        }

        // Session knobs, validated here for the same reason the proxy list is: they are
        // int rows with declared bounds, and a value the registry would refuse must not
        // reach the store. SettingsRegistry::intBoundError() is the one comparison the
        // scalar settings pages use, so this page cannot develop its own idea of the range.
        //
        // A field the request did not carry is skipped rather than written, which is the
        // rule SettingsSaveController::saveFieldsForPage() states. A POST that omits a field
        // must not overwrite it, or a partial poster blanks the rest of the page. A field
        // that is present and empty is validated, because that is someone clearing a
        // required number.
        $sessionFields = [];
        foreach (['security.session_idle_minutes', 'security.session_max_age_days', 'security.remember_me_days'] as $sessionKey) {
            if ($request->getInputParam($sessionKey) === null) {
                continue;
            }

            $raw = trim($request->getStringInput($sessionKey));
            $error = SettingsRegistry::intBoundError($sessionKey, $raw, $this->settingLabels->labelOf($sessionKey));
            if ($error !== null) {
                $this->logger->notice('save rejected: ' . $error, LogCategory::forClass(self::class));
                return Response::html($this->saveStatusHtml($error, true));
            }
            $sessionFields[$sessionKey] = (string) (int) $raw;
        }

        $username = $request->getInputParam('username') === null
            ? $this->storedUsername()
            : trim($request->getStringInput('username'));
        $password = $request->getStringInput('password');
        $confirmation = $request->getStringInput('password_confirmation');

        $credentialResult = $this->resolveCredentialChange($method, $username, $password, $confirmation);
        $credentialResult->log($this->resultHandler, __METHOD__);
        if ($credentialResult->isFailure()) {
            return Response::html($this->saveStatusHtml(ReaderMessage::of($credentialResult), true));
        }

        // A change to the account or a weaker sign-in rule needs the current password once one
        // exists, so a borrowed session or a visitor the local exemption lets in cannot take
        // the account over.
        $currentPasswordRefusal = $this->currentPasswordRefusal($request, $method, $requirement, $username, $credentialResult->getValue(), $trustedProxies);
        if ($currentPasswordRefusal !== null) {
            $this->logger->notice('save refused: ' . $currentPasswordRefusal, LogCategory::forClass(self::class));
            return Response::html($this->saveStatusHtml($currentPasswordRefusal, true));
        }

        // Read before the save, while the account and the key are the ones the cookie was made for.
        $changesAccount = $credentialResult->getValue() || ($username !== '' && $username !== $this->storedUsername());
        $browserId = $this->knownBrowser->idFrom($request);

        // Credential first: if it fails we have not yet touched the policy, so the app
        // stays in whatever working state it was already in.
        $applyResult = $this->applyCredentialChange($credentialResult->getValue(), $username, $password);
        $applyResult->log($this->resultHandler, __METHOD__);
        if ($changesAccount) {
            // A browser that knew the old password stays no longer known, and this one, which
            // proved it, stays known under the new one. A rename whose password then failed
            // has changed the account too.
            $this->knownBrowser->reissueAfterCredentialChange($browserId, $this->plainHttpVisitor->requestIsEncrypted(), $method);
        }
        if ($applyResult->isFailure()) {
            return Response::html($this->saveStatusHtml('Could not save the credential. Check the log for details.', true));
        }

        $policy = [
            'security_authentication_method'   => $method->value,
            'security_authentication_required' => $requirement->value,
            'security_trusted_proxies'         => $trustedProxies,
            'security_certificate_validation'  => $certificateValidation,
            'security_network_access'          => $access->value,
            'security_allowed_networks'        => $allowedNetworks,
            'security_api_allowed_origins'     => $apiAllowedOrigins,
            AppHostNames::SETTING              => $allowedHostNames,
        ];
        if ($listenScope !== null) {
            $policy[ListenScope::SETTING] = $listenScope->value;
        }
        $policyResult = $this->persistPolicy($policy);
        $policyResult->log($this->resultHandler, __METHOD__);
        if ($policyResult->isFailure()) {
            return Response::html($this->saveStatusHtml('Could not save the security settings. Check the log for details.', true));
        }

        // app_settings rows, so they cannot ride along in the config.json mutation above.
        // Written last: the policy is what can lock an owner out, and a failure here
        // leaves the session knobs at their previous values rather than the policy at its.
        $sessionResult = $this->persistSessionSettings($sessionFields);
        $sessionResult->log($this->resultHandler, __METHOD__);
        if ($sessionResult->isFailure()) {
            return Response::html($this->saveStatusHtml('Could not save the session settings. Check the log for details.', true));
        }

        $this->keepTheSaverSignedIn($method);

        $this->logger->info(sprintf(
            'Security settings saved: sign-in method %s, required %s, network access %s, certificate validation %s.',
            $method->value,
            $requirement->value,
            $access->value,
            $certificateValidation,
        ), LogCategory::forClass(self::class));

        // Only a save that turns the password off closes remote access. A stored Anywhere that
        // never had a password served nobody remote, so moving it to Local Network Only closes
        // nothing.
        $closedRemoteAccess = $storedAccess === NetworkAccess::Anywhere
            && $access === NetworkAccess::LocalOnly
            && $storedPasswordSet
            && !$method->isEnabled();

        if ($listenScope !== null && $listenScope !== $storedListenScope) {
            return Response::html($this->saveStatusHtml('Saved. Reachable From takes effect when Tabularr restarts.', false));
        }

        return Response::html($this->saveStatusHtml(
            $closedRemoteAccess ? NameMark::fromStars('Saved. Network access is *Local Network Only*, because remote access needs a password.') : 'Saved.',
            false,
        ));
    }

    /**
     * The Reachable From value this save writes, null outside a Desktop Server, or the reason
     * it is refused.
     *
     * A Desktop Server serves the network only while every visitor from the network signs in,
     * so choosing Any Device on the Network without that is refused, and so is a sign-in
     * change that would leave a network that is already served without it. A field the
     * request did not carry keeps its stored value.
     *
     * @return Result<ListenScope|null>
     */
    private function resolveListenScope(Request $request, AuthMethod $method, AuthRequirement $requirement): Result
    {
        if (!DesktopServer::runsHere()) {
            return Result::successWithNullableObject(null, ListenScope::class, NameMark::fromStars('Reachable From applies to a *Desktop* install only.'), LogLevel::Debug);
        }

        $stored = ListenScope::fromSetting($this->config->fileSettingString(ListenScope::SETTING));
        $scope = $stored;
        if ($request->getInputParam('listen_scope') !== null) {
            $scope = ListenScope::tryFrom(strtolower(trim($request->getStringInput('listen_scope'))));
            if ($scope === null) {
                return Result::invalidArgumentFailure('Unrecognized Reachable From option.');
            }
        }

        $signsIn = (new AuthPolicy($method, $requirement, [], 0))->networkVisitorsSignIn();
        if ($scope === ListenScope::Network && !$signsIn) {
            return Result::invalidArgumentFailure($stored === ListenScope::Network
                ? NameMark::fromStars('Not saved, because other devices reach Tabularr and would use it without signing in. Set Reachable From to This Computer Only first, or keep a password with *Authentication Required* at *Enabled*.')
                : NameMark::fromStars('Not saved, because other devices may connect only while each one signs in. Set a password and set *Authentication Required* to *Enabled*.'), LogLevel::Debug);
        }

        return Result::successWithObject($scope, 'Reachable From resolved.', LogLevel::Debug);
    }

    /**
     * The Network Access value this save writes, or the reason it is refused.
     *
     * Choosing Anywhere without a password is refused, because it would serve nobody new.
     * Turning authentication off under Anywhere writes Local Network Only, since the gate
     * refuses remote browsers without a password either way. A stored Anywhere with no
     * password is kept, so an unrelated save still works on a hand-edited config.json. Last,
     * a save after which the gate would refuse this browser is refused, the network
     * counterpart of {@see keepTheSaverSignedIn()}.
     *
     * @param NetworkAccess $access The submitted value, or the stored one when none was sent.
     * @return Result<NetworkAccess>
     */
    private function resolveNetworkAccess(
        Request       $request,
        AuthMethod    $method,
        NetworkAccess $access,
        NetworkAccess $storedAccess,
        bool          $storedPasswordSet,
        string        $trustedProxies,
        string        $allowedNetworks,
    ): Result {
        $passwordSet = $method->isEnabled();
        $turnsPasswordOff = !$passwordSet && $storedPasswordSet;
        if ($access === NetworkAccess::Anywhere && !$passwordSet) {
            if ($storedAccess !== NetworkAccess::Anywhere) {
                return Result::invalidArgumentFailure('Set a password before allowing remote access.', LogLevel::Debug);
            }

            if ($turnsPasswordOff) {
                $access = NetworkAccess::LocalOnly;
            }
        }

        $decision = $this->networkAccessGuard->decideUnder(
            $request,
            $access,
            $passwordSet,
            IpRange::parseList($trustedProxies),
            IpRange::parseList($allowedNetworks),
        );
        if ($decision->allowed) {
            return Result::successWithObject($access, 'Network access resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::invalidArgumentFailure(
            $decision->code === NetworkAccessDecision::REMOTE_ACCESS_NEEDS_PASSWORD || $turnsPasswordOff
                ? 'Not saved, because this device is outside the local network and reaching Tabularr from there needs a password.'
                : NameMark::fromStars('Not saved, because *Local Network Only* would refuse this device. Keep *Anywhere*, or add its network to *Allowed Networks*.'),
            LogLevel::Debug,
        );
    }

    /**
     * Decide what the credential change is, and refuse the combinations that would
     * produce an unusable install.
     *
     * @return Result<bool> True when a new password must be written.
     */
    private function resolveCredentialChange(AuthMethod $method, string $username, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $confirmation): Result
    {
        $settingPassword = $password !== '' || $confirmation !== '';

        if ($settingPassword && $password !== $confirmation) {
            return Result::invalidArgumentFailure('The passwords do not match.', LogLevel::Debug);
        }

        if ($settingPassword) {
            if ($username === '') {
                return Result::invalidArgumentFailure('A username is required to set a password.', LogLevel::Debug);
            }

            $validation = $this->passwordHasher->validate($password);
            if ($validation->isFailure()) {
                return $validation;
            }
        }

        // Turning authentication ON is the dangerous direction: it must be impossible
        // to end up with a gate and no key. Either a password is being set right now,
        // or one is already stored for this username.
        if ($method->isEnabled()) {
            if ($username === '') {
                return Result::invalidArgumentFailure('A username is required to enable authentication.', LogLevel::Debug);
            }

            if (!$settingPassword && !$this->storedCredentialMatches($username)) {
                return Result::invalidArgumentFailure(
                    'Set a password before enabling authentication, or there would be no way to sign in.',
                    LogLevel::Debug,
                );
            }
        }

        // A username without a password renames the account. While no account exists there is
        // nothing to rename and nothing to store the name in, so the save says so, because
        // answering "saved" would drop what the person typed.
        if (!$settingPassword && $username !== '' && $this->storedUsername() === '') {
            return Result::invalidArgumentFailure(
                'Not saved, because a username needs a password. Enter a password too, or clear the username.',
                LogLevel::Debug,
            );
        }

        return Result::successWithBool($settingPassword, 'Credential change resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Write the credential, if one is being set or the account is being renamed.
     *
     * The rename happens first, even when a password is also being set. This app has one
     * account, and {@see UserRepository::upsertCredential()} keys on username, so a new
     * name and a new password sent straight into the upsert take the INSERT branch and
     * create a second row. The old row, and its still-valid password, then remain the one
     * {@see UserRepository::findFirst()} answers with. Renaming the existing row first
     * makes the upsert land on it.
     *
     * @return Result<null>
     */
    private function applyCredentialChange(bool $settingPassword, string $username, #[\SensitiveParameter] string $password): Result
    {
        $existingResult = $this->userRepository->findFirst();
        if ($existingResult->isFailure()) {
            return $existingResult;
        }

        $existing = $existingResult->getValue();
        if ($existing !== null && $username !== '' && $existing->username !== $username) {
            // This is an identity change, and the repository bumps the generation for it
            // too.
            $renameResult = $this->userRepository->renameAccount($existing->id, $username);
            if ($renameResult->isFailure()) {
                return $renameResult;
            }
        }

        if (!$settingPassword) {
            return Result::success('No credential change.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $upsertResult = $this->userRepository->upsertCredential($username, $this->passwordHasher->hash($password));
        if ($upsertResult->isFailure()) {
            return $upsertResult;
        }

        return Result::success('Credential stored.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Persist the policy keys into config.json's `global_config` in a single
     * mutation, so a failure part-way cannot leave the method and its scope
     * disagreeing.
     *
     * @param array<string, string> $values
     * @return Result<null>
     */
    private function persistPolicy(array $values): Result
    {
        $mutateResult = $this->configJsonStore->mutate(
            $this->config->getConfigJsonPath(),
            static function (array $document) use ($values): array {
                $globalConfig = (array) ($document['global_config'] ?? []);
                foreach ($values as $key => $value) {
                    $globalConfig[$key] = $value;
                }
                $document['global_config'] = $globalConfig;

                return $document;
            },
        );
        if ($mutateResult->isFailure()) {
            return $mutateResult;
        }

        return Result::success('Security policy persisted to config.json.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Persist the session preferences into `app_settings`.
     *
     * This is a different store from the policy above and therefore a separate write. The
     * two cannot be one transaction, which is why the ordering in save() matters. The
     * category and type come from the registry rather than being typed here, so a row
     * written by this page is indistinguishable from one written by a settings page.
     *
     * @param array<string, string> $values
     * @return Result<null>
     */
    private function persistSessionSettings(array $values): Result
    {
        foreach ($values as $key => $value) {
            $writeResult = $this->appSettingsRepository->upsertRaw(
                $key,
                $value,
            );
            if ($writeResult->isFailure()) {
                return $writeResult;
            }
        }

        return Result::success('Session settings persisted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Make sure the person who just saved is not the one locked out by it.
     *
     * Two things happen without this.
     *
     *  - Enabling authentication from `none`. The saver is anonymous, because there was no
     *    login to do, so their next request, the HTMX settle or a sidebar refresh, bounces
     *    to /login. They have just proved the credential /login would ask for, so the
     *    session is established here.
     *  - Changing the password while signed in. The generation bump invalidates every
     *    session including theirs, so it is re-stamped and only other browsers drop.
     */
    private function keepTheSaverSignedIn(AuthMethod $method): void
    {
        if (!$method->isEnabled()) {
            return;
        }

        $userResult = $this->userRepository->findFirst()->log($this->resultHandler, __METHOD__);
        if ($userResult->isFailure()) {
            return;
        }

        $user = $userResult->getValue();
        if ($user === null) {
            return;
        }

        if ($this->sessionAuthenticator->isAuthenticated()) {
            $this->sessionAuthenticator->restamp($user->sessionGeneration);
            return;
        }

        $this->sessionAuthenticator->establish($user);
        $this->csrfService->rotate();
        $this->logger->verbose('Signed the saving session in after enabling authentication.', LogCategory::forClass(self::class));
    }

    /**
     * Why this save needs the current password and did not give it, or null when it may go on.
     *
     * A new password, a new account name, turning sign-in off and relaxing Authentication
     * Required each need it while sign-in is on. So does a new Trusted Proxies entry while
     * local addresses skip sign-in, because a trusted proxy names the visitor's address, and
     * an entry for a host outside the network lets it name a local one. Any other change on
     * the page does not.
     */
    private function currentPasswordRefusal(
        Request $request,
        AuthMethod $method,
        AuthRequirement $requirement,
        string $username,
        bool $settingPassword,
        string $trustedProxies,
    ): ?string {
        $stored = $this->authPolicyFactory->current();
        $trustsAnotherProxy = array_diff(IpRange::parseList($trustedProxies), $stored->trustedProxies) !== [];
        $weakens = !$method->isEnabled()
            || ($stored->requirement === AuthRequirement::Enabled && $requirement !== AuthRequirement::Enabled)
            || ($requirement === AuthRequirement::DisabledForLocalAddresses && $trustsAnotherProxy);
        $renames = $username !== '' && $username !== $this->storedUsername();
        if (!$settingPassword && !$renames && !$weakens) {
            return null;
        }

        return $this->currentPasswordCheck->refusal(
            $request,
            'Not saved. Type the current password to change the account or relax the sign-in rules.',
        );
    }

    /** The account's name as stored, or "" while there is none. */
    private function storedUsername(): string
    {
        $userResult = $this->userRepository->findFirst()->log($this->resultHandler, __METHOD__);
        $user = $userResult->isSuccess() ? $userResult->getValue() : null;

        return $user === null ? '' : $user->username;
    }

    /** Whether a stored credential already exists for this username. */
    private function storedCredentialMatches(string $username): bool
    {
        $userResult = $this->userRepository->findByUsername($username)->log($this->resultHandler, __METHOD__);
        if ($userResult->isFailure()) {
            return false;
        }

        $user = $userResult->getValue();

        return $user !== null && $user->passwordHash !== '';
    }

    /**
     * POST /settings/security/host-names/allow adds a refused name to Allowed Host Names. The
     * page stays: its `host-name-settled` event names the list as it is now, which
     * `app/settings-security` writes into the field, and the name leaves the notice in place.
     */
    public function allowHostName(Request $request): Response
    {
        $result = $this->hostNameGuard->allow($request->getStringInput('name'))->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::html($this->saveStatusHtml(ReaderMessage::of($result), true), 422);
        }

        return $this->hostNameSettled($result->getValue());
    }

    /**
     * POST /settings/security/host-names/dismiss takes a refused name off the notice without
     * allowing it, and the name leaves the notice in place.
     */
    public function dismissHostName(Request $request): Response
    {
        $this->hostNameGuard->dismiss($request->getStringInput('name'));

        return $this->hostNameSettled(null);
    }

    /**
     * The answer to Add and Dismiss on a refused name, which raises `host-name-settled` on the
     * button that was pressed.
     *
     * @param string|null $allowed the Allowed Host Names list after an Add, or null after a Dismiss
     */
    private function hostNameSettled(?string $allowed): Response
    {
        return JsonResponseHeader::apply(Response::html(''), ['host-name-settled' => ['allowed' => $allowed]], $this->logger);
    }

    /** The same save status line the other settings pages render. */
    private function saveStatusHtml(string $message, bool $isError): string
    {
        return InlineStatus::html($message, $isError ? StatusTone::Error : StatusTone::Success, fade: !$isError);
    }

    /**
     * Password rules, for the view's help text. Reads the developer-curated constants so
     * the copy cannot drift from what {@see PasswordHasher::validate()} enforces.
     *
     * @return array{min: int, max: int}
     */
    public static function passwordRules(): array
    {
        return ['min' => SettingsRegistry::PASSWORD_MIN_LENGTH, 'max' => SettingsRegistry::PASSWORD_MAX_BYTES];
    }
}
