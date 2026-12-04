<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Auth\User;
use App\Auth\UserRepository;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;

/**
 * The current password a change to the sign-in account asks for while sign-in is on.
 *
 * A signed-in session and a visitor the local-address exemption lets in can each use every
 * page, so neither may replace the account, weaken the sign-in rules or carry the account
 * away in an encrypted settings file without knowing the password. A wrong answer counts
 * as a failed sign-in, so this field is no faster to guess than the sign-in page. A browser
 * {@see KnownBrowser} recognizes is counted in its own bucket here as at the sign-in, so past
 * the ceiling it can still change the password while an unknown browser cannot.
 *
 * Nothing is asked while sign-in is off or no password exists. Anyone the app answers can
 * then use it without one, and turning sign-in off in config.json stays the way back in.
 */
final readonly class CurrentPasswordCheck
{
    /** The form field every guarded save and every guarded settings file posts. */
    public const string FIELD = 'current_password';

    public function __construct(
        private UserRepository    $userRepository,
        private PasswordHasher    $passwordHasher,
        private LoginRateLimiter  $loginRateLimiter,
        private AuthPolicyFactory $authPolicyFactory,
        private ResultHandler     $resultHandler,
        private KnownBrowser      $knownBrowser,
    ) {}

    /** Whether sign-in is on and the account has a password, so a guarded change asks for it. */
    public function applies(): bool
    {
        return $this->guardedAccount() !== null;
    }

    /**
     * Why the request's current password does not open a guarded change, or null when it does.
     *
     * @param string $missing The sentence shown when the field is empty, which names the change.
     */
    public function refusal(Request $request, string $missing): ?string
    {
        $user = $this->guardedAccount();
        if ($user === null) {
            return null;
        }

        $policy = $this->authPolicyFactory->current();
        $clientIp = $this->authPolicyFactory->clientAddress($policy)->ip;
        $browserId = $this->knownBrowser->idFrom($request);
        $throttle = $this->loginRateLimiter->check($clientIp, $browserId)->log($this->resultHandler, __METHOD__);
        if ($throttle->isFailure()) {
            return ReaderMessage::of($throttle);
        }

        $current = $request->getStringInput(self::FIELD);
        if ($current === '') {
            return $missing;
        }
        if (!$this->passwordHasher->verify($current, $user->passwordHash)) {
            $this->loginRateLimiter->recordFailure($clientIp, $user->username, $browserId);

            return 'The current password is wrong.';
        }

        return null;
    }

    /** The account a guarded change needs the password of, or null while nothing is guarded. */
    private function guardedAccount(): ?User
    {
        if (!$this->authPolicyFactory->current()->isEnabled()) {
            return null;
        }

        $userResult = $this->userRepository->findFirst()->log($this->resultHandler, __METHOD__);
        $user = $userResult->isSuccess() ? $userResult->getValue() : null;

        return $user instanceof User && $user->passwordHash !== '' ? $user : null;
    }
}
