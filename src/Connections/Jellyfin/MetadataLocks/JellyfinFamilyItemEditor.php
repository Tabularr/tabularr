<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\MetadataLocks;

use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Support\JellyfinFamilyAuth;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionNameAt;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use Closure;
use stdClass;
use Throwable;

/**
 * Reads items of a Jellyfin or Emby server, and changes one by posting the whole item back.
 *
 * `POST /Items/{id}` replaces every field of the item with what the request holds, so a field the
 * request leaves out is emptied. An edit therefore reads the whole item first, with the read that
 * carries every field the update takes, changes only what the caller changes, and posts all of it
 * back. The item is decoded into objects, because an empty object such as `ProviderIds` that came
 * back as an empty list would be refused, and every value the caller does not change, `DisplayOrder`
 * among them, goes back as the server answered it. docs/MEDIA_SERVERS.md "What Jellyfin and Emby do
 * with a lock" has the measurements.
 */
// Not final: JellyfinFamilyMetadataLocksTest drives it through a stub of the HttpClient, and a
// caller's own test may substitute a double for it.
class JellyfinFamilyItemEditor
{
    public function __construct(
        private readonly HttpClient $httpClient,
        private readonly ?ConnectionNameAt $names = null,
    ) {}

    /**
     * The items of these ids, as a listing answers them with these fields. An id the server no
     * longer holds is absent.
     *
     * @param non-empty-list<string> $ids
     * @return Result<list<array<array-key, mixed>>>
     */
    public function items(string $baseUrl, #[\SensitiveParameter] string $token, ?string $userId, array $ids, string $fields): Result
    {
        $query = ['Ids' => implode(',', $ids), 'Fields' => $fields];
        if ($userId !== null && $userId !== '') {
            $query['UserId'] = $userId;
        }
        $read = $this->send('GET', $baseUrl, $token, '/Items?' . http_build_query($query));
        if ($read->isFailure()) {
            return $read;
        }
        $decoded = Json::decodeValue($read->getValue(), $error);
        if ($error !== null || !is_array($decoded)) {
            return Result::invalidJsonFailure('The listing of items did not read as JSON.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $items = [];
        foreach (Cast::toList($decoded['Items'] ?? null) as $item) {
            if (is_array($item)) {
                $items[] = $item;
            }
        }

        return Result::successWithArray($items, '', LogLevel::Debug);
    }

    /**
     * Reads one whole item, lets `$change` change it, and posts it back when `$change` says it
     * changed something. Emby's whole item is the one its user-scoped read answers, and Jellyfin's
     * is the one `/Items/{id}` answers for a user.
     *
     * @param Closure(stdClass): bool $change changes the item in place, and says whether it changed it
     * @return Result<bool> whether the item was posted
     */
    public function edit(string $baseUrl, #[\SensitiveParameter] string $token, bool $emby, string $userId, string $itemId, Closure $change): Result
    {
        if (trim($itemId) === '' || trim($userId) === '') {
            return Result::invalidArgumentFailure('An item is changed only with its ID and a user to read it as.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $path = $emby
            ? '/Users/' . rawurlencode($userId) . '/Items/' . rawurlencode($itemId)
            : '/Items/' . rawurlencode($itemId) . '?userId=' . rawurlencode($userId);
        $read = $this->send('GET', $baseUrl, $token, $path);
        if ($read->isFailure()) {
            return $read;
        }
        $item = Json::decodeValue($read->getValue(), $error, false);
        if ($error !== null || !$item instanceof stdClass || Cast::toString($item->Id ?? '') === '') {
            return Result::invalidJsonFailure('Item ' . $itemId . ' did not read as an item.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if (!$change($item)) {
            return Result::successWithBool(false, '', LogLevel::Debug);
        }
        $body = Json::encodeValue($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if ($body === null) {
            return Result::invalidJsonFailure('Item ' . $itemId . ' could not be written as JSON.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $posted = $this->send('POST', $baseUrl, $token, '/Items/' . rawurlencode($itemId), $body);

        return $posted->isFailure() ? $posted : Result::successWithBool(true, '', LogLevel::Debug);
    }

    /**
     * One request, whose answer's body it returns. Every transport exception ends here as a failure.
     *
     * @return Result<string>
     */
    private function send(string $method, string $baseUrl, #[\SensitiveParameter] string $token, string $path, ?string $body = null): Result
    {
        if (trim($token) === '') {
            return Result::invalidArgumentFailure('Missing API key.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $url = rtrim($baseUrl, '/') . $path;
        try {
            $response = $this->httpClient->request($method, $url, ['Accept: application/json', ...JellyfinFamilyAuth::headers($token)], $body, [
                'connect_timeout' => SettingsRegistry::JELLYFIN_FAMILY_API_CONNECT_TIMEOUT_SECONDS,
                'timeout'         => SettingsRegistry::JELLYFIN_FAMILY_API_FETCH_TIMEOUT_SECONDS,
                'follow_location' => true,
                'log_failure'     => false,
            ]);
        } catch (Throwable $e) {
            return Result::runtimeFailure(
                'Request failed: ' . UrlRedactor::redactHttpMessage($e->getMessage(), $url, JellyfinFamilyAuth::headers($token)),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if ($response['status'] < 200 || $response['status'] >= 300) {
            // The one line about the failed request, which names the connection at the address and
            // redacts the address and the key, as ConnectionFailure::lineFor() does. The HTTP client
            // logs none of its own.
            $line = ConnectionFailure::lineFor($response, $this->names?->nameAt($url, 'The media server') ?? 'The media server', $method, $url, JellyfinFamilyAuth::headers($token));

            return Result::runtimeFailure($line, LogLevel::Warning)
                ->withFailureReason(ConnectionFailure::fromResponse($response) ?? ConnectionFailure::Unreadable)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($response['body'], '', LogLevel::Debug);
    }
}
