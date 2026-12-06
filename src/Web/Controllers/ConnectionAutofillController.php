<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTarget;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\Detection\ConnectionDetection;
use App\Connections\Registry\Detection\DetectedService;
use App\Connections\Registry\SignIn\ConnectionPasswordSignInRegistry;
use App\Connections\Registry\SignIn\ConnectionSignInRegistry;
use App\Connections\Registry\SignIn\SignInAddress;
use App\Connections\Registry\SignIn\SignInDevices;
use App\Connections\Registry\SignIn\SignInKeyAtSave;
use App\Connections\Registry\SignIn\SignInRequest;
use App\Connections\Registry\SignIn\SignInServer;
use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Web\Http\CheckboxValue;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\AppHostNames;
use App\Web\Services\ConnectionSignInSessions;
use App\Web\Services\WebUrlValidator;
use App\Web\Templating\ViewRenderer;

/**
 * Fills the connection dialog's fields so the user types less: services found on a host, and
 * keys a sign-in gets on the user's approval or with an account's username and password.
 *
 * The connection dialog and Setup's found apps both sign in through here. A key a sign-in gets
 * stays in the session. The dialog receives a grant id, and the save,
 * the test and Reveal turn it back into the key only for the type and the address it was
 * granted for. `docs/SECURITY.md` "Stored secrets are absent until an explicit reveal" holds
 * the rule.
 */
final class ConnectionAutofillController
{
    /** The page a sign-in on another site sends the browser back to. */
    public const string RETURN_PATH = '/settings/connections/sign-in/return';

    public function __construct(
        private readonly ConnectionDetection $detection,
        private readonly ConnectionSignInRegistry $signIns,
        private readonly ConnectionPasswordSignInRegistry $passwordSignIns,
        private readonly ConnectionSignInSessions $sessions,
        private readonly ConnectionRegistry $connections,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly ViewRenderer $viewRenderer,
        private readonly AppHostNames $hostNames,
    ) {}

    /**
     * The services found on the posted host, or on this computer when it is blank.
     *
     * POST /settings/connections/detect
     */
    public function detect(Request $request): Response
    {
        // Nothing below writes the session, and a host that drops packets holds this request
        // for the connect timeout, so other requests from the browser go on meanwhile.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $host = trim($request->getStringInput('host'));
        $result = $this->detection->detect($host)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('detect refused the host ' . $host, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        return Response::json([
            'ok'       => true,
            'services' => array_map($this->serviceRow(...), $result->getValue()),
        ]);
    }

    /**
     * Starts the sign-in of the posted type, and answers what the dialog opens and shows.
     *
     * POST /settings/connections/sign-in/start
     */
    public function start(Request $request): Response
    {
        $body = $request->getBodyParams();
        $type = strtolower(trim(Cast::toString($body['type'] ?? '')));
        $signIn = $this->signIns->forType($type);
        if ($signIn === null) {
            $this->logger->notice('sign-in start for a type with no sign-in type=' . $type, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'This kind of connection has no sign-in.'], 400);
        }

        // The desktop window asks for no page to come back to, because it opens the sign-in page in
        // the person's web browser, which holds no Tabularr session, and finishes the sign-in when
        // the window has the focus again.
        $returnUrl = trim(Cast::toString($body['return_url'] ?? ''));
        if ($returnUrl !== '' && !$this->isReturnUrl($returnUrl, Cast::toString($request->getHeader('Origin') ?? ''), Cast::toString($request->getHeader('Host') ?? ''))) {
            $this->logger->notice('sign-in start with a return address that is not Tabularr\'s', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The sign-in has no page of Tabularr to come back to.'], 400);
        }

        $webUrl = trim(Cast::toString($body['web_url'] ?? ''));
        $signInRequest = new SignInRequest(
            $type,
            ConnectionHttp::baseUrl($body),
            WebUrlValidator::problemWith($webUrl) === null ? $webUrl : '',
            $returnUrl,
            bin2hex(random_bytes(16)),
            AppVersion::NAME,
            AppVersion::VERSION,
        );
        $started = $signIn->start($signInRequest)->log($this->resultHandler, __METHOD__);
        if ($started->isFailure()) {
            return $this->failure('sign-in start', $type, $started);
        }

        $challenge = $started->getValue();
        $id = $this->sessions->open(
            $type,
            $signInRequest->baseUrl,
            $signInRequest->webUrl,
            $signInRequest->clientId,
            ['base_path' => Cast::toString($body['base_url'] ?? ''), ...$challenge->state],
            time() + $challenge->expiresInSeconds,
        );

        return Response::json([
            'ok'           => true,
            'sign_in'      => $id,
            'code'         => $challenge->code,
            'approve_url'  => $challenge->approveUrl,
            'returns_here' => $signIn->returnsHere(),
        ]);
    }

    /**
     * Asks whether the user approved a sign-in, and answers the servers it reaches, each with
     * a grant id in place of its key.
     *
     * POST /settings/connections/sign-in/finish
     */
    public function finish(Request $request): Response
    {
        $id = trim($request->getStringInput('sign_in'));
        $now = time();
        $entry = $this->sessions->signIn($id, $now);
        $signIn = $entry === null ? null : $this->signIns->forType($entry['type']);
        if ($entry === null || $signIn === null) {
            $this->logger->notice('sign-in finish for an unknown or expired sign-in', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'This sign-in has expired. Start it again.'], 404);
        }

        $state = $entry['state'];
        $basePath = $state['base_path'] ?? '';
        unset($state['base_path']);
        $signInRequest = new SignInRequest($entry['type'], $entry['base_url'], $entry['web_url'], '', $entry['client_id'], AppVersion::NAME, AppVersion::VERSION);
        $finished = $signIn->finish($signInRequest, $state)->log($this->resultHandler, __METHOD__);
        if ($finished->isFailure()) {
            $this->sessions->forgetSignIn($id);
            return $this->failure('sign-in finish', $entry['type'], $finished);
        }

        $outcome = $finished->getValue();
        if ($outcome->pending) {
            return Response::json(['ok' => true, 'pending' => true, 'message' => $outcome->message]);
        }

        $this->sessions->close($id);
        $servers = [];
        $heldFor = $signIn instanceof SignInKeyAtSave ? $signInRequest : null;
        // A sign-in that registered Tabularr as a device of the account leaves the account's
        // session with each grant, so the save can remove the device of an earlier sign-in.
        $deviceOf = $signIn instanceof SignInDevices && $outcome->accountSession !== '' ? $signInRequest : null;
        foreach ($outcome->servers as $server) {
            $servers[] = $this->serverRow($entry['type'], $server, $basePath, $now, $id, $heldFor, $deviceOf, $outcome->accountSession);
        }
        $this->logger->info(sprintf('A %s sign-in finished with %d servers.', ConnectionTypeCatalog::label($entry['type']), count($servers)), LogCategory::forClass(self::class));

        return Response::json(['ok' => true, 'pending' => false, 'servers' => $servers]);
    }

    /**
     * Signs in to a Jellyfin or Emby server with an account's username and password, and answers
     * the server as {@see finish()} does, with a grant that holds the session in place of a key.
     *
     * The password goes once to the address posted and is kept nowhere. Saving the connection
     * creates its API key from the session and signs the session out, and every other way the
     * grant ends signs it out too, so a sign-in nobody saves leaves nothing on the server.
     *
     * POST /settings/connections/sign-in/password
     */
    public function password(Request $request): Response
    {
        $body = $request->getBodyParams();
        $type = strtolower(trim(Cast::toString($body['type'] ?? '')));
        $signIn = $this->passwordSignIns->forType($type);
        if ($signIn === null) {
            $this->logger->notice('password sign-in for a type with no password sign-in type=' . $type, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'This kind of connection has no sign-in with a username and password.'], 400);
        }

        $fields = [
            'type'     => $type,
            'address'  => trim(Cast::toString($body['address'] ?? '')),
            'port'     => Cast::toInt($body['port'] ?? 0),
            'ssl'      => CheckboxValue::from($body['ssl'] ?? null, false),
            'base_url' => Cast::toString($body['base_url'] ?? ''),
        ];
        $signInRequest = new SignInRequest($type, ConnectionHttp::baseUrl($fields), '', '', bin2hex(random_bytes(16)), AppVersion::NAME, AppVersion::VERSION);
        $session = $signIn->signIn($signInRequest, trim(Cast::toString($body['username'] ?? '')), Cast::toString($body['password'] ?? ''))
            ->log($this->resultHandler, __METHOD__);
        if ($session->isFailure()) {
            return $this->failure('password sign-in', $type, $session);
        }

        $address = new SignInAddress($fields['address'], $fields['port'], $fields['ssl'], true);
        $grant = $this->sessions->grant($type, [ConnectionTarget::of($fields)], $session->getValue(), time(), '', $signInRequest, true);
        $this->logger->info(sprintf('A sign-in to %s with a password finished.', ConnectionTypeCatalog::label($type)), LogCategory::forClass(self::class));

        return Response::json(['ok' => true, 'pending' => false, 'servers' => [[
            'name'        => '',
            'owned'       => true,
            'id'          => '',
            'grant'       => $grant,
            'key_at_save' => true,
            'addresses'   => [$address->toArray()],
        ]]]);
    }

    /**
     * Drops a sign-in the dialog no longer waits for and the keys it granted, when the dialog
     * is canceled or starts over.
     *
     * POST /settings/connections/sign-in/cancel
     */
    public function cancel(Request $request): Response
    {
        $body = $request->getBodyParams();
        $this->sessions->forgetSignIn(trim(Cast::toString($body['sign_in'] ?? '')));
        $grants = $body['grants'] ?? [];
        foreach (is_array($grants) ? $grants : [$grants] as $grant) {
            $grant = trim(Cast::toString($grant));
            if ($grant !== '') {
                $this->sessions->forgetGrant($grant);
            }
        }

        return Response::json(['ok' => true]);
    }

    /**
     * The page a sign-in on another site sends the browser back to, which tells the dialog in
     * the app's other window and closes itself.
     *
     * GET /settings/connections/sign-in/return
     */
    public function returned(Request $request): Response
    {
        $content = $this->viewRenderer->render('pages/connection-sign-in-return.php', []);

        return Response::html($this->viewRenderer->render('layout-auth.php', [
            'pageTitle'   => 'Signed In',
            'contentHtml' => $content,
        ]));
    }

    /**
     * Whether `$url` is Tabularr's own return page, which Plex sends the signed-in browser to.
     *
     * The address's scheme, host and port must name Tabularr the way the request's `Host` or
     * Tabularr Address does, through the same {@see AppHostNames} the origin check uses, so a
     * page on another host is refused whether or not the request carries an `Origin`. When it
     * carries one, the address must also be at that origin, because the dialog sends the page
     * it was opened on.
     */
    public function isReturnUrl(string $url, string $origin, string $hostHeader): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return false;
        }
        if (($parts['path'] ?? '') !== self::RETURN_PATH || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        $host = $parts['host'] ?? '';
        if (!$this->hostNames->acceptsOrigin($scheme, $host, $parts['port'] ?? null, $hostHeader)) {
            return false;
        }
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return $origin === '' || strtolower($scheme . '://' . $host . $port) === strtolower(rtrim($origin, '/'));
    }

    /** @return array{type: string, label: string, address: string, port: int, ssl: bool, name: string, version: string, id: string, added: string} */
    private function serviceRow(DetectedService $service): array
    {
        $added = '';
        foreach ($this->connections->getConnections() as $connection) {
            if ($connection->type === $service->type && strtolower($connection->address) === $service->address && $connection->port === $service->port) {
                $added = ConnectionTypeCatalog::displayName($connection->name, $connection->type);
                break;
            }
        }

        return [...$service->toArray(), 'label' => ConnectionTypeCatalog::label($service->type), 'added' => $added];
    }

    /**
     * One server as the dialog lists it, with a grant id for its key in place of the key.
     * `key_at_save` says the save creates the key, from the sign-in `$heldFor` asked.
     *
     * @return array{name: string, owned: bool, id: string, grant: string, key_at_save: bool, addresses: list<array{address: string, port: int, ssl: bool, local: bool}>}
     */
    private function serverRow(string $type, SignInServer $server, string $basePath, int $now, string $signIn, ?SignInRequest $heldFor, ?SignInRequest $deviceOf = null, #[\SensitiveParameter] string $accountSession = ''): array
    {
        $addresses = array_map(static fn($address): array => $address->toArray(), $server->addresses);
        $targets = array_map(
            static fn(array $address): string => ConnectionTarget::of([...$address, 'base_url' => $basePath]),
            $addresses,
        );

        return [
            'name'      => $server->name,
            'owned'     => $server->owned,
            'id'        => $server->id,
            'grant'     => $this->sessions->grant($type, $targets, $server->token, $now, $signIn, $heldFor, deviceOf: $deviceOf, deviceSession: $deviceOf === null ? '' : $accountSession),
            'key_at_save' => $heldFor !== null,
            'addresses' => $addresses,
        ];
    }

    /** @param Result<never> $failure */
    private function failure(string $step, string $type, Result $failure): Response
    {
        $refused = $failure->getSubtype() === ResultSubtype::InvalidArgumentFailure;
        $this->logger->notice($step . ' failed type=' . $type . ' error=' . $failure->getMessage(), LogCategory::forClass(self::class));

        return Response::json(['ok' => false, 'error' => ReaderMessage::of($failure)], $refused ? 400 : 502);
    }
}
