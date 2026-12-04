<?php

declare(strict_types=1);

namespace App\Connections\Registry\SignIn;

use App\Core\Models\Result;

/**
 * A sign-in on an account site that registers Tabularr as a device of the account, as plex.tv
 * lists each sign-in under Authorized Devices, and that can remove an earlier such device.
 *
 * Its finish answers the account's session in {@see SignInOutcome::$accountSession}, which the
 * grant keeps until the save, so a save that stores a new sign-in's key can remove the device of
 * the sign-in the connection held before, and a grant that leaves without a save removes its own
 * device, through {@see HeldSignIns}. Nothing reveals that session, and it leaves the browser
 * session with the grant.
 */
interface SignInDevices extends ConnectionSignIn
{
    /**
     * Removes the device `$clientId` names from the account `$accountSession` belongs to.
     *
     * @return Result<bool> true when the account listed the device and removed it, and false
     *         when the account lists no device of that name, which another account's sign-in or
     *         a removal by hand leaves
     */
    public function removeDevice(SignInRequest $request, #[\SensitiveParameter] string $accountSession, string $clientId): Result;

    /**
     * Where a person removes a device by hand, as the end of a sentence that starts with "To
     * remove it yourself, ".
     *
     * @param bool $saved whether the device is the earlier one of a connection a new sign-in
     *        replaced, rather than the device of a sign-in no connection saved
     */
    public function removalSteps(bool $saved = true): string;
}
