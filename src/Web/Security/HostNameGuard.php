<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\Config;
use App\Config\Writing\ConfigJsonStore;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Net\IpRange;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\OptionName;

/**
 * Refuses a request whose `Host` is not one of the app's own names.
 *
 * {@see \App\Web\WebKernel::dispatchRequest()} asks it right after the network gate, so a
 * refused request starts no session and gets no token and no hub cookie. A browser sends the
 * session cookie only to the name that issued it, so a signed-in session under an unknown name
 * adds that name to {@see AppHostNames::SETTING}. A request that authenticates with a valid API
 * token is served under any name and adds none, because a page cannot borrow a token the browser
 * does not hold. docs/SECURITY.md "Host names" holds the rule.
 */
final readonly class HostNameGuard
{
    /** The `code` a JSON refusal carries. */
    public const string REFUSED_CODE = 'host_name_not_allowed';

    public function __construct(
        private AppHostNames      $names,
        private AuthPolicyFactory $authPolicyFactory,
        private Config            $config,
        private ConfigJsonStore   $configJsonStore,
        private RefusedHostNames  $refused,
        private EventRecorder     $eventRecorder,
        private LoggerInterface   $logger,
        private ResultHandler     $resultHandler,
    ) {}

    /**
     * The refusal for a request under a name that is not the app's own, or null to go on.
     *
     * `$signedIn` answers whether the request carries a signed-in session, and `$apiCaller`
     * whether it authenticates with a valid API token. Both are asked only for an unknown name.
     * Null means neither is asked and no name is learned or recorded, as while a migration holds
     * the database.
     *
     * @param (\Closure(): bool)|null $signedIn
     * @param (\Closure(): bool)|null $apiCaller
     */
    public function refusalFor(Request $request, ?\Closure $signedIn, ?\Closure $apiCaller): ?Response
    {
        $hostHeader = (string) $request->getHeader('Host', '');
        if ($this->names->accepts($hostHeader, $this->authPolicyFactory->peerIsTrustedProxy())) {
            return null;
        }

        $name = AppHostNames::hostOf($hostHeader);
        if ($apiCaller !== null && $apiCaller()) {
            $this->logger->debug(sprintf(
                'Served %s %s under the host name %s, because it carries a valid API token.',
                $request->getMethod(),
                LogText::path($request->getPath()),
                $name === '' ? 'that is not a host name' : LogText::name($name),
            ), LogCategory::forClass(self::class));

            return null;
        }
        if ($name !== '' && $signedIn !== null && $signedIn()) {
            $this->learn($name);

            return null;
        }

        if ($signedIn !== null && $name !== '') {
            $this->warnOfNewName($name, $this->refused->record($name));
        }

        return self::refusalResponse($request, $name, $this->logger);
    }

    /**
     * Adds `$name` to {@see AppHostNames::SETTING} and takes it off the refused list.
     *
     * @return Result<string> the list as the add stored it
     */
    public function allow(string $name): Result
    {
        $name = AppHostNames::hostOf($name);
        if ($name === '' || IpRange::normalize($name) !== null) {
            return Result::invalidArgumentFailure('A host name is letters, digits, hyphens, and dots.', LogLevel::Notice);
        }

        $stored = '';
        $mutated = $this->configJsonStore->mutate(
            $this->config->getConfigJsonPath(),
            static function (array $document) use ($name, &$stored): array {
                $globalConfig = (array) ($document['global_config'] ?? []);
                $current = is_string($globalConfig[AppHostNames::SETTING] ?? null) ? $globalConfig[AppHostNames::SETTING] : '';
                $stored = AppHostNames::withName($current, $name);
                $globalConfig[AppHostNames::SETTING] = $stored;
                $document['global_config'] = $globalConfig;

                return $document;
            },
        );
        if ($mutated->isFailure()) {
            return Result::fileSystemFailure('Could not add the host name: ' . ReaderMessage::of($mutated))->withCause($mutated);
        }
        $this->refused->forget($name);

        return Result::successWithString($stored, sprintf('Allowed the host name %s.', LogText::name($name)))
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The `Origin` of a request that comes from a page outside this app, or null.
     *
     * A request with no `Origin` names no page, as a script or a tool sends it. `null` is the
     * origin of a sandboxed or opaque page, which any site can make, so it is foreign.
     */
    public function foreignOrigin(Request $request): ?string
    {
        $origin = trim((string) $request->getHeader('Origin', ''));
        if ($origin === '') {
            return null;
        }
        $parts = parse_url($origin);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        $port = is_array($parts) && isset($parts['port']) ? (int) $parts['port'] : null;
        if (in_array($scheme, ['http', 'https'], true) && $this->names->acceptsOrigin($scheme, $host, $port, (string) $request->getHeader('Host', ''))) {
            return null;
        }

        return preg_match('/\A[A-Za-z0-9.:\/\[\]%_-]{1,255}\z/', $origin) === 1 ? $origin : 'an unreadable origin';
    }

    /**
     * Whether this request came through a listed trusted proxy. A proxy that sends its own `Host`
     * makes the app's own pages look foreign, and the refusal then says how to set it right.
     */
    public function fromTrustedProxy(): bool
    {
        return $this->authPolicyFactory->peerIsTrustedProxy();
    }

    /**
     * Whether this request's name would still be served under lists that are not saved yet.
     * {@see \App\Web\Controllers\SecurityController::save()} asks it, so a save never refuses
     * the page that made it.
     */
    public function servesUnder(Request $request, string $allowedHostNames, string $trustedProxies): bool
    {
        $trusted = IpRange::parseList($trustedProxies);
        $fromTrustedProxy = $trusted !== [] && IpRange::matchesAny($this->authPolicyFactory->clientAddressUnder($trusted)->peerIp, $trusted);

        return $this->names->acceptsUnder((string) $request->getHeader('Host', ''), $fromTrustedProxy, AppHostNames::parseList($allowedHostNames));
    }

    /**
     * The names the app refused a visit under, oldest first.
     *
     * @return list<string>
     */
    public function refusedNames(): array
    {
        return $this->refused->names();
    }

    /** How many older refused names the notice no longer lists. */
    public function olderRefusedNameCount(): int
    {
        return $this->refused->olderCount();
    }

    /** Takes `$name` off the refused list without allowing it. */
    public function dismiss(string $name): void
    {
        $this->refused->forget(AppHostNames::hostOf($name));
    }

    /**
     * Warns of a name the list had not held, which is an Events row. A name that joins a full
     * list logs at Debug, because the notice lists it and counts the one it replaced, and a client
     * that sends a new name on every request would otherwise add a row each time.
     */
    private function warnOfNewName(string $name, RefusedHostNameEntry $entry): void
    {
        $message = sprintf(
            'Refused a visit under the host name %s, which is not one of Tabularr\'s names. '
            . NameMark::fromStars('If you open Tabularr by this name, add it to the *Allowed Host Names* setting on the ') . NameMark::of(SettingsPath::Security->value) . ' page.',
            $name,
        );
        match ($entry) {
            RefusedHostNameEntry::Known          => null,
            RefusedHostNameEntry::Added          => $this->logger->warning($message, LogCategory::forClass(self::class)),
            RefusedHostNameEntry::AddedPastLimit => $this->logger->debug($message, LogCategory::forClass(self::class)),
        };
    }

    /** Adds a name a signed-in browser used. A failed write still serves the request, whose cookie proves the name. */
    private function learn(string $name): void
    {
        $added = $this->allow($name)->log($this->resultHandler, __METHOD__);
        if ($added->isSuccess()) {
            $this->eventRecorder->record(
                EventType::SettingsChanged,
                sprintf(NameMark::fromStars('Added %s to *Allowed Host Names*, because a signed-in browser opened Tabularr by this name.'), $name),
            );
        }
    }

    /** The saved {@see AppHostNames::SETTING}, as typed. */
    public function allowedSetting(): string
    {
        return $this->config->fileSettingString(AppHostNames::SETTING);
    }

    /**
     * The 403 in the shape the client reads. The page names no address and carries no token, so
     * a page under a borrowed name learns nothing from it. `$name` is the refused name in
     * {@see AppHostNames::hostOf()} form, '' when the header names none.
     */
    public static function refusalResponse(Request $request, string $name, LoggerInterface $logger): Response
    {
        // Debug, because a scanner on the port would otherwise fill the Events page. The first
        // refusal of each name is the warning in refusalFor().
        $logger->debug(sprintf(
            'Refused %s %s under the host name %s.',
            $request->getMethod(),
            LogText::path($request->getPath()),
            $name === '' ? 'that is not a host name' : LogText::name($name),
        ), LogCategory::forClass(self::class));
        $reason = 'This server does not answer to the name in the address. Open it by its IP address, '
            . NameMark::fromStars('and add the name to the *Allowed Host Names* setting on the ') . NameMark::of(SettingsPath::Security->value) . ' page.';
        if ($request->isHtmx() || $request->wantsJson() || str_starts_with($request->getPath(), '/api/') || str_starts_with($request->getPath(), '/ui/')) {
            return Response::json([
                'ok'    => false,
                'error' => NameMark::plain($reason),
                'code'  => self::REFUSED_CODE,
            ], 403)->withHeader('Cache-Control', 'no-store');
        }

        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex">'
            . '<title>Unknown Host Name</title></head><body>'
            . '<h1>Unknown Host Name</h1>'
            . '<p>This server does not answer to the name in the address bar.</p>'
            . '<p>Open it by its IP address instead.</p>'
            . '<p>To use this name, open this server by its IP address and add the name to the ' . OptionName::html('Allowed Host Names') . ' setting on the ' . OptionName::html(SettingsPath::Security->value) . ' page.</p>'
            . '</body></html>';

        return Response::html($html, 403)->withHeader('Cache-Control', 'no-store');
    }
}
