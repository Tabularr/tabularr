<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Core\Utils\NameMark;
use App\Auth\UserRepository;
use App\Config\Config;
use App\Config\Deployment\ListenScope;
use App\Core\Lifecycle\DesktopServer;
use App\Core\Utils\ResultHandler;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Web\Config\Icon;
use App\Web\Controllers\SecurityController;
use App\Web\Security\AuthMethod;
use App\Web\Security\AuthRequirement;
use App\Web\Security\CurrentPasswordCheck;
use App\Web\Security\NetworkAccess;
use App\Web\Security\PlainHttpVisitor;
use App\Web\Security\RelayedVisitors;

/**
 * What the setup's Security step shows: Sign-In and Who Can Connect, read from the settings.
 *
 * The step posts to the Security page's save, so every refusal docs/SECURITY.md lists holds,
 * and it adds no setting. Each Who Can Connect card names the stored keys it writes, and the
 * save keeps every key the step does not post. The step never turns sign-in off: with sign-in
 * on, blank password fields keep the current password.
 *
 * @phpstan-type WhoCanConnect array{value: string, label: string, desc: string, iconHtml: string, checked: bool, sets: array<string, string>}
 */
final readonly class SetupSecurityStep
{
    /** The field the Security page's save reads Reachable From from. */
    private const string LISTEN_FIELD = 'listen_scope';

    /** What the empty password field says while a password is saved, which never reaches the page. */
    public const string SAVED_SIGN_IN_HINT = '•••••••• Saved, blank keeps it';

    public function __construct(
        private Config             $config,
        private UserRepository     $userRepository,
        private PlainHttpVisitor   $plainHttpVisitor,
        private RelayedVisitors    $relayedVisitors,
        private HostPackageManager $packageManager,
        private CurrentPasswordCheck $currentPasswordCheck,
        private ResultHandler      $resultHandler,
    ) {}

    /**
     * The step's values for its partial.
     *
     * `hidden` names the fields the cards and the password field write through
     * `data-setup-sets`. Each posts only while one of them sets it, so a change another tab made
     * since this page loaded stays.
     *
     * @return array{
     *     username: string,
     *     signInOn: bool,
     *     signInSaved: bool,
     *     asksCurrentPassword: bool,
     *     accountDesc: string,
     *     signInSets: array<string, string>,
     *     hidden: list<string>,
     *     choices: list<WhoCanConnect>,
     *     desktop: bool,
     *     missingChoice: string,
     *     relay: string,
     *     plainHttpWarning: bool
     * }
     */
    public function view(): array
    {
        $method = AuthMethod::fromSetting($this->config->getSecurityAuthenticationMethod());
        $access = NetworkAccess::fromSetting($this->config->getSecurityNetworkAccess());
        $desktop = DesktopServer::runsHere();
        $listen = $desktop ? ListenScope::fromSetting($this->config->fileSettingString(ListenScope::SETTING)) : null;

        // A password typed while sign-in is off turns it on with the login page, and every
        // visitor signs in. With sign-in on, the stored method and requirement stay.
        $signInSets = $method->isEnabled() ? [] : [
            'authentication_method'   => AuthMethod::Forms->value,
            'authentication_required' => AuthRequirement::Enabled->value,
        ];
        $choices = $this->choices($access, $listen);
        $hidden = array_keys($signInSets);
        foreach ($choices as $choice) {
            $hidden = [...$hidden, ...array_keys($choice['sets'])];
        }

        return [
            'username'         => $this->storedUsername(),
            'signInOn'         => $method->isEnabled(),
            'signInSaved'      => $this->signInSaved(),
            // A new password or a new username needs the current one once sign-in is on.
            'asksCurrentPassword' => $this->currentPasswordCheck->applies(),
            'accountDesc'      => $this->accountDesc($method, $access),
            'signInSets'       => $signInSets,
            'hidden'           => array_values(array_unique($hidden)),
            'choices'          => $choices,
            'desktop'          => $desktop,
            'missingChoice'    => $desktop ? '' : $this->missingChoiceLine(),
            'relay'            => $this->relayedVisitors->relayName(),
            // The save asks for a confirmation only when it moves to Anywhere over plain HTTP,
            // so the warning shows for that case alone.
            'plainHttpWarning' => $access !== NetworkAccess::Anywhere && !$this->plainHttpVisitor->requestIsEncrypted(),
        ];
    }

    /**
     * The Who Can Connect cards, one per choice that exists on this install, with the stored
     * keys each one writes.
     *
     * @return list<WhoCanConnect>
     */
    private function choices(NetworkAccess $access, ?ListenScope $listen): array
    {
        $network = $listen === null ? [] : [self::LISTEN_FIELD => ListenScope::Network->value];
        // A Desktop server answers the network only while every visitor signs in, so its save refuses the rest.
        $needsPassword = $listen === null ? '' : ' Needs a password.';
        $checked = match (true) {
            $listen === ListenScope::ThisComputer => 'this_computer',
            $access === NetworkAccess::Anywhere   => 'anywhere',
            default                               => 'local_network',
        };

        $choices = [];
        if ($listen !== null) {
            $choices[] = [
                'value' => 'this_computer',
                'label' => ListenScope::ThisComputer->label(),
                'desc'  => 'Only this computer reaches Tabularr, from any account on it. Other devices get no answer.',
                'iconHtml' => Icon::ReachThisComputer->html(),
                'sets'  => [self::LISTEN_FIELD => ListenScope::ThisComputer->value, 'network_access' => NetworkAccess::LocalOnly->value],
            ];
        }
        $choices[] = [
            'value' => 'local_network',
            'label' => NetworkAccess::LocalOnly->label(),
            'desc'  => NameMark::fromStars('Devices on your local network reach Tabularr, and so does any network in *Allowed Networks*. Every other request is refused.') . $needsPassword,
            'iconHtml' => Icon::ReachLocalNetwork->html(),
            'sets'  => [...$network, 'network_access' => NetworkAccess::LocalOnly->value],
        ];
        $choices[] = [
            'value' => 'anywhere',
            'label' => NetworkAccess::Anywhere->label(),
            'desc'  => 'Any device that reaches this address gets the sign-in page, from your network or from the internet. Needs a password.',
            'iconHtml' => Icon::ReachAnywhere->html(),
            'sets'  => [...$network, 'network_access' => NetworkAccess::Anywhere->value],
        ];

        $cards = [];
        foreach ($choices as $choice) {
            $cards[] = [...$choice, 'checked' => $choice['value'] === $checked];
        }

        return $cards;
    }

    /** Why This Computer Only is missing on a service or a container. */
    private function missingChoiceLine(): string
    {
        $runsAs = $this->packageManager->distribution === HostDistribution::Container
            ? 'in a container'
            : 'as a service';

        return 'This Computer Only is a choice in the Mac app, and on Windows where Setup installed Tabularr in your Windows account. Here Tabularr runs ' . $runsAs . ', which answers on every network address.';
    }

    /** What the account fields do, and what they leave open. */
    private function accountDesc(AuthMethod $method, NetworkAccess $access): string
    {
        if (!$method->isEnabled()) {
            return sprintf(
                'At least %d characters. Leaving both password fields blank keeps sign-in off, and anyone who reaches Tabularr can use it, change its settings, and run its tasks.',
                SecurityController::passwordRules()['min'],
            );
        }
        // The rule of AuthPolicy::allowsWithoutCredentials(), which holds under Local Network Only alone.
        $localSkips = $access === NetworkAccess::LocalOnly
            && AuthRequirement::fromSetting($this->config->getSecurityAuthenticationRequired()) === AuthRequirement::DisabledForLocalAddresses;

        return ($localSkips
            ? NameMark::fromStars('Sign-in is on, and a device on your local network skips it, because *Authentication Required* is *Disabled for Local Addresses*.')
            : 'Sign-in is on.') . ' Leave both password fields blank to keep the current password.';
    }

    /** Whether a password is saved, which the password field says without showing it. */
    private function signInSaved(): bool
    {
        $userResult = $this->userRepository->findFirst()->log($this->resultHandler, __METHOD__);
        $user = $userResult->isSuccess() ? $userResult->getValue() : null;

        return $user !== null && $user->passwordHash !== '';
    }

    /** The account's name as stored, or "" while there is none. */
    private function storedUsername(): string
    {
        $userResult = $this->userRepository->findFirst()->log($this->resultHandler, __METHOD__);
        $user = $userResult->isSuccess() ? $userResult->getValue() : null;

        return $user === null ? '' : $user->username;
    }
}
