<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\Config\Config;
use App\Core\Utils\Json;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\ClaimGate;

/**
 * Decides whether a request carries the provider's own address, before the kernel asks any guard.
 *
 * It accepts a GET or a POST whose secret part is the key's while the switch is on and the install
 * is claimed. A GET or a POST to an address that was replaced gets the 404 the provider gives a path
 * it does not have, because Plex keeps asking the old address until it is given the new one, and
 * each of its requests would otherwise meet the sign-in check or the CSRF check and write a warning
 * line. Any other request under the path is accepted by nothing, so it is answered as a path that
 * does not exist is. It costs a prefix check for every other path, and one small file here.
 */
final class PlexProviderGate
{
    /** The switch. It is in config.json and travels with no settings file and no restore. */
    public const string SETTING = 'plex_provider.enabled';

    /**
     * Tabularr's own address as Plex reaches it, which the provider's address starts with. It is in
     * config.json beside the switch, and empty means the address the Metadata page was opened at.
     */
    public const string HOST_SETTING = 'plex_provider.host';

    public function __construct(
        private readonly Config $config,
        private readonly PlexProviderKeyFile $keyFile,
        private readonly ClaimGate $claimGate,
        private readonly PlexProviderActivity $activity,
        private readonly PlexProviderCallers $callers,
    ) {}

    public function isOn(): bool
    {
        return $this->config->fileSettingBool(self::SETTING);
    }

    /** The saved address Plex reaches Tabularr at, without a slash at its end, or '' when none is saved. */
    public function host(): string
    {
        return rtrim(trim($this->config->fileSettingString(self::HOST_SETTING)), '/');
    }

    /**
     * Notes on Last Asked that the server asking `$request` still asks an address that was replaced,
     * which the kernel calls as it sends the 404 {@see admit()} gave.
     */
    public function noteFormerAddress(Request $request): void
    {
        $asker = PlexProviderAsker::of($request);
        $this->activity->noteFormerAddress($asker, $this->callers->ofThisRequest($asker->machineId));
    }

    /**
     * Accepts the request when its address is the provider's own, and gives the 404 for an address
     * that was replaced. The kernel sends that 404 only once the network gate, the host names, and
     * the size of the body let the request on, so it passes no guard it met before, and only then
     * calls {@see noteFormerAddress()}, so a request those guards refused changes nothing on Last Asked.
     */
    public function admit(Request $request): ?Response
    {
        $path = $request->secretPath();
        if ($path === null || !in_array($request->getMethod(), ['GET', 'POST'], true) || !$this->isOn() || $this->claimGate->isPending()) {
            return null;
        }
        $key = $this->keyFile->read();
        if ($key === null) {
            return null;
        }
        if ($path->holds($key->secret)) {
            $request->acceptSecretPath();

            return null;
        }
        if (!array_any($key->replaced, static fn(array $former): bool => $path->hasHash($former['hash']))) {
            return null;
        }

        return (new Response(Json::encodeValue(['error' => 'Not found.']) ?? '{}', 404, ['Content-Type' => 'application/json']))
            ->withHeader('Cache-Control', 'no-store');
    }
}
