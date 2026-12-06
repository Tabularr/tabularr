<?php

declare(strict_types=1);

namespace App\Connections\Registry\SignIn;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Signs in to a service on the user's approval, so the dialog fills the key without typing.
 *
 * A sign-in starts, waits while the user approves it on the service or its account site, and
 * finishes with the servers it reaches. Each step is one request the user's click sends, and
 * nothing waits on the service in between.
 */
interface ConnectionSignIn extends ConnectionPort
{
    /** The dialog's button that starts the sign-in, such as `Sign In with Plex`. */
    public function buttonLabel(): string;

    /**
     * Whether the approval page is on another site that sends the browser back to the app,
     * which the dialog then opens in a window of its own as the button is pressed.
     */
    public function returnsHere(): bool;

    /**
     * The site whose page approves the sign-in, such as plex.tv, which the dialog names when that
     * page opens in the web browser, or "" when the server itself approves it.
     */
    public function approvalSite(): string;

    /**
     * Whether the sign-in asks the server at the address entered, so the dialog offers it under
     * the key once there is one. A sign-in that finds the address offers it first.
     */
    public function needsAddress(): bool;

    /** @return Result<SignInChallenge> */
    public function start(SignInRequest $request): Result;

    /**
     * Asks whether the user approved, and when they did, which servers the sign-in reaches.
     *
     * @param array<string, string> $state the challenge's state, as start returned it
     * @return Result<SignInOutcome>
     */
    public function finish(SignInRequest $request, #[\SensitiveParameter] array $state): Result;
}
