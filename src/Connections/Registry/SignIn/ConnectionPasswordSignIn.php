<?php

declare(strict_types=1);

namespace App\Connections\Registry\SignIn;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * Signs in to a service with an account's username and password, and creates the connection's
 * key from that session only when the connection is saved.
 *
 * The password is sent once, to the address the request names, and never stored. The session
 * stays on the server until a save turns it into a key or the grant holding it leaves, which
 * signs it out, so a sign-in nobody saved leaves no key behind.
 */
interface ConnectionPasswordSignIn extends ConnectionPort, SignInSessionKeys
{
    /**
     * Signs an administrator in to the server at `$request->baseUrl` and answers the session.
     *
     * @return Result<string>
     */
    public function signIn(SignInRequest $request, string $username, #[\SensitiveParameter] string $password): Result;
}
