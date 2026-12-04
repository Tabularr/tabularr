<?php

declare(strict_types=1);

namespace App\Config\Deployment;

/**
 * Decides `server.listen` once for a Desktop Server, before its first Caddyfile render.
 *
 * A fresh install gets {@see ListenScope::ThisComputer}. An upgraded one keeps every
 * interface only while every visitor from the network signs in, and otherwise moves to this
 * computer, which `bin/provision.php` records for the one-time notice. A stored value is
 * never replaced, and an install that is not a Desktop Server is left alone, because the
 * setting means nothing there.
 *
 * It is pure, like {@see SecretProvisioner}: a decoded document and three facts go in, and
 * a {@see ListenScopeDecision} comes out.
 */
final class ListenScopeProvisioner
{
    /**
     * @param array<string, mixed> $document
     * @param bool $fresh True when this install has never served anyone: no config.json yet, or a claim code still pending.
     * @param bool $desktopServer {@see \App\Core\Lifecycle\DesktopServer::runsHere()}
     * @param bool $networkVisitorsSignIn {@see \App\Web\Security\AuthPolicy::networkVisitorsSignIn()} for the stored settings.
     */
    public function provision(array $document, bool $fresh, bool $desktopServer, bool $networkVisitorsSignIn): ListenScopeDecision
    {
        $global = $document['global_config'] ?? null;
        if (!$desktopServer || !is_array($global)) {
            return new ListenScopeDecision($document, false, false);
        }

        // Any stored value is a decision, a hand-edited typo included, which
        // ListenScope::fromSetting() reads as this computer.
        if (array_key_exists(ListenScope::SETTING, $global)) {
            return new ListenScopeDecision($document, false, false);
        }

        $keepsTheNetwork = !$fresh && $networkVisitorsSignIn;
        $global[ListenScope::SETTING] = $keepsTheNetwork ? ListenScope::Network->value : ListenScope::ThisComputer->value;
        $document['global_config'] = $global;

        return new ListenScopeDecision($document, true, !$fresh && !$keepsTheNetwork);
    }
}
