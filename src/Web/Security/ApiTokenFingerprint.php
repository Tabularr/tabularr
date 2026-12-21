<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\AppDataRoot;

/**
 * The fingerprint a refused API token is counted by, which lets {@see LoginRateLimiter} refuse
 * one stale token without refusing every other caller at its address.
 *
 * The fingerprint is an HMAC of the presented token under a key in the runtime directory, cut to
 * 32 hex characters, so no table or log line holds the token or a plain hash of it that a list of
 * guesses could be checked against, and only this install can tell two fingerprints apart. A key
 * that cannot be had gives no fingerprint, and the limiter then counts the address alone, at the
 * lower count. Losing the key file only starts the counts again.
 */
class ApiTokenFingerprint
{
    /** The file name of the key under the runtime directory. */
    public const string KEY_FILE = AppDataRoot::API_TOKEN_FINGERPRINT_KEY;

    /** What a token's bucket in `login_attempts` starts with, so it never reads as an address. */
    public const string BUCKET_PREFIX = 'token:';

    private readonly RuntimeKeyFile $keyFile;

    public function __construct(string $keyPath)
    {
        $this->keyFile = new RuntimeKeyFile($keyPath);
    }

    /** The bucket a refusal of `$token` is counted in, or '' when there is no token or no key. */
    public function bucketOf(#[\SensitiveParameter] string $token): string
    {
        if ($token === '') {
            return '';
        }
        $key = $this->keyFile->key(true);

        return $key === null ? '' : self::BUCKET_PREFIX . substr(hash_hmac('sha256', 'api-token|' . $token, $key), 0, 32);
    }
}
