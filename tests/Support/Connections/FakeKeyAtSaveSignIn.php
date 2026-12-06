<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Connections\Registry\SignIn\SignInAddress;
use App\Connections\Registry\SignIn\SignInChallenge;
use App\Connections\Registry\SignIn\SignInKeyAtSave;
use App\Connections\Registry\SignIn\SignInOutcome;
use App\Connections\Registry\SignIn\SignInRequest;
use App\Connections\Registry\SignIn\SignInServer;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * A Jellyfin sign-in that keeps the keys it holds as the service would, and records each
 * session it signs out, so a test counts what a dialog leaves on the service.
 */
final class FakeKeyAtSaveSignIn implements SignInKeyAtSave
{
    /** @var list<string> the keys the service holds */
    public array $keys = [];

    /** @var list<string> the sessions signed out, in order */
    public array $signedOut = [];

    /** @var list<array<string, string>> the state of each sign-in abandoned, in order */
    public array $abandoned = [];

    /** @var list<SignInRequest> the request of each sign-in abandoned */
    public array $abandonedFor = [];

    /** Whether the next finish fails, as when the service stops answering. */
    public bool $finishFails = false;

    /** @var list<SignInRequest> the request each key was created for */
    public array $createdFor = [];

    /** @var list<string> the keys deleted, in order */
    public array $deleted = [];

    /** Whether a deletion fails, as when the service refuses it or stops answering. */
    public bool $deleteFails = false;

    public function types(): array
    {
        return ['jellyfin'];
    }

    public function buttonLabel(): string
    {
        return 'Use Quick Connect';
    }

    public function returnsHere(): bool
    {
        return false;
    }

    public function approvalSite(): string
    {
        return '';
    }

    public function needsAddress(): bool
    {
        return true;
    }

    public function start(SignInRequest $request): Result
    {
        return Result::successWithObject(new SignInChallenge('123456', '', ['secret' => 's'], 600), '', LogLevel::Debug);
    }

    public function finish(SignInRequest $request, #[\SensitiveParameter] array $state): Result
    {
        if ($this->finishFails) {
            return Result::dependencyFailure('Jellyfin could not be reached.', LogLevel::Warning);
        }
        $server = new SignInServer('', true, [new SignInAddress('192.168.1.30', 8096, false, true)], 'session-1');

        return Result::successWithObject(SignInOutcome::finished([$server]), '', LogLevel::Debug);
    }

    public function createKey(SignInRequest $request, #[\SensitiveParameter] string $session): Result
    {
        $key = 'key-' . (count($this->createdFor) + 1) . '-of-' . $session;
        $this->keys[] = $key;
        $this->createdFor[] = $request;

        return Result::successWithString($key, '', LogLevel::Debug);
    }

    public function deleteKey(SignInRequest $request, #[\SensitiveParameter] string $session, #[\SensitiveParameter] string $key): Result
    {
        if ($this->deleteFails) {
            return Result::dependencyFailure('Jellyfin did not delete the API key and answered HTTP 500.', LogLevel::Warning);
        }
        $this->deleted[] = $key;
        $this->keys = array_values(array_diff($this->keys, [$key]));

        return Result::successWithBool(true, '', LogLevel::Debug);
    }

    public function abandon(SignInRequest $request, #[\SensitiveParameter] array $state): Result
    {
        $this->abandoned[] = $state;
        $this->abandonedFor[] = $request;

        return Result::successWithBool(true, '', LogLevel::Debug);
    }

    public function signOut(SignInRequest $request, #[\SensitiveParameter] string $session): void
    {
        $this->signedOut[] = $session;
    }
}
