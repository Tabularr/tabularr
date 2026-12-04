<?php

declare(strict_types=1);

namespace App\Updates;

use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * Opens the document at the feed's address, or refuses it with the reason a person reads.
 *
 * The document is `{"payload": "<base64>", "signatures": ["<base64>"]}`, and the signatures cover
 * the payload's bytes. It is accepted when a trusted key signed it, that key is not older than the
 * newest one accepted before, and its issue time is not before the newest one accepted from that
 * key. The time is kept per key, so a time far ahead, from a wrong clock or a stolen key, never
 * blocks a feed the next key signs.
 */
final readonly class UpdateFeedVerifier
{
    /** A feed carries one signature, or two while a key is replaced. */
    private const int MAX_SIGNATURES = 4;

    /** Where a version too old to know the keys is updated by hand. */
    private const string RELEASES_URL = AppVersion::REPOSITORY_URL . '/releases';

    public function __construct(private UpdateSigningKeys $signingKeys) {}

    /**
     * @param array<string, string> $accepted The newest issue time accepted from each key, by fingerprint.
     * @return Result<SignedFeed|null>
     */
    public function open(string $document, array $accepted): Result
    {
        if ($this->signingKeys->keys === []) {
            return self::refuse('This build carries no key to check the update feed with, so nothing is offered.');
        }

        /** @var mixed $decoded */
        $decoded = Json::decodeValue(trim($document), $jsonError, true, 8);
        $payload = is_array($decoded) && is_string($decoded['payload'] ?? null) ? base64_decode($decoded['payload'], true) : false;
        $signatures = is_array($decoded) ? self::signatures($decoded['signatures'] ?? null) : [];
        if ($payload === false || $signatures === []) {
            return self::refuse('The update feed is not signed, so nothing it says is used.');
        }

        $known = false;
        $signer = null;
        foreach ($this->signingKeys->keys as $position => $key) {
            foreach ($signatures as $signature) {
                $known = $known || $signature->isBy($key);
                if ($signature->verifies($payload, UpdateSignature::FEED, $key)) {
                    $signer = $position;
                }
            }
        }
        if ($signer === null) {
            return self::refuse($known
                ? 'The update feed does not match its signature, so nothing it says is used.'
                : 'The update feed is signed with a key this version does not know, so nothing it says is used.'
                    . ' Update a version this old by hand, from ' . self::RELEASES_URL . '.');
        }

        foreach ($this->signingKeys->keys as $position => $key) {
            if ($position > $signer && isset($accepted[$key->fingerprint()])) {
                return self::refuse('The update feed is signed with a key that was replaced, so nothing it says is used.');
            }
        }

        return self::notOlder($payload, $this->signingKeys->keys[$signer]->fingerprint(), $accepted);
    }

    /**
     * @param array<string, string> $accepted
     * @return Result<SignedFeed|null>
     */
    private static function notOlder(string $payload, string $fingerprint, array $accepted): Result
    {
        /** @var mixed $list */
        $list = Json::decodeValue($payload, $jsonError, true, 32);
        $issued = is_array($list) && is_string($list['issued'] ?? null) ? $list['issued'] : '';
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $issued) !== 1) {
            return self::refuse('The update feed does not say when it was signed, so nothing it says is used.');
        }

        // The fixed shape sorts as text in the order of time.
        $newest = $accepted[$fingerprint] ?? '';
        if (strcmp($issued, $newest) < 0) {
            return self::refuse('The update feed is older than one this installation already accepted, so nothing it says is used.');
        }

        return Result::successWithObject(
            new SignedFeed($payload, $issued, $fingerprint),
            'The update feed is signed by ' . $fingerprint . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return list<UpdateSignature> */
    private static function signatures(mixed $listed): array
    {
        $signatures = [];
        foreach (is_array($listed) ? array_slice($listed, 0, self::MAX_SIGNATURES) : [] as $text) {
            $signature = is_string($text) ? UpdateSignature::parse($text) : null;
            if ($signature !== null) {
                $signatures[] = $signature;
            }
        }

        return $signatures;
    }

    /**
     * No louder than a notice, because a refused feed is met at every daily check and the health
     * issue stands for as long as it is refused.
     *
     * @return Result<never>
     */
    private static function refuse(string $reason): Result
    {
        return Result::unexpectedValueFailure($reason, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
