<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Connections\Registry\SignIn\SignInAddress;
use App\Connections\Registry\SignIn\SignInChallenge;
use App\Connections\Registry\SignIn\SignInDevices;
use App\Connections\Registry\SignIn\SignInOutcome;
use App\Connections\Registry\SignIn\SignInRequest;
use App\Connections\Registry\SignIn\SignInServer;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * A Plex sign-in that keeps the account's devices as plex.tv would, and records each device it
 * removes and the session it removed it with, so a test counts what a save leaves on plex.tv.
 */
final class FakeDeviceSignIn implements SignInDevices
{
    /** @var list<string> the client identifiers of the devices the account lists */
    public array $devices = [];

    /** @var list<array{string, string}> each device removed, with the session that removed it */
    public array $removed = [];

    /** Whether plex.tv refuses the removal. */
    public bool $removeFails = false;

    public function types(): array
    {
        return ['plex'];
    }

    public function buttonLabel(): string
    {
        return 'Sign In with Plex';
    }

    public function returnsHere(): bool
    {
        return true;
    }

    public function approvalSite(): string
    {
        return '';
    }

    public function needsAddress(): bool
    {
        return false;
    }

    public function start(SignInRequest $request): Result
    {
        return Result::successWithObject(new SignInChallenge('', 'https://app.plex.tv/auth', ['pin' => '1'], 600), '', LogLevel::Debug);
    }

    public function finish(SignInRequest $request, array $state): Result
    {
        return Result::successWithObject(
            SignInOutcome::finished([new SignInServer('Lab', true, [new SignInAddress('192.168.1.10', 32400, false, true)], 'server-token')], 'account-session'),
            '',
            LogLevel::Debug,
        );
    }

    public function removeDevice(SignInRequest $request, string $accountSession, string $clientId): Result
    {
        if ($this->removeFails) {
            return Result::dependencyFailure('plex.tv did not remove the device and answered HTTP 503.', LogLevel::Warning);
        }
        if (!in_array($clientId, $this->devices, true)) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        $this->devices = array_values(array_diff($this->devices, [$clientId]));
        $this->removed[] = [$clientId, $accountSession];

        return Result::successWithBool(true, '', LogLevel::Debug);
    }

    public function removalSteps(bool $saved = true): string
    {
        return $saved
            ? 'open Plex Web at app.plex.tv, select Settings, then Authorized Devices under your account, and remove the older device named Tabularr, because the newest one is the device this connection uses now'
            : 'open Plex Web at app.plex.tv, select Settings, then Authorized Devices under your account, and remove the device named Tabularr whose last sign-in has the time of this message';
    }
}
