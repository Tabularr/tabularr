<?php

declare(strict_types=1);

namespace App\Connections\Registry\SignIn;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;

/**
 * Ends on the service what a browser session kept of the connection dialog's sign-ins.
 *
 * A grant of a {@see SignInKeyAtSave} sign-in, or of a password sign-in, holds that sign-in's
 * session, which is signed out. A sign-in nobody finished may already be approved, and is
 * abandoned through its {@see SignInKeyAtSave}. A grant that holds a key ends by being dropped.
 *
 * A grant of a {@see SignInDevices} sign-in that still holds its device, because no save stored
 * it, removes that device from the account, as a Plex sign-in that was canceled or expired
 * removes the device named Tabularr it registered on plex.tv. A save takes the device out of the
 * grants it ends, because the stored connection records it. The grants one sign-in left share
 * its device, which is removed once. A sign-in of that kind that nobody finished is asked once
 * more, and when the person approved it in the meantime, the device its approval registered goes
 * too.
 *
 * Both lists sit in the PHP session, where the web layer keeps them and the session file sweep
 * reads what a browser that never came back left.
 */
final readonly class HeldSignIns
{
    /** The session variable that lists the sign-ins waiting for approval. */
    public const string SIGN_INS = 'connection_sign_ins';

    /** The session variable that lists what finished sign-ins left. */
    public const string GRANTS = 'connection_key_grants';

    public function __construct(
        private ConnectionSignInRegistry         $signIns,
        private ConnectionPasswordSignInRegistry $passwordSignIns,
        private ResultHandler                    $resultHandler,
        private LoggerInterface                  $logger,
    ) {}

    /**
     * The request a grant's held sign-in answers, or null for a grant that holds a key.
     *
     * @param array<array-key, mixed> $grant
     */
    public static function request(array $grant): ?SignInRequest
    {
        $held = $grant['held'] ?? null;
        if (!is_array($held) || $held === []) {
            return null;
        }

        return new SignInRequest(
            Cast::toString($grant['type'] ?? ''),
            Cast::toString($held['base_url'] ?? ''),
            Cast::toString($held['web_url'] ?? ''),
            '',
            Cast::toString($held['client_id'] ?? ''),
            Cast::toString($held['product'] ?? ''),
            Cast::toString($held['version'] ?? ''),
        );
    }

    /**
     * The sign-in that turns a grant's held session into a key: the password sign-in of its type
     * when a password signed in, else its type's {@see SignInKeyAtSave} sign-in.
     *
     * @param array<array-key, mixed> $grant
     */
    public function keysOf(array $grant): ?SignInSessionKeys
    {
        $type = Cast::toString($grant['type'] ?? '');
        $held = is_array($grant['held'] ?? null) ? $grant['held'] : [];
        if (Cast::toBool($held['password'] ?? false)) {
            return $this->passwordSignIns->forType($type);
        }
        $signIn = $this->signIns->forType($type);

        return $signIn instanceof SignInKeyAtSave ? $signIn : null;
    }

    /**
     * The sign-in that removes the device of an earlier sign-in with a grant's account session,
     * or null for a grant whose type has none.
     *
     * @param array<array-key, mixed> $grant
     */
    public function devicesOf(array $grant): ?SignInDevices
    {
        $signIn = $this->signIns->forType(Cast::toString($grant['type'] ?? ''));

        return $signIn instanceof SignInDevices ? $signIn : null;
    }

    /**
     * The request the account session of a grant answers, with the client identifier of the
     * device its sign-in signed in as, or null for a grant that holds no account session.
     *
     * @param array<array-key, mixed> $grant
     */
    public static function deviceRequest(array $grant): ?SignInRequest
    {
        $device = $grant['device'] ?? null;
        if (!is_array($device) || Cast::toString($device['session'] ?? '') === '' || Cast::toString($device['client_id'] ?? '') === '') {
            return null;
        }

        return new SignInRequest(
            Cast::toString($grant['type'] ?? ''),
            '',
            '',
            '',
            Cast::toString($device['client_id']),
            Cast::toString($device['product'] ?? ''),
            Cast::toString($device['version'] ?? ''),
        );
    }

    /**
     * Ends each entry that left `$list`, which is one of this class's two session variables.
     *
     * @param array<array-key, mixed> $entries
     */
    public function end(string $list, #[\SensitiveParameter] array $entries): void
    {
        $removed = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if ($list === self::GRANTS) {
                $this->signOut($entry);
                $this->removeDevice($entry, $removed);
            } else {
                $this->abandon($entry);
            }
        }
    }

    /**
     * Removes the device a grant's sign-in registered, once for all the grants of one sign-in.
     *
     * @param array<array-key, mixed> $grant
     * @param array<string, true> $removed the devices already asked about in this ending, by client identifier
     */
    private function removeDevice(#[\SensitiveParameter] array $grant, array &$removed): void
    {
        $request = self::deviceRequest($grant);
        $devices = $this->devicesOf($grant);
        if ($request === null || $devices === null || isset($removed[$request->clientId])) {
            return;
        }
        $removed[$request->clientId] = true;
        $device = is_array($grant['device'] ?? null) ? $grant['device'] : [];
        $this->reportRemoval($devices, $request->type, $devices->removeDevice($request, Cast::toString($device['session'] ?? ''), $request->clientId));
    }

    /**
     * Logs what came of removing the device of a sign-in no connection saved: an Info line when
     * it went, and a Warning with where to remove it by hand when the account kept it.
     *
     * @param Result<bool> $removed
     */
    private function reportRemoval(SignInDevices $devices, string $type, Result $removed): void
    {
        $label = ConnectionTypeCatalog::label($type);
        if ($removed->isSuccess()) {
            if ($removed->getValue() === true) {
                $this->logger->info('The device named Tabularr that a ' . LogText::name($label) . ' sign-in registered is removed from the ' . LogText::name($label) . ' account, because no connection saved that sign-in.', LogCategory::forClass(self::class));
            }

            return;
        }
        Result::dependencyFailure(
            'A device named Tabularr that a ' . LogText::name($label) . ' sign-in registered is still listed in the ' . LogText::name($label) . ' account, because no connection saved that sign-in and the account did not remove the device. To remove it yourself, ' . $devices->removalSteps(saved: false) . '.',
            LogLevel::Warning,
        )->withCause($removed)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
    }

    /**
     * The entries of `$list` in `$session` whose time is up, by their id.
     *
     * @param array<array-key, mixed> $session
     * @return array<array-key, mixed>
     */
    public static function expired(#[\SensitiveParameter] array $session, string $list, int $now): array
    {
        return array_filter(
            self::entries($session, $list),
            static fn(mixed $entry): bool => !is_array($entry) || Cast::toInt($entry['expires'] ?? 0) <= $now,
        );
    }

    /**
     * Every entry of `$list` in `$session`, by its id.
     *
     * @param array<array-key, mixed> $session
     * @return array<array-key, mixed>
     */
    public static function entries(#[\SensitiveParameter] array $session, string $list): array
    {
        return is_array($session[$list] ?? null) ? $session[$list] : [];
    }

    /** @param array<array-key, mixed> $grant */
    private function signOut(#[\SensitiveParameter] array $grant): void
    {
        $request = self::request($grant);
        if ($request !== null) {
            $this->keysOf($grant)?->signOut($request, Cast::toString($grant['key'] ?? ''));
        }
    }

    /** @param array<array-key, mixed> $entry */
    private function abandon(#[\SensitiveParameter] array $entry): void
    {
        $type = Cast::toString($entry['type'] ?? '');
        $signIn = $this->signIns->forType($type);
        if (!$signIn instanceof SignInKeyAtSave && !$signIn instanceof SignInDevices) {
            return;
        }
        $state = [];
        foreach (is_array($entry['state'] ?? null) ? $entry['state'] : [] as $key => $value) {
            $state[(string) $key] = Cast::toString($value);
        }
        $request = new SignInRequest(
            $type,
            Cast::toString($entry['base_url'] ?? ''),
            Cast::toString($entry['web_url'] ?? ''),
            '',
            Cast::toString($entry['client_id'] ?? ''),
            AppVersion::NAME,
            AppVersion::VERSION,
        );
        if ($signIn instanceof SignInKeyAtSave) {
            $signIn->abandon($request, $state)->log($this->resultHandler, __METHOD__);

            return;
        }
        // A sign-in the person approved after the dialog stopped waiting holds an account session
        // now, and its device goes with it. One that is still waiting, or that expired, has
        // registered nothing, so its answer is no news and is logged for a developer only.
        $finished = $signIn->finish($request, $state);
        if ($finished->isFailure()) {
            $finished->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
        }
        $outcome = $finished->isSuccess() ? $finished->getValue() : null;
        if ($outcome instanceof SignInOutcome && !$outcome->pending && $outcome->accountSession !== '' && $request->clientId !== '') {
            $this->reportRemoval($signIn, $type, $signIn->removeDevice($request, $outcome->accountSession, $request->clientId));
        }
    }
}
