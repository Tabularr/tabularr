<?php

declare(strict_types=1);

namespace App\Backup\SettingsBundle;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * Seals a settings bundle with a password and opens a sealed one, the encrypted file that
 * carries secrets to a new installation.
 *
 * The key comes from PBKDF2-HMAC-SHA256 over the password and a random 16-byte salt. Its
 * 64 bytes split into an AES-256-GCM key and a password check value. The file keeps its
 * header in the clear and authenticates it as GCM's associated data, so editing any byte of
 * the header or the ciphertext fails the open.
 *
 * The check value lets the open tell a wrong password from a changed file. It reveals
 * nothing the ciphertext's own tag does not, because both confirm a guess offline.
 *
 * Invariant: the plaintext leaves this class only from an open whose tag verified.
 */
final class SettingsBundleCipher
{
    /** The key in a sealed file that holds its header. */
    public const string ENVELOPE_KEY = 'encryption';

    /** The format name a sealed file declares in its header. */
    public const string FORMAT = 'tabularr-settings-sealed-1';

    /**
     * The fewest characters a sealing password may have.
     *
     * Only a new file is held to it, so a file sealed under an earlier rule still opens.
     */
    public const int PASSWORD_MIN_LENGTH = 12;

    /** PBKDF2 rounds for a new file, OWASP's 2023 figure for HMAC-SHA256. */
    public const int ITERATIONS = 600_000;

    /** The rounds an opened file may ask for, so a hand-edited header cannot pin a worker. */
    private const int MIN_ITERATIONS = 100_000;
    private const int MAX_ITERATIONS = 10_000_000;

    private const string CIPHER = 'aes-256-gcm';
    private const string KDF = 'pbkdf2-sha256';
    private const string CHECK_LABEL = 'tabularr-settings-password-check';
    private const int SALT_BYTES = 16;
    private const int IV_BYTES = 12;
    private const int TAG_BYTES = 16;

    /**
     * Whether a decoded file is a sealed one rather than a plain bundle.
     *
     * @param array<mixed> $payload
     */
    public static function isSealed(array $payload): bool
    {
        return is_array($payload[self::ENVELOPE_KEY] ?? null) && isset($payload['ciphertext']);
    }

    /**
     * When a file was exported. A sealed file answers from its header, which the tag covers,
     * and never from a field beside it that anyone could edit.
     *
     * @param array<mixed> $payload
     */
    public static function exportedAt(array $payload): string
    {
        if (!self::isSealed($payload)) {
            return Cast::toString($payload['exported_at'] ?? '');
        }
        $header = $payload[self::ENVELOPE_KEY];

        return is_array($header) ? Cast::toString($header['exported_at'] ?? '') : '';
    }

    /**
     * The sealed file for a bundle's JSON. `$version` is the format an app must read to open
     * it, so an app older than sealing refuses the file rather than finding nothing in it.
     *
     * @return Result<array<string, mixed>>
     */
    public function seal(#[\SensitiveParameter] string $plaintext, #[\SensitiveParameter] string $password, int $version): Result
    {
        if (mb_strlen($password) < self::PASSWORD_MIN_LENGTH) {
            return Result::invalidArgumentFailure(
                'The password needs at least ' . self::PASSWORD_MIN_LENGTH . ' characters.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if (!function_exists('openssl_encrypt')) {
            return Result::dependencyFailure('This installation cannot encrypt a file, because PHP has no OpenSSL extension.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $salt = random_bytes(self::SALT_BYTES);
        $iv = random_bytes(self::IV_BYTES);
        [$key, $check] = self::derive($password, $salt, self::ITERATIONS);

        // The export time sits in the header rather than beside it, so the date an import
        // report shows is one the tag vouches for.
        $header = [
            'format'      => self::FORMAT,
            'kdf'         => self::KDF,
            'iterations'  => self::ITERATIONS,
            'salt'        => base64_encode($salt),
            'cipher'      => self::CIPHER,
            'iv'          => base64_encode($iv),
            'check'       => base64_encode($check),
            'exported_at' => gmdate(DATE_ATOM),
        ];
        $aad = self::associatedData($version, $header);

        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, self::TAG_BYTES);
        if ($ciphertext === false) {
            return Result::runtimeFailure('The file could not be encrypted.')->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<array<string, mixed>> $result */
        $result = Result::successWithArray([
            'version'          => $version,
            self::ENVELOPE_KEY => $header + ['tag' => base64_encode($tag)],
            'ciphertext'       => base64_encode($ciphertext),
        ], 'Settings file encrypted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * The bundle JSON inside a sealed file. A wrong password and a changed file are separate
     * refusals, each a sentence a person can act on.
     *
     * @param array<string, mixed> $payload
     * @return Result<string>
     */
    public function open(array $payload, #[\SensitiveParameter] string $password): Result
    {
        if ($password === '') {
            return self::refusal('This file is encrypted. Enter the password it was exported with.');
        }
        if (!function_exists('openssl_decrypt')) {
            return Result::dependencyFailure('This installation cannot open an encrypted file, because PHP has no OpenSSL extension.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $header = is_array($payload[self::ENVELOPE_KEY] ?? null) ? $payload[self::ENVELOPE_KEY] : [];
        $read = self::readHeader($header);
        if ($read === null) {
            return self::refusal('This encrypted file was written in a form this version cannot open.');
        }
        $ciphertext = base64_decode(Cast::toString($payload['ciphertext'] ?? ''), true);
        if ($ciphertext === false) {
            return self::tampered();
        }

        [$key, $check] = self::derive($password, $read['salt'], $read['iterations']);
        if (!hash_equals($read['check'], $check)) {
            return self::refusal('The password is wrong. Nothing was imported.');
        }

        $version = Cast::toInt($payload['version'] ?? 0);
        $aad = self::associatedData($version, array_diff_key($header, ['tag' => true]));
        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $read['iv'], $read['tag'], $aad);
        if ($plaintext === false) {
            return self::tampered();
        }

        return Result::successWithString($plaintext, 'Settings file decrypted.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The encryption key and the password check value for a password and salt.
     *
     * @param int<1, max> $iterations
     * @return array{0: string, 1: string}
     */
    private static function derive(#[\SensitiveParameter] string $password, string $salt, int $iterations): array
    {
        $material = hash_pbkdf2('sha256', $password, $salt, $iterations, 64, true);

        return [substr($material, 0, 32), hash_hmac('sha256', self::CHECK_LABEL, substr($material, 32), true)];
    }

    /**
     * The header fields bound to the ciphertext. The version is bound too, so lowering it to
     * slip a file past an older reader fails the open.
     *
     * @param array<mixed> $header
     */
    private static function associatedData(int $version, array $header): string
    {
        ksort($header);

        return Json::encodeValue(['version' => $version, 'header' => $header]) ?? '';
    }

    /**
     * The decoded header, or null when it names another construction or holds a value out
     * of bounds.
     *
     * @param array<mixed> $header
     * @return array{salt: string, iv: string, tag: string, check: string, iterations: int<1, max>}|null
     */
    private static function readHeader(array $header): ?array
    {
        if (($header['format'] ?? null) !== self::FORMAT
            || ($header['kdf'] ?? null) !== self::KDF
            || ($header['cipher'] ?? null) !== self::CIPHER) {
            return null;
        }
        $iterations = $header['iterations'] ?? null;
        if (!is_int($iterations) || $iterations < self::MIN_ITERATIONS || $iterations > self::MAX_ITERATIONS) {
            return null;
        }
        $salt = base64_decode(Cast::toString($header['salt'] ?? ''), true);
        $iv = base64_decode(Cast::toString($header['iv'] ?? ''), true);
        $tag = base64_decode(Cast::toString($header['tag'] ?? ''), true);
        $check = base64_decode(Cast::toString($header['check'] ?? ''), true);
        if ($salt === false || strlen($salt) !== self::SALT_BYTES
            || $iv === false || strlen($iv) !== self::IV_BYTES
            || $tag === false || strlen($tag) !== self::TAG_BYTES
            || $check === false || strlen($check) !== 32) {
            return null;
        }

        return ['salt' => $salt, 'iv' => $iv, 'tag' => $tag, 'check' => $check, 'iterations' => $iterations];
    }

    /** @return Result<string> */
    private static function tampered(): Result
    {
        return self::refusal('This file was changed after it was exported, so it cannot be trusted. Nothing was imported.');
    }

    /** @return Result<string> */
    private static function refusal(string $message): Result
    {
        /** @var Result<string> $result */
        $result = Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }
}
