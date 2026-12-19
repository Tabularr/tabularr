<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Net\IpRange;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * Refuses a request from outside the local network unless Network Access allows it.
 *
 * {@see \App\Web\WebKernel::dispatchRequest()} asks it before the session, `AuthGuard` and
 * every public route, so a refused client gets no session, no CSRF token and no Mercure
 * cookie. It reads the policy fresh on every call, for the reason {@see AuthPolicy} gives.
 * docs/SECURITY.md "Network access" holds the rule as a table.
 */
final readonly class NetworkAccessGuard
{
    public function __construct(
        private AuthPolicyFactory        $authPolicyFactory,
        private Config                   $config,
        private PublicRouteRegistry      $publicRouteRegistry,
        private UntrustedProxySighting   $untrustedProxySighting,
        private LoggerInterface          $logger,
        private PlainHttpVisitorSighting $plainHttpVisitorSighting,
        private LoopbackRelay            $loopbackRelay,
        private LoopbackRelaySighting    $loopbackRelaySighting,
    ) {}

    /**
     * Decide whether this request may go on.
     *
     * A local client, or one inside `security_allowed_networks`, is always served. Anywhere
     * serves a remote `/api/v1/*` call, whose bearer token is a credential of its own, and a
     * remote browser only while a password is set.
     */
    public function guard(Request $request): NetworkAccessDecision
    {
        $policy = $this->authPolicyFactory->current();

        return $this->decide($request, $policy, $this->authPolicyFactory->clientAddress($policy));
    }

    /**
     * Decide this request under policy values that are not saved yet.
     *
     * {@see \App\Web\Controllers\SecurityController::save()} asks it, so a save never
     * refuses the browser that made it. The client address resolves under the submitted
     * trusted proxies, because removing a proxy changes what address the saver has.
     *
     * @param list<string> $trustedProxies
     * @param list<string> $allowedNetworks
     */
    public function decideUnder(
        Request       $request,
        NetworkAccess $access,
        bool          $passwordSet,
        array         $trustedProxies,
        array         $allowedNetworks,
    ): NetworkAccessDecision {
        $client = $this->authPolicyFactory->clientAddressUnder($trustedProxies);

        return $this->decideFor($request, $client, $access, $passwordSet, $allowedNetworks);
    }

    /**
     * Why this request would be refused under rules spelled as config.json stores them, or
     * null when they serve it. A settings import asks it before writing rules from a file.
     */
    public function refusalUnder(Request $request, string $authenticationMethod, string $networkAccess, string $trustedProxies, string $allowedNetworks): ?string
    {
        $decision = $this->decideUnder(
            $request,
            NetworkAccess::fromSetting($networkAccess),
            AuthMethod::fromSetting($authenticationMethod)->isEnabled(),
            IpRange::parseList($trustedProxies),
            IpRange::parseList($allowedNetworks),
        );

        return $decision->allowed ? null : $decision->reason;
    }

    /**
     * The 403 for a refused request, in the shape the client reads, or null to go on.
     *
     * HTMX, `fetch`, a JSON client and any `/api/` or `/ui/` path get JSON with the decision's `code`.
     * A page navigation gets a plain page with no layout, no stylesheet and no app name,
     * because the visitor may be a scanner learning what answers on this port.
     */
    public function refusalFor(Request $request): ?Response
    {
        $policy = $this->authPolicyFactory->current();
        $client = $this->authPolicyFactory->clientAddress($policy);
        $this->untrustedProxySighting->record($client);
        $decision = $this->decide($request, $policy, $client);
        if ($decision->allowed) {
            $this->recordPlainHttpVisitor($policy, $client);
            $this->recordLoopbackRelay($request, $client);

            return null;
        }

        // Debug, because a scanner on the port would otherwise fill the Events page.
        $this->logger->debug(sprintf(
            'Refused %s %s from %s: %s',
            $request->getMethod(),
            LogText::path($request->getPath()),
            $client->forLog(),
            $decision->code,
        ), LogCategory::forClass(self::class));

        if ($request->isHtmx() || $request->wantsJson() || str_starts_with($request->getPath(), '/api/') || str_starts_with($request->getPath(), '/ui/')) {
            return Response::json([
                'ok'    => false,
                'error' => NameMark::plain($decision->reason),
                'code'  => $decision->code,
            ], 403)->withHeader('Cache-Control', 'no-store');
        }

        return Response::html(self::pageHtml($decision), 403)->withHeader('Cache-Control', 'no-store');
    }

    /** Records a served visitor from outside the local network that this request reached unencrypted. */
    private function recordPlainHttpVisitor(AuthPolicy $policy, ClientAddress $client): void
    {
        if (PlainHttpVisitor::servesInClearUnder($policy, $client, $this->config->getSecurityAllowedNetworks())) {
            $this->plainHttpVisitorSighting->record($client->ip);
        }
    }

    /** Records the host a visitor from this computer's loopback asked for when it is not this computer's own. */
    private function recordLoopbackRelay(Request $request, ClientAddress $client): void
    {
        $host = $this->loopbackRelay->foreignHostOf($request, $client);
        if ($host !== null) {
            $this->loopbackRelaySighting->record($host);
        }
    }

    private function decide(Request $request, AuthPolicy $policy, ClientAddress $client): NetworkAccessDecision
    {
        return $this->decideFor(
            $request,
            $client,
            NetworkAccess::fromSetting($this->config->getSecurityNetworkAccess()),
            $policy->isEnabled(),
            IpRange::parseList($this->config->getSecurityAllowedNetworks()),
        );
    }

    /**
     * The rule itself, on explicit values, which docs/SECURITY.md "Network access" tabulates.
     *
     * @param list<string> $allowedNetworks
     */
    private function decideFor(
        Request       $request,
        ClientAddress $client,
        NetworkAccess $access,
        bool          $passwordSet,
        array         $allowedNetworks,
    ): NetworkAccessDecision {
        // A block covering every address would serve the whole internet without a password,
        // so a hand-edited one matches nothing.
        $allowedNetworks = array_values(array_filter(
            $allowedNetworks,
            static fn(string $block): bool => !IpRange::coversEveryAddress($block),
        ));
        if ($client->isLocal() || $client->isInside($allowedNetworks)) {
            return NetworkAccessDecision::allow();
        }

        if ($access !== NetworkAccess::Anywhere) {
            return NetworkAccessDecision::refuseRemote();
        }

        if ($passwordSet || $this->publicRouteRegistry->carriesItsOwnCredential($request)) {
            return NetworkAccessDecision::allow();
        }

        return NetworkAccessDecision::refuseWithoutPassword();
    }

    /**
     * The plain refusal page, which names the setting and the config.json key that change the answer.
     * It has no stylesheet to draw a name in, so its sentences give the words alone.
     */
    private static function pageHtml(NetworkAccessDecision $decision): string
    {
        $needsPassword = $decision->code === NetworkAccessDecision::REMOTE_ACCESS_NEEDS_PASSWORD;
        $title = $needsPassword ? 'Password Required' : 'Local Network Only';
        $paragraphs = $needsPassword
            ? [
                $decision->reason,
                'Set a password in ' . NameMark::of(SettingsPath::Security->value) . ' from a device on the local network, or through an SSH tunnel to the server.',
            ]
            : [
                $decision->reason,
                NameMark::fromStars('To allow other networks, set a password and set *Network Access* to *Anywhere* in ') . NameMark::of(SettingsPath::Security->value) . '.',
                'From outside the local network, connect through an SSH tunnel to the server, '
                . 'or set <code>security_network_access</code> to <code>anywhere</code> in config.json when a password is set.',
            ];

        return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex">'
            . '<title>' . $title . '</title></head><body>'
            . '<h1>' . $title . '</h1><p>' . implode('</p><p>', array_map(NameMark::plain(...), $paragraphs)) . '</p>'
            . '</body></html>';
    }
}
