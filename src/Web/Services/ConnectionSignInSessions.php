<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Connections\Registry\ConnectionTarget;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\SignIn\HeldSignIns;
use App\Connections\Registry\SignIn\SignInKeyAtSave;
use App\Connections\Registry\SignIn\SignInRequest;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;

/**
 * Holds a connection dialog's sign-ins and the keys they granted, in the browser's session.
 *
 * A sign-in waiting for approval keeps what finishing it needs. A finished one leaves a grant:
 * the key, the connection type it is for and the addresses it may be sent to. The dialog holds
 * only the grant's id, so a key a sign-in found reaches the page only when Reveal asks for it,
 * as a stored key does. Both expire, and a session holds at most a few of each.
 *
 * A grant of a {@see SignInKeyAtSave} sign-in, or of a password sign-in, holds that sign-in's
 * session in place of a key. The save creates the key from it, and nothing reveals the session.
 * Every way a grant or a waiting sign-in leaves ends it on the service through
 * {@see HeldSignIns}: a save, a cancel, expiry, eviction, a sign-out, and a browser session that
 * ended. {@see \App\Tasks\Housekeeping\SessionFileSweeper} ends those of a browser that never
 * came back. What a request finds expired leaves the session at once and ends after the
 * response, because a server that does not answer takes seconds to give up on.
 *
 * A grant of a {@see \App\Connections\Registry\SignIn\SignInDevices} sign-in also holds the
 * account's session and the client identifier its sign-in named itself by, so the save that
 * stores its key can record the device and remove the device of the sign-in the connection held
 * before. Nothing reveals that session, and it leaves with the grant.
 *
 * The grants one sign-in leaves, one per server it reaches, share that sign-in's id. A save
 * or a cancel drops them together, so the keys of the servers the user did not pick go too,
 * and they count as one entry toward the few a session holds.
 */
final class ConnectionSignInSessions
{
    /** How long a granted key waits for the dialog to save it, in seconds. */
    public const int GRANT_LIFETIME_SECONDS = 3600;

    private const string SIGN_INS = HeldSignIns::SIGN_INS;

    private const string GRANTS = HeldSignIns::GRANTS;

    private const int MOST_KEPT = 8;

    public function __construct(
        private readonly HeldSignIns $held,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Keeps a started sign-in and returns its id.
     *
     * @param array<string, string> $state
     */
    public function open(string $type, string $baseUrl, string $webUrl, string $clientId, #[\SensitiveParameter] array $state, int $expiresAt): string
    {
        $id = bin2hex(random_bytes(16));
        $this->put(self::SIGN_INS, $id, [
            'type'      => $type,
            'base_url'  => $baseUrl,
            'web_url'   => $webUrl,
            'client_id' => $clientId,
            'state'     => $state,
            'expires'   => $expiresAt,
        ]);

        return $id;
    }

    /**
     * The sign-in `$id` names while it has not expired, or null.
     *
     * @return array{type: string, base_url: string, web_url: string, client_id: string, state: array<string, string>}|null
     */
    public function signIn(string $id, int $now): ?array
    {
        $entry = $this->live(self::SIGN_INS, $id, $now);
        if ($entry === null) {
            return null;
        }
        $state = [];
        foreach (is_array($entry['state'] ?? null) ? $entry['state'] : [] as $key => $value) {
            $state[(string) $key] = Cast::toString($value);
        }

        return [
            'type'      => Cast::toString($entry['type'] ?? ''),
            'base_url'  => Cast::toString($entry['base_url'] ?? ''),
            'web_url'   => Cast::toString($entry['web_url'] ?? ''),
            'client_id' => Cast::toString($entry['client_id'] ?? ''),
            'state'     => $state,
        ];
    }

    /** Drops a sign-in that finished, whose session a grant now holds. */
    public function close(string $id): void
    {
        $this->take(self::SIGN_INS, [$id => true]);
    }

    /**
     * Drops a sign-in nobody will finish and ends it on the service, with every grant it left.
     *
     * A cancel names the sign-in it waited on, and a Continue still on its way to the service at
     * that moment has turned it into grants the dialog never heard of.
     */
    public function forgetSignIn(string $id): void
    {
        if ($id === '') {
            return;
        }
        $this->held->end(self::SIGN_INS, $this->take(self::SIGN_INS, [$id => true]));
        $this->held->end(self::GRANTS, $this->take(self::GRANTS, self::grantsOf($this->entries(self::GRANTS), $id)));
    }

    /** Drops every sign-in and grant and ends each on the service, when the browser signs out. */
    public function releaseAll(): void
    {
        $end = $this->dropAll();
        if ($end !== null) {
            $end();
        }
    }

    /**
     * Drops every sign-in and grant, when the browser's session ended, and answers the work that
     * ends each on the service, or null when there is none.
     *
     * @return (\Closure(): void)|null
     */
    public function dropAll(): ?\Closure
    {
        $dropped = [];
        foreach ([self::SIGN_INS, self::GRANTS] as $kind) {
            $dropped[$kind] = $this->entries($kind);
            unset($_SESSION[$kind]);
        }

        return $this->ending($dropped);
    }

    /**
     * Keeps a key a sign-in found and returns the grant's id.
     *
     * @param list<string> $targets the {@see ConnectionTarget} strings the key may be sent to
     * @param string $signIn the id of the sign-in that found the key, which its sibling grants share
     * @param SignInRequest|null $heldFor the request of a sign-in that creates its key at save, whose session `$key` is
     * @param bool $byPassword whether `$heldFor` is a {@see \App\Connections\Registry\SignIn\ConnectionPasswordSignIn}'s
     * @param SignInRequest|null $deviceOf the request of a sign-in that registered Tabularr as a device of an account
     * @param string $deviceSession that account's session, which only removes an earlier device
     */
    public function grant(
        string $type,
        array $targets,
        #[\SensitiveParameter]
        string $key,
        int $now,
        string $signIn = '',
        ?SignInRequest $heldFor = null,
        bool $byPassword = false,
        ?SignInRequest $deviceOf = null,
        #[\SensitiveParameter]
        string $deviceSession = '',
    ): string {
        $id = bin2hex(random_bytes(16));
        $this->put(self::GRANTS, $id, [
            'type'    => $type,
            'targets' => $targets,
            'key'     => $key,
            'sign_in' => $signIn,
            'held'    => $heldFor === null ? [] : [
                'base_url'  => $heldFor->baseUrl,
                'web_url'   => $heldFor->webUrl,
                'client_id' => $heldFor->clientId,
                'product'   => $heldFor->product,
                'version'   => $heldFor->version,
                'password'  => $byPassword,
            ],
            'device'  => $deviceOf === null || $deviceSession === '' ? [] : [
                'client_id' => $deviceOf->clientId,
                'product'   => $deviceOf->product,
                'version'   => $deviceOf->version,
                'session'   => $deviceSession,
            ],
            'expires' => $now + self::GRANT_LIFETIME_SECONDS,
        ]);

        return $id;
    }

    /**
     * The key grant `$id` holds, when it is for `$type` and `$target` is one of its addresses.
     *
     * A grant for another address is withheld, as a stored key is, so a form that changed its
     * address cannot carry the key to a server of its own choosing. A grant that holds a
     * sign-in has no key yet, so it answers null too.
     */
    public function grantedKey(string $id, string $type, string $target, int $now): ?string
    {
        $entry = $this->matching($id, $type, $target, $now);
        if ($entry === null || HeldSignIns::request($entry) !== null) {
            return null;
        }
        $key = Cast::toString($entry['key'] ?? '');

        return $key === '' ? null : $key;
    }

    /**
     * What a Test sends for grant `$id`: its key, or the session of the sign-in it holds, which
     * the service accepts as a key until it signs out.
     */
    public function testKey(string $id, string $type, string $target, int $now): ?string
    {
        $entry = $this->matching($id, $type, $target, $now);
        $key = $entry === null ? '' : Cast::toString($entry['key'] ?? '');

        return $key === '' ? null : $key;
    }

    /** Whether grant `$id` holds a sign-in whose key the save creates, for `$type` at `$target`. */
    public function holdsSignIn(string $id, string $type, string $target, int $now): bool
    {
        $entry = $this->matching($id, $type, $target, $now);

        return $entry !== null && HeldSignIns::request($entry) !== null;
    }

    /**
     * Creates the key of grant `$id`'s sign-in, for the save about to store it. The sign-in stays
     * held, so a refused save can delete the key again and a retry can create another.
     *
     * @return Result<string>
     */
    public function createKey(string $id, string $type, string $target, int $now): Result
    {
        $entry = $this->matching($id, $type, $target, $now);
        $request = $entry === null ? null : HeldSignIns::request($entry);
        $signIn = $entry === null ? null : $this->held->keysOf($entry);
        if ($entry === null || $request === null || $signIn === null) {
            return Result::invalidArgumentFailure('The sign-in has expired or belongs to another address. Sign in again, or enter an API key.', LogLevel::Notice);
        }

        return $signIn->createKey($request, Cast::toString($entry['key'] ?? ''));
    }

    /** Deletes a key {@see createKey()} made for grant `$id`, when the save that asked for it was refused. */
    public function deleteKey(string $id, #[\SensitiveParameter] string $key): void
    {
        $entry = $this->entries(self::GRANTS)[$id] ?? null;
        $request = is_array($entry) ? HeldSignIns::request($entry) : null;
        $signIn = is_array($entry) ? $this->held->keysOf($entry) : null;
        if (!is_array($entry) || $request === null || $signIn === null) {
            return;
        }
        $deleted = $signIn->deleteKey($request, Cast::toString($entry['key'] ?? ''), $key);
        if ($deleted->isFailure()) {
            $label = ConnectionTypeCatalog::label($request->type);
            $steps = ConnectionTypeCatalog::apiKeyLocations()[$request->type]['steps'] ?? 'API Keys';
            Result::dependencyFailure(
                'The key that Tabularr created for a save that was refused is still in ' . LogText::name($label) . "'s list of API keys. Delete the newest key named Tabularr under " . $steps . ' in ' . LogText::name($label) . '.',
                LogLevel::Warning,
            )->withCause($deleted)->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Deletes `$key`, which the connection held before this save, with the session grant `$id`
     * holds, once the save stored the key that session created. The session belongs to the
     * administrator who just signed in, so it may delete any key on the server. The server's
     * answer is returned unlogged, because the caller tells the person what to do when the
     * server kept the key.
     *
     * @return Result<bool>
     */
    public function deleteEarlierKey(string $id, #[\SensitiveParameter] string $key): Result
    {
        $entry = $this->entries(self::GRANTS)[$id] ?? null;
        $request = is_array($entry) ? HeldSignIns::request($entry) : null;
        $signIn = is_array($entry) ? $this->held->keysOf($entry) : null;
        if (!is_array($entry) || $request === null || $signIn === null) {
            return Result::invalidArgumentFailure('The sign-in that could delete the earlier key has ended.');
        }

        return $signIn->deleteKey($request, Cast::toString($entry['key'] ?? ''), $key);
    }

    /**
     * The client identifier of the device whose sign-in granted `$id`'s key, when the grant is for
     * `$type` at `$target`, or '' for a grant of a sign-in that registers no device.
     */
    public function grantedDevice(string $id, string $type, string $target, int $now): string
    {
        $entry = $this->matching($id, $type, $target, $now);
        $request = $entry === null ? null : HeldSignIns::deviceRequest($entry);

        return $request === null ? '' : $request->clientId;
    }

    /**
     * Removes the device `$clientId` names, which the connection's earlier sign-in created, with
     * the account session grant `$id` holds, once the save stored the key of that grant. The
     * answer is returned unlogged, because the caller tells the person what to do when the
     * device stays.
     *
     * @return Result<bool> true when it was removed, false when the account lists no such device
     */
    public function removeEarlierDevice(string $id, string $clientId): Result
    {
        $entry = $this->entries(self::GRANTS)[$id] ?? null;
        $request = is_array($entry) ? HeldSignIns::deviceRequest($entry) : null;
        $devices = is_array($entry) ? $this->held->devicesOf($entry) : null;
        if (!is_array($entry) || $request === null || $devices === null) {
            return Result::invalidArgumentFailure('The sign-in that could remove the earlier device has ended.');
        }
        $device = is_array($entry['device'] ?? null) ? $entry['device'] : [];

        return $devices->removeDevice($request, Cast::toString($device['session'] ?? ''), $clientId);
    }

    /**
     * Where a person removes a device of `$type`'s sign-in by hand, as the end of a sentence
     * that starts with "To remove it yourself, ".
     */
    public function deviceRemovalSteps(string $type): string
    {
        $devices = $this->held->devicesOf(['type' => $type]);

        return $devices === null ? '' : $devices->removalSteps();
    }

    /**
     * Drops a grant and every grant its sign-in left beside it, once a save stored its key or the
     * dialog was canceled. A save keeps the device the sign-in registered on an account site,
     * because the connection it stored records that device, and a cancel removes it.
     */
    public function forgetGrant(string $id, bool $saved = false): void
    {
        $grants = $this->entries(self::GRANTS);
        $entry = $grants[$id] ?? null;
        $signIn = is_array($entry) ? Cast::toString($entry['sign_in'] ?? '') : '';
        $dropped = $this->take(self::GRANTS, [$id => true] + self::grantsOf($grants, $signIn));
        if ($saved) {
            $dropped = array_map(static fn(mixed $grant): mixed => is_array($grant) ? ['device' => []] + $grant : $grant, $dropped);
        }
        $this->held->end(self::GRANTS, $dropped);
    }

    /**
     * Drops every sign-in and grant that has expired, which each request asks before it is
     * handled, and answers the work that ends them on their services, or null when none has.
     *
     * @return (\Closure(): void)|null
     */
    public function prune(int $now): ?\Closure
    {
        $dropped = [];
        foreach ([self::SIGN_INS, self::GRANTS] as $kind) {
            $dropped[$kind] = $this->take($kind, HeldSignIns::expired($_SESSION ?? [], $kind, $now));
        }

        return $this->ending($dropped);
    }

    /**
     * The work that ends what left the session, each list under its kind, or null for none.
     *
     * @param array<string, array<array-key, mixed>> $dropped
     * @return (\Closure(): void)|null
     */
    private function ending(#[\SensitiveParameter] array $dropped): ?\Closure
    {
        $dropped = array_filter($dropped);
        if ($dropped === []) {
            return null;
        }

        return function () use ($dropped): void {
            foreach ($dropped as $kind => $entries) {
                $this->held->end($kind, $entries);
            }
        };
    }

    /**
     * Grant `$id` when it has not expired, is for `$type` and lists `$target`.
     *
     * @return array<array-key, mixed>|null
     */
    private function matching(string $id, string $type, string $target, int $now): ?array
    {
        $entry = $this->live(self::GRANTS, $id, $now);
        if ($entry === null || Cast::toString($entry['type'] ?? '') !== $type) {
            return null;
        }
        $targets = is_array($entry['targets'] ?? null) ? $entry['targets'] : [];

        return in_array($target, $targets, true) ? $entry : null;
    }

    /**
     * The grants of sign-in `$signIn` among `$grants`, none when it names none.
     *
     * @param array<array-key, mixed> $grants
     * @return array<array-key, mixed>
     */
    private static function grantsOf(array $grants, string $signIn): array
    {
        return array_filter(
            $grants,
            static fn(mixed $grant): bool => $signIn !== '' && is_array($grant) && Cast::toString($grant['sign_in'] ?? '') === $signIn,
        );
    }

    /**
     * Removes the entries of a kind that `$ids` keys name, and answers them.
     *
     * @param array<array-key, mixed> $ids
     * @return array<array-key, mixed>
     */
    private function take(string $kind, array $ids): array
    {
        $entries = $this->entries($kind);
        $taken = array_intersect_key($entries, $ids);
        if ($taken !== []) {
            $_SESSION[$kind] = array_diff_key($entries, $taken);
        }

        return $taken;
    }

    /**
     * An entry that has not expired. One that has stays for the next request's {@see prune()}.
     *
     * @return array<array-key, mixed>|null
     */
    private function live(string $kind, string $id, int $now): ?array
    {
        $entry = $this->entries($kind)[$id] ?? null;

        return is_array($entry) && Cast::toInt($entry['expires'] ?? 0) > $now ? $entry : null;
    }

    /**
     * Adds an entry, then keeps the newest few. The grants of one sign-in are one entry, so
     * eviction never splits a sign-in and never takes the grant the dialog is about to apply.
     *
     * @param array<string, mixed> $entry
     */
    private function put(string $kind, string $id, #[\SensitiveParameter] array $entry): void
    {
        $entries = $this->entries($kind);
        $entries[$id] = $entry;

        $order = [];
        foreach ($entries as $key => $each) {
            $group = self::groupOf((string) $key, $each);
            unset($order[$group]);
            $order[$group] = true;
        }
        $kept = array_slice($order, -self::MOST_KEPT, null, true);
        $evicted = [];
        foreach ($entries as $key => $each) {
            if (!isset($kept[self::groupOf((string) $key, $each)])) {
                $evicted[] = $each;
                unset($entries[$key]);
            }
        }
        $_SESSION[$kind] = $entries;
        $this->held->end($kind, $evicted);
    }

    /** The entry a grant counts toward: its sign-in, or itself when no sign-in left it. */
    private static function groupOf(string $id, mixed $entry): string
    {
        $signIn = is_array($entry) ? Cast::toString($entry['sign_in'] ?? '') : '';

        return $signIn !== '' ? 'sign-in:' . $signIn : 'entry:' . $id;
    }

    /** @return array<array-key, mixed> */
    private function entries(string $kind): array
    {
        return HeldSignIns::entries($_SESSION ?? [], $kind);
    }
}
