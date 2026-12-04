<?php

declare(strict_types=1);

namespace App\Connections\Registry\SignIn;

use App\Core\Models\Result;

/**
 * A sign-in that creates its key only when the connection is saved.
 *
 * Its finish answers the signed-in session as each server's token, which never leaves the
 * server. A save turns that session into a key with {@see createKey()}, deletes the key again
 * with {@see deleteKey()} when the save is refused, and ends the session with
 * {@see signOut()}. A canceled dialog and an expired grant sign out without creating a key,
 * so nothing the user did not save stays on the service.
 */
interface SignInKeyAtSave extends ConnectionSignIn, SignInSessionKeys
{
    /**
     * Ends a started sign-in nobody finished. The service opens its session as the user approves
     * it, so a sign-in dropped between the approval and the finish has a session to sign out.
     *
     * @param array<string, string> $state the challenge's state, as start returned it
     * @return Result<bool> whether there was a session to end
     */
    public function abandon(SignInRequest $request, #[\SensitiveParameter] array $state): Result;
}
