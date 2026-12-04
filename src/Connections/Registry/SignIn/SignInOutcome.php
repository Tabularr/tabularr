<?php

declare(strict_types=1);

namespace App\Connections\Registry\SignIn;

/**
 * Where a sign-in stands when the dialog asks: still waiting for the user's approval, or
 * finished with the servers it reaches.
 */
final readonly class SignInOutcome
{
    /**
     * @param list<SignInServer> $servers
     * @param string $accountSession the account's own session of a {@see SignInDevices} sign-in,
     *        which only removes the device of an earlier sign-in, or ''
     */
    private function __construct(
        public bool $pending,
        public string $message,
        public array $servers,
        #[\SensitiveParameter]
        public string $accountSession = '',
    ) {}

    /** The approval has not arrived, and `$message` says what the user still has to do. */
    public static function pending(string $message): self
    {
        return new self(true, $message, []);
    }

    /** @param list<SignInServer> $servers */
    public static function finished(array $servers, #[\SensitiveParameter] string $accountSession = ''): self
    {
        return new self(false, '', $servers, $accountSession);
    }
}
