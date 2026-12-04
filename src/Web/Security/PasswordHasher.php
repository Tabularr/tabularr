<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * Hashing and verification for local account passwords.
 *
 * It is thin, and it is the seam the tests need and the one place that holds two rules.
 *
 *  - Verification of an unknown user still costs a hash. {@see verifyAgainstDummy()}
 *    exists so a failed login takes the same visible time whether or not the username
 *    exists. Skipping the hash for an unknown user turns the login form into a username
 *    oracle readable off a stopwatch.
 *  - 72 bytes is bcrypt's ceiling rather than a preference. `password_hash()` with
 *    PASSWORD_DEFAULT ignores everything past it, so a longer passphrase would
 *    authenticate on its truncated prefix. {@see validate()} rejects rather than
 *    truncates, and the UI says why.
 *  - A new password on the shipped list of common passwords is refused, through
 *    {@see CommonPasswords}.
 */
class PasswordHasher
{
    /**
     * A real bcrypt hash, of 32 random bytes that were never recorded, which burns the
     * same CPU on an unknown username as on a known one.
     *
     * It has to be a well-formed hash. `password_verify()` against a malformed string
     * returns in about 0.2 ms where a real one costs about 150 ms, so a placeholder that
     * merely looks hash-shaped turns the login form into a username oracle readable off a
     * stopwatch.
     *
     * It is a literal rather than a per-call `password_hash()`, because hashing on every
     * miss would make a failure slower than a success, which is the same oracle with the
     * sign flipped. If PASSWORD_DEFAULT's cost moves away from 12, regenerate this so the
     * two paths stay comparable.
     */
    private const string DUMMY_HASH = '$2y$12$kA8zajW3B4dEIdQVHSstyOiHJxJJy5BuRpUl5nSYPq7BhqZnwSZB2';

    /** The answer to a new password on the list, for the person who typed it. */
    public const string COMMON_PASSWORD = 'This password is on a list of common passwords that attackers try first. Choose a different one.';

    public function __construct(
        private readonly CommonPasswords $commonPasswords,
    ) {}

    /** Hash a plaintext password for storage. */
    public function hash(#[\SensitiveParameter] string $plaintext): string
    {
        return password_hash($plaintext, PASSWORD_DEFAULT);
    }

    /** Constant-time verification against a stored hash. */
    public function verify(#[\SensitiveParameter] string $plaintext, #[\SensitiveParameter] string $hash): bool
    {
        if ($hash === '') {
            return false;
        }

        return password_verify($plaintext, $hash);
    }

    /**
     * Burns an equivalent hash when there is no account to check against, so the response
     * time does not disclose whether the username exists. It always returns false.
     */
    public function verifyAgainstDummy(#[\SensitiveParameter] string $plaintext): bool
    {
        return password_verify($plaintext, self::DUMMY_HASH);
    }

    /** Whether a stored hash should be re-computed with the current algorithm. */
    public function needsRehash(#[\SensitiveParameter] string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_DEFAULT);
    }

    /**
     * Check a candidate password against the length rules and the list of common passwords.
     *
     * @return Result<null> Failure carries a message written for the user, not the log.
     */
    public function validate(#[\SensitiveParameter] string $plaintext): Result
    {
        $length = strlen($plaintext);

        if ($length < SettingsRegistry::PASSWORD_MIN_LENGTH) {
            return Result::invalidArgumentFailure(
                sprintf('Password must be at least %s characters.', CountFormatter::format(SettingsRegistry::PASSWORD_MIN_LENGTH)),
                LogLevel::Debug,
            );
        }

        if ($length > SettingsRegistry::PASSWORD_MAX_BYTES) {
            return Result::invalidArgumentFailure(
                sprintf(
                    'Password must be %d bytes or fewer, because the hashing algorithm ignores anything beyond that. '
                    . 'An accented letter takes two bytes.',
                    SettingsRegistry::PASSWORD_MAX_BYTES,
                ),
                LogLevel::Debug,
            );
        }

        $listed = $this->commonPasswords->contains($plaintext);
        if ($listed->isFailure()) {
            return Result::fileSystemFailure(ReaderMessage::of($listed))->withCause($listed)->withCategory(LogCategory::forClass(CommonPasswords::class));
        }
        if ($listed->getValue()) {
            return Result::invalidArgumentFailure(self::COMMON_PASSWORD, LogLevel::Debug);
        }

        return Result::success('Password accepted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
