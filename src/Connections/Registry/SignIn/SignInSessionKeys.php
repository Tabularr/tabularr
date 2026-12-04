<?php

declare(strict_types=1);

namespace App\Connections\Registry\SignIn;

use App\Core\Models\Result;

/**
 * Turns a signed-in session on a service into the key a connection stores, at save.
 *
 * {@see SignInKeyAtSave} and {@see ConnectionPasswordSignIn} both end in a session that never
 * leaves the server. The web layer holds it in a grant and calls these when the grant is
 * saved, refused, canceled, or expires.
 */
interface SignInSessionKeys
{
    /**
     * Creates the key the connection stores, with the signed-in session.
     *
     * @return Result<string>
     */
    public function createKey(SignInRequest $request, #[\SensitiveParameter] string $session): Result;

    /**
     * Deletes a key {@see createKey()} made, when the save that asked for it was refused, or
     * when a later sign-in's key took its place on the connection.
     *
     * @return Result<bool>
     */
    public function deleteKey(SignInRequest $request, #[\SensitiveParameter] string $session, #[\SensitiveParameter] string $key): Result;

    /** Ends the signed-in session, which the service otherwise lists as a device. */
    public function signOut(SignInRequest $request, #[\SensitiveParameter] string $session): void;
}
