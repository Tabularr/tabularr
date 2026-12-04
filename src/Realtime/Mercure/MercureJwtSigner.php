<?php

declare(strict_types=1);

namespace App\Realtime\Mercure;

use App\Config\Deployment\MercureHubIdentity;
use App\Config\SettingsRegistry;
use App\Core\Utils\Json;

/**
 * The single authority for minting Mercure JWTs.
 *
 * Publishing in {@see MercureTransport}, the subscriptions API in
 * {@see Presence\MercurePresenceClient} and the browser subscriber cookie all mint tokens
 * here. A second copy of a token minter is how a claim shape or a clock-skew allowance
 * drifts apart, so it lives here once, as {@see MercureTopics} does for topics.
 *
 * Each token is a Mercure 1 access token: a `typ: at+jwt` header, the `iss` and `aud` of
 * {@see MercureHubIdentity}, a required `exp`, and one authorization detail granting one
 * action on the given topics. HS256 only, because that is what the Caddyfile's issuer block
 * is configured with. A signer that accepted another algorithm would produce tokens the hub
 * rejects at runtime rather than at review time.
 *
 * Static and dependency-free: a pure function over a key and a grant.
 */
final class MercureJwtSigner
{
    /**
     * Clock-skew allowance on `nbf`. Two seconds is enough for a hub and an app on the
     * same box to disagree without rejecting a freshly minted token.
     */
    private const int NOT_BEFORE_SKEW_SECONDS = 2;

    /**
     * Sign a token granting `publish` on the given topics.
     *
     * @param list<string> $topics `['*']` authorizes every topic.
     */
    public static function signPublisher(#[\SensitiveParameter] string $key, array $topics = ['*'], int $ttlSeconds = SettingsRegistry::MERCURE_JWT_TTL_SECONDS): string
    {
        return self::sign($key, 'publish', $topics, $ttlSeconds);
    }

    /**
     * Sign a token granting `subscribe` on the given topics.
     *
     * @param list<string> $topics `['*']` authorizes every topic.
     */
    public static function signSubscriber(#[\SensitiveParameter] string $key, array $topics = ['*'], int $ttlSeconds = SettingsRegistry::MERCURE_JWT_TTL_SECONDS): string
    {
        return self::sign($key, 'subscribe', $topics, $ttlSeconds);
    }

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Returns '' for a blank key or an empty topic list.
     *
     * Every caller treats an unconfigured key as a reason to skip the feature rather than
     * as an error. The hub refuses a detail with no topics, and an unsigned or refused
     * token would turn that skip into a hub-side 401.
     *
     * @param 'publish'|'subscribe' $action
     * @param list<string> $topics
     */
    private static function sign(#[\SensitiveParameter] string $key, string $action, array $topics, int $ttlSeconds): string
    {
        $key = trim($key);
        if ($key === '' || $topics === []) {
            return '';
        }

        $now = time();
        $headerJson = Json::encodeValue(['typ' => 'at+jwt', 'alg' => 'HS256'], 0);
        $payloadJson = Json::encodeValue([
            'iss'                   => MercureHubIdentity::ISSUER,
            'aud'                   => MercureHubIdentity::RESOURCE_IDENTIFIER,
            'iat'                   => $now,
            'nbf'                   => $now - self::NOT_BEFORE_SKEW_SECONDS,
            'exp'                   => $now + $ttlSeconds,
            'authorization_details' => [[
                'type'    => MercureHubIdentity::AUTHORIZATION_DETAIL_TYPE,
                'actions' => [$action],
                'topics'  => array_map(static fn(string $topic): array => ['match' => $topic], $topics),
            ]],
        ], JSON_UNESCAPED_SLASHES);
        if ($headerJson === null || $payloadJson === null) {
            return '';
        }
        $header = self::base64UrlEncode($headerJson);
        $payload = self::base64UrlEncode($payloadJson);
        $signature = self::base64UrlEncode(hash_hmac('sha256', $header . '.' . $payload, $key, true));

        return $header . '.' . $payload . '.' . $signature;
    }
}
