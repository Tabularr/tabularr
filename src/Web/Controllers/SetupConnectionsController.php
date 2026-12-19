<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Utils\NameMark;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ScanRequests;
use App\Connections\Registry\SignIn\ConnectionPasswordSignInRegistry;
use App\Connections\Registry\SignIn\ConnectionSignInRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\Cast;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Web\Http\CheckboxValue;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\QueuedReadEvent;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Setup\SetupConnectionDefaults;
use App\Web\Setup\SetupConnections;
use App\Web\Templating\ViewRenderer;

/**
 * The Connections step's own requests: the apps found on this computer, the choices for every
 * connection at once, and the step's Save.
 *
 * Adding a found app goes through the Connections page's Test and upsert, so every check that
 * page makes holds here too.
 */
final class SetupConnectionsController
{
    public function __construct(
        private readonly SetupConnections $setupConnections,
        private readonly SetupConnectionDefaults $defaults,
        private readonly ConnectionSignInRegistry $signIns,
        private readonly ConnectionPasswordSignInRegistry $passwordSignIns,
        private readonly ViewRenderer $viewRenderer,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The step's app rows: the connected apps, the apps that answered on this computer, or the
     * empty state when there are neither.
     *
     * POST /setup/connections/discover
     */
    public function discover(Request $request): Response
    {
        // Nothing below writes the session, and a port that drops packets holds this request for
        // the connect timeout, so the browser's other requests go on meanwhile.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $found = $this->setupConnections->found();
        $states = $this->setupConnections->states();

        $apps = $this->setupConnections->apps();

        return Response::html($this->viewRenderer->render('partials/setup/connections-apps.php', [
            'apps'    => $apps,
            'connectedTypes' => array_map(static fn(Connection $app): string => $app->type, $apps),
            'outages' => $states['outages'],
            'answering' => $states['answering'],
            'silent'  => $states['silent'],
            'found'   => $found,
            'browserHost' => self::browserHost(Cast::toString($request->getHeader('Host', ''))),
            'names'   => array_map(fn($service): string => $this->setupConnections->nameFor($service->type), $found),
            'accountSignIns'  => $this->accountSignIns(),
            'addressSignIns'  => $this->addressSignIns(),
            'loginTypes'      => $this->passwordSignIns->types(),
            'everyConnection' => $this->defaults->rows(),
        ]));
    }

    /**
     * The host name the browser reached the app by, without its port, which a link to an app on
     * this computer takes in place of 127.0.0.1, because the browser may run on another one.
     */
    private static function browserHost(string $hostHeader): string
    {
        $host = trim($hostHeader);
        if (str_starts_with($host, '[')) {
            $end = strpos($host, ']');

            return $end === false ? '' : substr($host, 0, $end + 1);
        }
        $colon = strrpos($host, ':');

        return strtolower($colon === false ? $host : substr($host, 0, $colon));
    }

    /**
     * The button of each type whose sign-in finds its server on another site, such as Sign In
     * with Plex, which a found app of that type shows in place of its key, with the site whose
     * page approves it.
     *
     * @return array<string, array{label: string, site: string}>
     */
    private function accountSignIns(): array
    {
        $buttons = [];
        foreach ($this->signIns->dialogChoices() as $type => $choice) {
            if ($choice['returns_here'] && !$choice['needs_address']) {
                $buttons[$type] = ['label' => $choice['label'], 'site' => $choice['site']];
            }
        }

        return $buttons;
    }

    /**
     * The button of each type whose sign-in asks the server at the address entered, such as
     * Jellyfin's Use Quick Connect, which a found app of that type offers beside its password.
     *
     * @return array<string, string>
     */
    private function addressSignIns(): array
    {
        $buttons = [];
        foreach ($this->signIns->dialogChoices() as $type => $choice) {
            if ($choice['needs_address']) {
                $buttons[$type] = $choice['label'];
            }
        }

        return $buttons;
    }

    /**
     * Turns each metadata provider on or off and stores Provider Language. A provider it adds or
     * turns back on queues its first fetch, which {@see QueuedReadEvent} names for the next page to
     * show.
     *
     * POST /setup/connections/save
     */
    public function save(Request $request): Response
    {
        $body = $request->getBodyParams();
        $providers = [];
        $posted = $body['provider'] ?? [];
        foreach (is_array($posted) ? $posted : [] as $type => $on) {
            $providers[Cast::toString($type)] = CheckboxValue::from($on, false);
        }

        // A multipart post reaches PHP with the dot in the setting's name turned into an
        // underscore, which the request's own lookup reads back.
        $settings = [];
        foreach ([...SetupConnections::REQUIRED_PROVIDERS, SetupConnections::READ_NFO] as $key) {
            $value = trim($request->getStringInput($key));
            if ($value !== '') {
                $settings[$key] = $value;
            }
        }
        // Details to Keep posts only for a row whose choice the person changed, keyed by type.
        $details = [];
        $postedDetails = $body[SetupConnections::DETAILS] ?? [];
        foreach (is_array($postedDetails) ? $postedDetails : [] as $type => $value) {
            $details[Cast::toString($type)] = trim(Cast::toString($value));
        }
        $saved = $this->setupConnections->save(trim($request->getStringInput(SetupConnections::LANGUAGE)), $providers, $settings, $details)
            ->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            $refused = $saved->getSubtype() === ResultSubtype::InvalidArgumentFailure;
            $this->logger->notice('setup connections save failed error=' . $saved->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($saved)], $refused ? 400 : 500);
        }

        ['added' => $added, 'turnedOn' => $turnedOn, 'queued' => $queued] = $saved->getValue();
        $said = [];
        foreach (['added' => $added, 'turned on' => $turnedOn] as $what => $labels) {
            if ($labels !== []) {
                $said[] = ListWords::joined($labels) . (count($labels) === 1 ? ' is ' : ' are ') . $what;
            }
        }
        $events = QueuedReadEvent::of($said === [] ? 'The metadata providers are saved' : implode(' and ', $said), $queued, QueuedReadEvent::FETCH_PROVIDER);
        $response = Response::json(['ok' => true]);

        return $events === [] ? $response : JsonResponseHeader::apply($response, $events, $this->logger);
    }

    /**
     * Sets Scan Requests and each permission on every connection that offers it. A blank value
     * keeps each connection's own, which is what a choice whose connections differ posts until
     * it is touched.
     *
     * POST /setup/connections/every-connection
     */
    public function saveEveryConnection(Request $request): Response
    {
        $posted = trim($request->getStringInput('scan_requests'));
        $scan = $posted === '' ? null : ScanRequests::tryFrom($posted);
        if ($posted !== '' && $scan === null) {
            $refused = Result::invalidArgumentFailure(NameMark::fromStars('Choose *Scan Requests* from its choices.'), LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
            $this->logger->notice('setup every-connection save refused scan_requests=' . $posted, LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($refused)], 400);
        }
        $changes = [];
        $allow = $request->getBodyParams()['allow'] ?? [];
        foreach (is_array($allow) ? $allow : [] as $value => $on) {
            $change = ConnectionChange::tryFrom(Cast::toString($value));
            if ($change !== null && Cast::toString($on) !== '') {
                $changes[$change->value] = CheckboxValue::from($on, false);
            }
        }

        $saved = $this->defaults->save($scan, $changes)->log($this->resultHandler, __METHOD__);

        return $saved->isFailure()
            ? Response::json(['ok' => false, 'error' => ReaderMessage::of($saved)], 500)
            : Response::json(['ok' => true]);
    }
}
