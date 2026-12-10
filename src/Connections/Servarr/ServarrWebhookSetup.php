<?php

declare(strict_types=1);

namespace App\Connections\Servarr;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Servarr\Clients\AbstractServarrClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaManager\MediaManagerWebhookSetup;
use App\MediaManager\Models\MediaManagerWebhook;
use App\MediaManager\Models\MediaManagerWebhookCheck;
use App\MediaManager\Models\MediaManagerWebhookReach;
use App\MediaManager\Models\MediaManagerWebhookSaveFailure;

/**
 * Tests and writes the Webhook connection of Sonarr, Radarr, and Lidarr through
 * `/notification`.
 *
 * The body starts from the app's own Webhook template at `/notification/schema`, so a field
 * a later release adds keeps its default. `POST /notification/test` sends the test message
 * and stores nothing, and `POST` or `PUT /notification` sends the same test before it saves.
 * Measured on Sonarr 4 and 5, Radarr 6, and Lidarr 3.1 in the lab.
 */
final readonly class ServarrWebhookSetup implements MediaManagerWebhookSetup
{
    /** The implementation name of the Webhook connection. */
    private const string IMPLEMENTATION = 'Webhook';

    /** The Webhook's Method field for a POST. */
    private const int METHOD_POST = 1;

    /**
     * The event flags checked for each type, with the label the app shows for each. Every other
     * flag is left unchecked, the file delete events among them, until the user checks it in the app.
     * {@see RENAME} is checked only in a webhook that sends renames, which is one that starts a
     * library scan, and is unchecked in every other. The trigger wizard names the same events,
     * through {@see ServarrWebhookReader::eventNames()} and {@see ServarrWebhookReader::renameEventName()}.
     */
    public const array CHECKED = [
        'sonarr' => ['onDownload' => 'On File Import', 'onUpgrade' => 'On File Upgrade', 'onRename' => 'On Rename'],
        'radarr' => ['onDownload' => 'On File Import', 'onUpgrade' => 'On File Upgrade', 'onRename' => 'On Rename'],
        'lidarr' => ['onReleaseImport' => 'On Release Import', 'onUpgrade' => 'On Upgrade', 'onRename' => 'On Rename'],
    ];

    /** The flag of the rename event, the same in every type. */
    public const string RENAME = 'onRename';

    /** The flag beside On Health Issue that says which health issues count. */
    private const string HEALTH_WARNINGS = 'includeHealthWarnings';

    /** The words the apps put before the reason a test failed. */
    private const array REASON_PREFIXES = ['Unable to send test message: ', 'Unable to post to webhook: '];

    /** The messages .NET gives a request that reached nothing, for a 500 that names no exception. */
    private const string FAILED_REQUEST_MESSAGES = '/error occurred while sending the request|connection refused|actively refused|no such host|name or service not known'
        . '|no route to host|network is unreachable|timed out|connection reset|ssl connection could not be established/i';

    public function __construct(
        private ServarrConnectionContextFactory $contextFactory,
        private HttpClient                      $httpClient,
        private LoggerInterface                 $logger,
    ) {}

    public function types(): array
    {
        return array_keys(self::CHECKED);
    }

    public function checkedEvents(string $type): array
    {
        return array_values(self::CHECKED[$type] ?? []);
    }

    public function check(Connection $connection, MediaManagerWebhook $webhook): Result
    {
        $context = $this->contextFactory->fromConnection($connection);
        if ($context === null) {
            return Result::invalidArgumentFailure(LogText::name($connection->name) . ' has no address to ask.', LogLevel::Notice)->withCategory($this->category());
        }
        $body = $this->body($context, $webhook, null);
        if ($body->isFailure()) {
            return $body;
        }

        $response = $this->send($context, 'POST', '/notification/test', $body->getValue());
        if ($response['ok']) {
            return Result::successWithObject(new MediaManagerWebhookCheck(MediaManagerWebhookReach::Reached), LogText::name($connection->name) . ' reached ' . UrlRedactor::redact($webhook->url) . '.', LogLevel::Verbose)
                ->withCategory($this->category());
        }

        $decoded = Json::decodeValue($response['body'], $jsonError);
        // A 400 lists what the app refused. A test that it sent names the failure on the URL, and
        // one that reached a server carries that server's HTTP status in its reason. Any other
        // refusal, such as a name already taken, means the test never left the app.
        if ($response['status'] === 400 && is_array($decoded)) {
            $reason = $this->reason($decoded);
            if (!$this->sentTest($decoded)) {
                return Result::invalidArgumentFailure(sprintf('%s refused the test: %s', LogText::name($connection->name), $reason), LogLevel::Notice)
                    ->withCategory($this->category());
            }
            $reach = preg_match('/\[\d{3}:/', $reason) === 1 ? MediaManagerWebhookReach::Refused : MediaManagerWebhookReach::NoAnswer;

            return Result::successWithObject(new MediaManagerWebhookCheck($reach, $reason), LogText::name($connection->name) . ' sent its test and it failed: ' . $reason, LogLevel::Verbose)
                ->withCategory($this->category());
        }
        // A 500 is the app's own failure to connect, such as a refused connection or a name it
        // cannot resolve, and carries the reason in `message`, or an error of the app itself.
        if ($response['status'] === 500 && is_array($decoded) && Cast::toString($decoded['message'] ?? '') !== '') {
            $reason = $this->stripPrefixes(Cast::toString($decoded['message']));
            if (!self::testReachedNothing($decoded)) {
                return Result::dependencyFailure(sprintf('%s could not send its test message, because it answered with an error of its own: %s', LogText::name($connection->name), $reason), LogLevel::Notice)
                    ->withCategory($this->category());
            }

            return Result::successWithObject(new MediaManagerWebhookCheck(MediaManagerWebhookReach::NoAnswer, $reason), LogText::name($connection->name) . ' could not send its test: ' . $reason, LogLevel::Verbose)
                ->withCategory($this->category());
        }
        // The app answered the template a moment ago, so a test that outlasts the wait is the app
        // waiting on the address, which a firewall that drops the address's port holds.
        if ($response['errno'] === CURLE_OPERATION_TIMEDOUT) {
            $reason = sprintf('%s sent its test message to %s, and it got no answer within %d seconds.', $connection->name, UrlRedactor::origin($webhook->url), SettingsRegistry::SERVARR_WEBHOOK_TEST_TIMEOUT_SECONDS);

            return Result::successWithObject(new MediaManagerWebhookCheck(MediaManagerWebhookReach::NoAnswer, $reason, true), $reason, LogLevel::Verbose)
                ->withCategory($this->category());
        }

        return $this->appFailure($connection, $context, $response, 'send its test message', 'POST', '/notification/test');
    }

    public function install(Connection $connection, MediaManagerWebhook $webhook): Result
    {
        $context = $this->contextFactory->fromConnection($connection);
        if ($context === null) {
            return Result::invalidArgumentFailure(LogText::name($connection->name) . ' has no address to write to.', LogLevel::Notice)->withCategory($this->category());
        }
        $existing = $this->findWebhook($connection, $context, $webhook->name);
        if ($existing->isFailure()) {
            return $existing;
        }
        $current = $existing->getValue();
        $body = $this->body($context, $webhook, $current === [] ? null : $current);
        if ($body->isFailure()) {
            return $body;
        }

        $id = Cast::toInt($current['id'] ?? 0);
        $response = $id > 0
            ? $this->send($context, 'PUT', '/notification/' . $id, $body->getValue())
            : $this->send($context, 'POST', '/notification', $body->getValue());
        if ($response['ok']) {
            return Result::success(sprintf('%s the webhook "%s" in %s.', $id > 0 ? 'Updated' : 'Added', LogText::name($webhook->name), LogText::name($connection->name)))
                ->withCategory($this->category());
        }
        $decoded = Json::decodeValue($response['body'], $jsonError);
        if ($response['status'] === 400 && is_array($decoded)) {
            $refused = Result::invalidArgumentFailure(sprintf('%s refused the webhook: %s', LogText::name($connection->name), UrlRedactor::originIn($this->reason($decoded), $webhook->url)), LogLevel::Notice)
                ->withCategory($this->category());
            // A refusal that names the test message is the app's test of the address failing.
            if ($this->sentTest($decoded)) {
                $refused = $refused->withFailureReason(MediaManagerWebhookSaveFailure::TestFailed);
            }

            return $refused;
        }
        // The app tests the webhook before it saves, and a test that reached nothing is a 500
        // carrying the app's reason. Any other 500 is an error of the app itself.
        if ($response['status'] === 500 && is_array($decoded) && Cast::toString($decoded['message'] ?? '') !== '' && !self::testReachedNothing($decoded)) {
            return Result::dependencyFailure(sprintf(
                '%s saved no webhook, because it answered with an error of its own: %s',
                LogText::name($connection->name),
                UrlRedactor::originIn($this->stripPrefixes(Cast::toString($decoded['message'])), $webhook->url),
            ), LogLevel::Notice)->withCategory($this->category());
        }
        if ($response['status'] === 500 && is_array($decoded) && Cast::toString($decoded['message'] ?? '') !== '') {
            return Result::invalidArgumentFailure(sprintf(
                '%s saved no webhook, because its test got no answer from %s: %s',
                LogText::name($connection->name),
                UrlRedactor::origin($webhook->url),
                UrlRedactor::originIn($this->stripPrefixes(Cast::toString($decoded['message'])), $webhook->url),
            ), LogLevel::Notice)->withFailureReason(MediaManagerWebhookSaveFailure::TestFailed)->withCategory($this->category());
        }
        // The app answered the list and the template a moment ago, so a save that outlasts the wait is
        // its own test of the address, which a firewall that drops the address's port holds.
        if ($response['errno'] === CURLE_OPERATION_TIMEDOUT) {
            return $this->testUnanswered($connection, $webhook->url);
        }

        return $this->appFailure($connection, $context, $response, 'save the webhook', $id > 0 ? 'PUT' : 'POST', $id > 0 ? '/notification/' . $id : '/notification');
    }

    /**
     * The failure of a save whose test of the webhook's address got no answer within the wait, which
     * names the app, the address, and its port, and carries {@see MediaManagerWebhookSaveFailure::TestUnanswered}.
     *
     * @return Result<never>
     */
    private function testUnanswered(Connection $connection, string $url): Result
    {
        $parts = parse_url($url);
        $scheme = strtolower(Cast::toString($parts['scheme'] ?? 'http'));
        $port = Cast::toInt($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $host = Cast::toString($parts['host'] ?? '');
        $address = $host === '' ? UrlRedactor::redact($url) : sprintf('%s://%s:%d', $scheme, str_contains($host, ':') && !str_starts_with($host, '[') ? '[' . $host . ']' : $host, $port);

        return Result::dependencyFailure(sprintf(
            '%1$s did not save the webhook within %2$d seconds. %1$s sends a test message to %3$s before it saves a webhook, '
            . 'and that message got no answer, which is what happens when a firewall on the computer that runs Tabularr does not allow port %4$d.',
            LogText::name($connection->name),
            SettingsRegistry::SERVARR_WEBHOOK_TEST_TIMEOUT_SECONDS,
            $address,
            $port,
        ), LogLevel::Notice)->withFailureReason(MediaManagerWebhookSaveFailure::TestUnanswered)->withCategory($this->category());
    }

    public function installedUrl(Connection $connection, string $name): Result
    {
        $context = $this->contextFactory->fromConnection($connection);
        if ($context === null) {
            return Result::successWithString('', LogText::name($connection->name) . ' has no address to ask.', LogLevel::Debug);
        }
        $existing = $this->findWebhook($connection, $context, $name);
        if ($existing->isFailure()) {
            return $existing;
        }
        $url = self::urlOf($existing->getValue());

        return Result::successWithString($url, $url === '' ? LogText::name($connection->name) . ' holds no webhook named ' . LogText::name($name) . '.' : LogText::name($connection->name) . ' calls ' . UrlRedactor::origin($url) . '.', LogLevel::Debug);
    }

    public function webhooks(Connection $connection): Result
    {
        $context = $this->contextFactory->fromConnection($connection);
        if ($context === null) {
            return Result::invalidArgumentFailure(LogText::name($connection->name) . ' has no address to ask.', LogLevel::Notice)->withCategory($this->category());
        }
        $listed = $this->listWebhooks($connection, $context);
        if ($listed->isFailure()) {
            return $listed;
        }
        $webhooks = [];
        foreach ($listed->getValue() as $notification) {
            $webhooks[] = ['id' => Cast::toInt($notification['id'] ?? 0), 'name' => Cast::toString($notification['name'] ?? ''), 'url' => self::urlOf($notification)];
        }

        return Result::successWithArray($webhooks, sprintf('%s holds %d webhooks.', LogText::name($connection->name), count($webhooks)), LogLevel::Debug);
    }

    public function remove(Connection $connection, int $id, string $name): Result
    {
        $context = $this->contextFactory->fromConnection($connection);
        if ($context === null || $id <= 0) {
            return Result::invalidArgumentFailure(LogText::name($connection->name) . ' has no address to ask.', LogLevel::Notice)->withCategory($this->category());
        }
        $response = $this->send($context, 'DELETE', '/notification/' . $id);
        // A webhook that is gone already is what the removal asked for.
        if ($response['ok'] || $response['status'] === 404) {
            return Result::success(sprintf('Removed the webhook "%s" from %s.', LogText::name($name), LogText::name($connection->name)))->withCategory($this->category());
        }

        return $this->appFailure($connection, $context, $response, 'remove the webhook "' . $name . '"', 'DELETE', '/notification/' . $id);
    }

    /**
     * The Webhook connection named `$name`, or an empty array when the app holds none.
     *
     * @return Result<array<string, mixed>>
     */
    private function findWebhook(Connection $connection, ServarrContext $context, string $name): Result
    {
        $listed = $this->listWebhooks($connection, $context);
        if ($listed->isFailure()) {
            return $listed;
        }
        foreach ($listed->getValue() as $notification) {
            if (strcasecmp(Cast::toString($notification['name'] ?? ''), $name) === 0) {
                return Result::successWithArray($notification, 'Found the webhook.', LogLevel::Debug);
            }
        }

        return Result::successWithArray([], 'No webhook of that name.', LogLevel::Debug);
    }

    /**
     * Every Webhook connection the app holds, as the app lists it.
     *
     * @return Result<list<array<string, mixed>>>
     */
    private function listWebhooks(Connection $connection, ServarrContext $context): Result
    {
        $response = $this->send($context, 'GET', '/notification');
        if (!$response['ok']) {
            return $this->appFailure($connection, $context, $response, 'list its connections', 'GET', '/notification');
        }
        // An answer that is no list says nothing of the webhooks there, and a second one would be added.
        if (!AbstractServarrClient::isJsonList($response['body'])) {
            return Result::dependencyFailure(sprintf('%s did not list its connections, so no webhook was added or changed.', LogText::name($connection->name)), LogLevel::Warning)
                ->withCategory($this->category());
        }
        $webhooks = [];
        foreach (Cast::toList(Json::decodeArrayOrEmpty($response['body'])) as $notification) {
            $notification = Cast::toStringKeyedArray($notification);
            if (Cast::toString($notification['implementation'] ?? '') === self::IMPLEMENTATION) {
                $webhooks[] = $notification;
            }
        }

        return Result::successWithArray($webhooks, 'Listed the webhooks.', LogLevel::Debug);
    }

    /**
     * The URL a Webhook connection calls, from its `url` field.
     *
     * @param array<string, mixed> $notification
     */
    private static function urlOf(array $notification): string
    {
        foreach (Cast::toList($notification['fields'] ?? []) as $field) {
            $field = Cast::toStringKeyedArray($field);
            if (Cast::toString($field['name'] ?? '') === 'url') {
                return Cast::toString($field['value'] ?? '');
            }
        }

        return '';
    }

    /**
     * The Webhook body from the app's own template: the URL, POST, the token as Basic
     * credentials, and {@see CHECKED}'s events on. An existing webhook keeps its id, its tags, and
     * the events the user checked in it, except the rename event, which follows the webhook's
     * `renames`, so a task trigger's webhook added with it checked loses it at the next add.
     *
     * @param array<string, mixed>|null $existing
     * @return Result<array<string, mixed>>
     */
    private function body(ServarrContext $context, MediaManagerWebhook $webhook, ?array $existing): Result
    {
        $response = $this->send($context, 'GET', '/notification/schema');
        $template = null;
        foreach ($response['ok'] ? Cast::toList(Json::decodeArrayOrEmpty($response['body'])) : [] as $candidate) {
            $candidate = Cast::toStringKeyedArray($candidate);
            if (Cast::toString($candidate['implementation'] ?? '') === self::IMPLEMENTATION) {
                $template = $candidate;
                break;
            }
        }
        if ($template === null) {
            return Result::dependencyFailure(LogText::name($context->getConnectionName()) . ' offers no Webhook connection to add.', LogLevel::Warning)->withCategory($this->category());
        }

        $checked = self::CHECKED[$context->getType()] ?? [];
        $body = $template;
        unset($body['presets']);
        foreach ($body as $key => $value) {
            if ($key === self::RENAME && is_bool($value)) {
                $body[$key] = $webhook->renames;
            } elseif (is_bool($value) && (str_starts_with($key, 'on') || $key === self::HEALTH_WARNINGS)) {
                $body[$key] = isset($checked[$key]) || ($existing[$key] ?? false) === true;
            }
        }
        $body['name'] = $webhook->name;
        $body['enable'] = true;
        $values = ['url' => $webhook->url, 'method' => self::METHOD_POST, 'username' => MediaManagerWebhook::USERNAME, 'password' => $webhook->token];
        $fields = [];
        foreach (Cast::toList($template['fields'] ?? []) as $field) {
            $field = Cast::toStringKeyedArray($field);
            $fieldName = Cast::toString($field['name'] ?? '');
            if (array_key_exists($fieldName, $values)) {
                $field['value'] = $values[$fieldName];
            }
            $fields[] = $field;
        }
        $body['fields'] = $fields;
        if ($existing !== null) {
            $body['id'] = Cast::toInt($existing['id'] ?? 0);
            $body['tags'] = Cast::toList($existing['tags'] ?? []);
        }

        return Result::successWithArray($body, 'Built the webhook body.', LogLevel::Debug);
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array{ok: bool, status: int, body: string, error: ?string, errno: int, content_type: string, headers?: array<string, string>}
     */
    private function send(ServarrContext $context, string $method, string $path, ?array $body = null): array
    {
        $read = in_array($method, ['GET', 'DELETE'], true);
        $headers = ['X-Api-Key: ' . $context->getApiKey(), 'Accept: application/json'];
        // The one line about a request nothing answered is written below, so the HTTP client writes none.
        $response = $this->httpClient->request(
            $method,
            $context->getApiPrefix() . $path,
            $headers,
            $body,
            // A read or a removal answers at once, and the page waits for it. Only a write sends the test.
            $read
                ? ['connect_timeout' => SettingsRegistry::INTERACTIVE_PROBE_CONNECT_TIMEOUT_SECONDS, 'timeout' => SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS, 'log_failure' => false]
                : ['connect_timeout' => SettingsRegistry::INTERACTIVE_PROBE_CONNECT_TIMEOUT_SECONDS, 'timeout' => SettingsRegistry::SERVARR_WEBHOOK_TEST_TIMEOUT_SECONDS, 'log_failure' => false],
        );
        // A write that outlasts its wait is the app waiting on the webhook's address for its test,
        // which the caller words, so only a request the app itself did not answer is its line.
        if ($response['status'] === 0 && ($read || $response['errno'] !== CURLE_OPERATION_TIMEDOUT)) {
            ConnectionFailure::logFor($this->logger, $response, $context->label(), $method, $context->getApiPrefix() . $path, $headers, $this->category());
        }

        return $response;
    }

    /**
     * The reasons a 400 lists, joined, without the words the apps put before them.
     *
     * @param array<array-key, mixed> $decoded
     */
    private function reason(array $decoded): string
    {
        $reasons = [];
        foreach (array_is_list($decoded) ? $decoded : [$decoded] as $entry) {
            $entry = Cast::toStringKeyedArray($entry);
            $message = trim(Cast::toString($entry['errorMessage'] ?? $entry['message'] ?? ''));
            if ($message !== '' && !in_array($message, $reasons, true)) {
                $reasons[] = $this->stripPrefixes($message);
            }
        }

        return $reasons === [] ? 'The media manager gave no reason.' : implode(' ', $reasons);
    }

    /**
     * Whether a 400 reports the test message itself failing, which the apps name with one of
     * {@see REASON_PREFIXES}, rather than a field they refused before sending anything.
     *
     * @param array<array-key, mixed> $decoded
     */
    private function sentTest(array $decoded): bool
    {
        foreach (array_is_list($decoded) ? $decoded : [$decoded] as $entry) {
            $entry = Cast::toStringKeyedArray($entry);
            $message = trim(Cast::toString($entry['errorMessage'] ?? $entry['message'] ?? ''));
            foreach (self::REASON_PREFIXES as $prefix) {
                if (str_starts_with($message, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a 500 says that the app's test reached nothing, rather than an error of the app itself
     * such as a locked database. The app names a failed test with the words of
     * {@see REASON_PREFIXES}, or names .NET's exception of a failed request in `description`, as
     * Sonarr 4 does for a refused connection, or gives no description and the message of one.
     *
     * @param array<array-key, mixed> $decoded
     */
    private static function testReachedNothing(array $decoded): bool
    {
        $message = Cast::toString($decoded['message'] ?? '');
        foreach (self::REASON_PREFIXES as $prefix) {
            if (str_starts_with($message, $prefix)) {
                return true;
            }
        }
        $description = Cast::toString($decoded['description'] ?? '');
        if ($description !== '') {
            return preg_match('/\b(HttpRequestException|SocketException|WebException|TaskCanceledException|TimeoutException|AuthenticationException)\b/', $description) === 1;
        }

        return preg_match(self::FAILED_REQUEST_MESSAGES, $message) === 1;
    }

    private function stripPrefixes(string $message): string
    {
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach (self::REASON_PREFIXES as $prefix) {
                if (str_starts_with($message, $prefix)) {
                    $message = substr($message, strlen($prefix));
                    $changed = true;
                }
            }
        }

        return trim($message);
    }

    /**
     * The failure for an app that could not be asked: no answer, a refused key, or an
     * unexpected status.
     *
     * @param array{ok: bool, status: int, body: string, error: ?string, errno: int, content_type: string, headers?: array<string, string>} $response
     * @return Result<never>
     */
    private function appFailure(Connection $connection, ServarrContext $context, array $response, string $doing, string $method, string $path): Result
    {
        $why = match (true) {
            $response['status'] === 401 => 'it refused the API key',
            $response['status'] === 0 => 'it did not answer',
            default => 'it answered HTTP ' . $response['status'],
        };
        // A request nothing answered wrote its line when it was sent, and an answer that failed
        // writes the one ConnectionFailure line here.
        if ($response['status'] !== 0) {
            ConnectionFailure::logFor($this->logger, $response, $connection->name, $method, $context->getApiPrefix() . $path, ['X-Api-Key: ' . $context->getApiKey(), 'Accept: application/json'], $this->category());
        }

        return Result::dependencyFailure(sprintf('Tabularr could not ask %s to %s, because %s.', LogText::name($connection->name), $doing, $why), LogLevel::Notice)
            ->withCategory($this->category());
    }

    private function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
