<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Connections\Registry\SignIn\ConnectionPasswordSignIn;
use App\Connections\Registry\SignIn\SignInRequest;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * A Jellyfin and Emby password sign-in that keeps the keys it holds as the service would, and
 * records each sign-in and each session it signs out, so a test counts what a save leaves.
 */
final class FakePasswordSignIn implements ConnectionPasswordSignIn
{
    /** @var list<string> the keys the service holds */
    public array $keys = [];

    /** @var list<string> the sessions signed out, in order */
    public array $signedOut = [];

    /** @var list<array{SignInRequest, string}> each sign-in's request and username */
    public array $signedIn = [];

    public function __construct(private readonly string $password = 'right') {}

    public function types(): array
    {
        return ['jellyfin', 'emby'];
    }

    public function signIn(SignInRequest $request, string $username, #[\SensitiveParameter] string $password): Result
    {
        if ($password !== $this->password) {
            return Result::invalidArgumentFailure('Jellyfin did not accept this username and password.', LogLevel::Notice);
        }
        $this->signedIn[] = [$request, $username];

        return Result::successWithString('session-of-' . $username, '', LogLevel::Debug);
    }

    public function createKey(SignInRequest $request, #[\SensitiveParameter] string $session): Result
    {
        $key = 'key-' . (count($this->keys) + 1) . '-of-' . $session;
        $this->keys[] = $key;

        return Result::successWithString($key, '', LogLevel::Debug);
    }

    public function deleteKey(SignInRequest $request, #[\SensitiveParameter] string $session, #[\SensitiveParameter] string $key): Result
    {
        $this->keys = array_values(array_diff($this->keys, [$key]));

        return Result::successWithBool(true, '', LogLevel::Debug);
    }

    public function signOut(SignInRequest $request, #[\SensitiveParameter] string $session): void
    {
        $this->signedOut[] = $session;
    }
}
