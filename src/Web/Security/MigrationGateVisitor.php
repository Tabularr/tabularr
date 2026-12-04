<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Auth\SessionLifetime;
use App\Web\Http\Request;

/**
 * Whether the visitor of the migration gate's page may read the text of a failed update or of a
 * backup that was not made, which can name folders on the computer Tabularr runs on.
 *
 * Once sign-in is on, that text is for a person who could use Tabularr, so a visitor reads it
 * when they are on this computer by {@see LoopbackRelay::isOnThisComputer()}, when sign-in would
 * let them in without credentials, or when their session was signed in and none of its own
 * deadlines has passed. Anyone else gets a sentence that names no folder.
 *
 * The gate runs before the settings hydrator and {@see AuthGuard}, which read the database the
 * gate holds back, so this reads no table: the sign-in policy is the one Config held when the
 * process started, and the session is judged by what it holds. A session whose password was
 * changed since it began, which only the `users` table knows, still reads the text, which names
 * folders and grants nothing. Basic sign-in sends its password on every request and keeps no
 * session, so its visitors read the text only on this computer.
 */
final readonly class MigrationGateVisitor
{
    public function __construct(
        private AuthPolicyFactory $authPolicyFactory,
        private LoopbackRelay     $loopbackRelay,
    ) {}

    /**
     * @param \Closure(): ?array<array-key, mixed> $session Reads the visitor's session without
     *        writing it, or answers null when the visitor has none. It is asked only when the
     *        address does not decide, so a visitor on this computer starts no session.
     */
    public function mayReadDetails(Request $request, \Closure $session): bool
    {
        $policy = $this->authPolicyFactory->current();
        $client = $this->authPolicyFactory->clientAddress($policy);
        if ($this->loopbackRelay->isOnThisComputer($request, $client)
            || $policy->allowsWithoutCredentials($client, $this->loopbackRelay->foreignHostOf($request, $client) !== null)) {
            return true;
        }

        $read = $session();
        if ($read === null || !SessionLifetime::isSignedIn($read)) {
            return false;
        }
        $now = time();
        $lifetime = new SessionLifetime($policy->idleTimeoutMinutes, $policy->maxAgeDays);
        foreach ([$lifetime->idleDeadline($read), $lifetime->maxAgeDeadline($read), SessionLifetime::rememberDeadline($read)] as $deadline) {
            if ($deadline !== null && $now > $deadline) {
                return false;
            }
        }

        return true;
    }
}
