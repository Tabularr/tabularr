<?php

declare(strict_types=1);

namespace App\Connections\Plex\SignIn;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\SignIn\ConnectionSignIn;
use App\Connections\Registry\SignIn\SignInAddress;
use App\Connections\Registry\SignIn\SignInChallenge;
use App\Connections\Registry\SignIn\SignInDevices;
use App\Connections\Registry\SignIn\SignInOutcome;
use App\Connections\Registry\SignIn\SignInRequest;
use App\Connections\Registry\SignIn\SignInServer;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\IpRange;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * Signs in with a Plex account through plex.tv's PIN sign-in, then lists the account's servers.
 *
 * Start asks plex.tv for a PIN and opens Plex's sign-in page on it, which sends the browser
 * back to the app once the user signs in. Finish asks plex.tv for the PIN's token and reads
 * the account's servers with it. Each server's own token is what its connection stores. Only
 * plex.tv is asked, and its certificate is always verified.
 *
 * Each sign-in names Tabularr to plex.tv with a client identifier of its own, so plex.tv lists
 * it as one more device named Tabularr under Authorized Devices. The finish answers the
 * account's token as the outcome's session, which the save uses to remove the device of the
 * sign-in the connection held before, through {@see removeDevice()}, and which removes the
 * sign-in's own device when the dialog is canceled or the sign-in expires before a save.
 *
 * plex.tv publishes no API for its devices. Plex Web lists them at `/devices.xml` and removes
 * one with a DELETE of `/devices/{id}.xml`, which is what this does. The list is read as JSON
 * when plex.tv answers JSON, and otherwise from the `Device` elements of its XML, because the
 * packaged PHP has no XML parser. Only the attributes of one `Device` start tag are read
 * together, each value between its own quotation marks, so a device's id is never read from
 * another device or from a device's name. A list that holds a comment, a character data
 * section, or a declaration is not read at all, and no entity is read from outside the answer,
 * because only the five entities of XML and character numbers are decoded.
 */
final readonly class PlexPinSignIn implements ConnectionSignIn, SignInDevices
{
    private const string PINS_URL = 'https://plex.tv/api/v2/pins';

    private const string AUTH_URL = 'https://app.plex.tv/auth#?';

    private const string RESOURCES_URL = 'https://clients.plex.tv/api/v2/resources?includeHttps=1&includeRelay=0&includeIPv6=0';

    private const string DEVICES_URL = 'https://plex.tv/devices.xml';

    private const string DEVICE_URL = 'https://plex.tv/devices/%d.xml';

    private const string LABEL = 'plex.tv';

    /**
     * One `Device` start tag of the device list, with its attributes as the first group. A
     * value in quotation marks is passed whole, so a `>` inside one does not end the tag.
     */
    private const string DEVICE_TAG = '/<Device(?=[\s>\/])((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>/';

    /** One attribute at the place the read stands, with its value in either kind of quotation marks. */
    private const string ATTRIBUTE = '/\G\s++([A-Za-z_][A-Za-z0-9_.:-]*+)\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\')/';

    public function __construct(private ConnectionHttp $http) {}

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
        return 'plex.tv';
    }

    public function needsAddress(): bool
    {
        return false;
    }

    public function start(SignInRequest $request): Result
    {
        $sent = $this->http->interactiveSend('POST', self::PINS_URL . '?strong=true', $this->headers($request), '', self::LABEL);
        if ($sent->isFailure()) {
            return $sent;
        }
        $response = $sent->getValue();
        $pin = ConnectionHttp::decode($response['body']);
        $id = Cast::toInt($pin['id'] ?? 0);
        $code = Cast::toString($pin['code'] ?? '');
        if (!$response['ok'] || $id < 1 || preg_match('/\A[A-Za-z0-9]{4,64}\z/', $code) !== 1) {
            return self::failure(sprintf('plex.tv did not start a sign-in and answered HTTP %d.', $response['status']));
        }

        // A sign-in with no page to come back to, such as one from the desktop window whose page
        // opens in the person's web browser, sends no forward address, so plex.tv keeps its own
        // page open after the approval.
        $approveUrl = self::AUTH_URL . http_build_query([
            'clientID'   => $request->clientId,
            'code'       => $code,
            'context'    => ['device' => ['product' => $request->product]],
            ...($request->returnUrl === '' ? [] : ['forwardUrl' => $request->returnUrl]),
        ], '', '&', PHP_QUERY_RFC3986);

        return Result::successWithObject(
            new SignInChallenge('', $approveUrl, ['pin' => (string) $id], max(60, Cast::toInt($pin['expiresIn'] ?? 0))),
            '',
            LogLevel::Debug,
        );
    }

    public function finish(SignInRequest $request, #[\SensitiveParameter] array $state): Result
    {
        $pinId = $state['pin'] ?? '';
        if (preg_match('/\A[0-9]{1,20}\z/', $pinId) !== 1) {
            return self::failure('This Plex sign-in has no PIN. Start it again.');
        }

        $sent = $this->http->interactiveSend('GET', self::PINS_URL . '/' . $pinId, $this->headers($request), null, self::LABEL);
        if ($sent->isFailure()) {
            return $sent;
        }
        $response = $sent->getValue();
        if ($response['status'] === 404) {
            return self::failure('The Plex sign-in expired. Sign in with Plex again.');
        }
        if (!$response['ok']) {
            return self::failure(sprintf('plex.tv did not answer the sign-in and answered HTTP %d.', $response['status']));
        }

        $accountToken = Cast::toString(ConnectionHttp::decode($response['body'])['authToken'] ?? '');
        if ($accountToken === '') {
            return Result::successWithObject(
                SignInOutcome::pending('Plex has not confirmed the sign-in yet. Finish signing in on the Plex page, then select Continue.'),
                '',
                LogLevel::Debug,
            );
        }

        return $this->servers($request, $accountToken);
    }

    /**
     * The servers the account owns or has been shared, each with the addresses plex.tv knows.
     *
     * @return Result<SignInOutcome>
     */
    private function servers(SignInRequest $request, #[\SensitiveParameter] string $accountToken): Result
    {
        $sent = $this->http->interactiveSend('GET', self::RESOURCES_URL, [...$this->headers($request), 'X-Plex-Token: ' . $accountToken], null, self::LABEL);
        if ($sent->isFailure()) {
            return $sent;
        }
        $response = $sent->getValue();
        if (!$response['ok']) {
            return self::failure(sprintf('plex.tv did not list the account\'s servers and answered HTTP %d.', $response['status']));
        }

        $servers = [];
        foreach (ConnectionHttp::decode($response['body']) as $resource) {
            if (!is_array($resource) || !in_array('server', explode(',', Cast::toString($resource['provides'] ?? '')), true)) {
                continue;
            }
            // A server plex.tv lists without a token of its own is left out. The account token
            // opens the whole Plex account, so it never goes to a server as its key.
            $token = Cast::toString($resource['accessToken'] ?? '');
            $owned = Cast::toBool($resource['owned'] ?? false);
            $addresses = self::addresses($resource['connections'] ?? [], Cast::toBool($resource['httpsRequired'] ?? false), $owned);
            if ($addresses === [] || $token === '') {
                continue;
            }
            $servers[] = new SignInServer(
                ConnectionHttp::reportedName($resource['name'] ?? '') ?: 'Plex Media Server',
                $owned,
                $addresses,
                $token,
                self::clientIdentifier($resource['clientIdentifier'] ?? ''),
            );
        }

        return Result::successWithObject(SignInOutcome::finished($servers, $accountToken), '', LogLevel::Debug);
    }

    public function removeDevice(SignInRequest $request, #[\SensitiveParameter] string $accountSession, string $clientId): Result
    {
        $headers = [...$this->headers($request), 'X-Plex-Token: ' . $accountSession];
        $sent = $this->http->interactiveSend('GET', self::DEVICES_URL, $headers, null, self::LABEL);
        if ($sent->isFailure()) {
            return $sent;
        }
        $response = $sent->getValue();
        if (!$response['ok']) {
            return self::failure(sprintf("plex.tv did not list the account's devices and answered HTTP %d.", $response['status']));
        }
        $devices = self::devices($response['body']);
        if ($devices === null) {
            return self::failure("plex.tv answered the list of the account's devices with something Tabularr cannot read.");
        }
        $id = null;
        foreach ($devices as $device) {
            if ($clientId !== '' && hash_equals($device['client_id'], $clientId)) {
                $id = $device['id'];
                break;
            }
        }
        if ($id === null) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }

        $deleted = $this->http->interactiveSend('DELETE', sprintf(self::DEVICE_URL, $id), $headers, null, self::LABEL);
        if ($deleted->isFailure()) {
            return $deleted;
        }
        if (!$deleted->getValue()['ok']) {
            return self::failure(sprintf('plex.tv did not remove the device and answered HTTP %d.', $deleted->getValue()['status']));
        }

        return Result::successWithBool(true, '', LogLevel::Debug);
    }

    public function removalSteps(bool $saved = true): string
    {
        return 'open Plex Web at app.plex.tv, select Settings, then Authorized Devices under your account, and remove '
            . ($saved
                ? 'the older device named Tabularr, because the newest one is the device this connection uses now'
                : 'the device named Tabularr whose last sign-in has the time of this message');
    }

    /**
     * The devices of a plex.tv device list, each with its id and client identifier, or null for
     * an answer that is neither its JSON nor its XML. A device without both is left out, because
     * it cannot be removed by its id.
     *
     * @return list<array{id: int, client_id: string}>|null
     */
    private static function devices(string $body): ?array
    {
        $body = trim($body);
        $found = [];
        if (str_starts_with($body, '{') || str_starts_with($body, '[')) {
            $decoded = Json::decodeValue($body, $jsonError);
            if (!is_array($decoded)) {
                return null;
            }
            $list = is_array($decoded['MediaContainer'] ?? null) ? ($decoded['MediaContainer']['Device'] ?? []) : $decoded;
            $list = is_array($list) && !array_is_list($list) ? [$list] : $list;
            foreach (is_array($list) ? $list : [] as $device) {
                if (is_array($device)) {
                    $found[] = [Cast::toString($device['id'] ?? ''), Cast::toString($device['clientIdentifier'] ?? '')];
                }
            }
        } elseif (preg_match('/<MediaContainer[\s>\/]/', $body) === 1) {
            // A comment, a character data section, and a declaration can hold text that looks
            // like a device, and plex.tv's list has none of them, so a list with one is not read.
            if (str_contains($body, '<!')) {
                return null;
            }
            if (preg_match_all(self::DEVICE_TAG, $body, $tags) === false) {
                return null;
            }
            foreach ($tags[1] as $attributes) {
                $values = self::attributes($attributes);
                if ($values !== null) {
                    $found[] = [$values['id'] ?? '', $values['clientIdentifier'] ?? ''];
                }
            }
        } else {
            return null;
        }

        $devices = [];
        foreach ($found as [$id, $clientId]) {
            if (preg_match('/\A[1-9][0-9]{0,18}\z/', $id) === 1 && $clientId !== '') {
                $devices[] = ['id' => (int) $id, 'client_id' => $clientId];
            }
        }

        return $devices;
    }

    /**
     * The attributes of one start tag by name, or null for a tag that holds anything else than
     * attributes, which is left out rather than read in part.
     *
     * Each attribute is read where the one before it ended, and a value is everything between
     * its own quotation marks, so text inside a value is never read as another attribute.
     *
     * @return array<string, string>|null
     */
    private static function attributes(string $text): ?array
    {
        $values = [];
        $offset = 0;
        while (preg_match(self::ATTRIBUTE, $text, $pair, 0, $offset) === 1) {
            $values[$pair[1]] ??= html_entity_decode(($pair[2] ?? '') !== '' ? $pair[2] : ($pair[3] ?? ''), ENT_QUOTES | ENT_XML1, 'UTF-8');
            $offset += strlen($pair[0]);
        }

        return preg_match('/\G\s*+\/?+\z/', $text, $rest, 0, $offset) === 1 ? $values : null;
    }

    /**
     * A server's addresses, on the local network first and secure first within each.
     *
     * A secure address is the server's `plex.direct` name, whose certificate Plex issues. A
     * local one of a server the account owns is offered once more by its plain address over
     * http, unless the server requires a secure connection. Relays and IPv6 addresses are
     * left out, and a Docker bridge address comes after the server's other local ones.
     *
     * A shared server's local addresses are on the sharing account's network, where the same
     * private address may be another machine on this one. Only the certificate of a
     * `plex.direct` name proves the server there, so those addresses are secure only.
     *
     * @return list<SignInAddress>
     */
    private static function addresses(mixed $connections, bool $httpsRequired, bool $owned): array
    {
        $found = [];
        foreach (is_array($connections) ? $connections : [] as $connection) {
            if (!is_array($connection) || Cast::toBool($connection['relay'] ?? false) || Cast::toBool($connection['IPv6'] ?? false)) {
                continue;
            }
            $port = Cast::toInt($connection['port'] ?? 0);
            $local = Cast::toBool($connection['local'] ?? false);
            $secure = strtolower(Cast::toString($connection['protocol'] ?? '')) === 'https';
            $host = $secure ? Cast::toString(parse_url(Cast::toString($connection['uri'] ?? ''), PHP_URL_HOST) ?? '') : Cast::toString($connection['address'] ?? '');
            if ($port < 1 || $port > 65535 || (!$secure && $local && !$owned)) {
                continue;
            }
            $found[] = new SignInAddress(strtolower($host), $port, $secure, $local);
            if ($secure && $local && $owned && !$httpsRequired) {
                $found[] = new SignInAddress(Cast::toString($connection['address'] ?? ''), $port, false, true);
            }
        }

        $unique = [];
        foreach ($found as $address) {
            if (self::isHost($address->address)) {
                $unique[$address->address . ':' . $address->port . ($address->ssl ? 's' : '')] ??= $address;
            }
        }
        $addresses = array_values($unique);
        usort($addresses, static fn(SignInAddress $a, SignInAddress $b): int => self::rank($b) <=> self::rank($a));

        return $addresses;
    }

    /**
     * How early an address is offered: local before remote, then outside `172.16.0.0/12`, where
     * Docker puts its bridges, then secure before plain.
     *
     * @return array{bool, bool, bool}
     */
    private static function rank(SignInAddress $address): array
    {
        $ip = preg_match('/\A(\d+)-(\d+)-(\d+)-(\d+)\./', $address->address, $parts) === 1
            ? $parts[1] . '.' . $parts[2] . '.' . $parts[3] . '.' . $parts[4]
            : $address->address;
        $bridge = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && IpRange::matchesAny($ip, ['172.16.0.0/12']);

        return [$address->local, !$bridge, $address->ssl];
    }

    /** The server's machine identifier as plex.tv lists it, or '' when it is not one. */
    private static function clientIdentifier(mixed $value): string
    {
        $id = Cast::toString($value);

        return preg_match('/\A[A-Za-z0-9-]{8,64}\z/', $id) === 1 ? $id : '';
    }

    /** Whether plex.tv gave a host name or an IPv4 address the dialog can put in Address. */
    private static function isHost(string $host): bool
    {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            || preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/', $host) === 1;
    }

    /** @return list<string> the headers plex.tv reads to name the app on the account's devices */
    private function headers(SignInRequest $request): array
    {
        return [
            'Accept: application/json',
            'X-Plex-Product: ' . $request->product,
            'X-Plex-Version: ' . $request->version,
            'X-Plex-Client-Identifier: ' . $request->clientId,
            'X-Plex-Device-Name: ' . $request->product,
        ];
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::dependencyFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
