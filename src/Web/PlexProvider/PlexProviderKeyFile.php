<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\SecretPath;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * The provider's key, in a 0600 file under the runtime directory that every worker reads.
 *
 * It is a file of its own and no setting, so no settings file, backup, support export, or database
 * holds it, and no import or restore brings an address back that was replaced. A file that cannot
 * be read is no key, and the address then answers nothing.
 */
class PlexProviderKeyFile
{
    /** The file name under the runtime directory. */
    public const string FILE_NAME = AppDataRoot::PLEX_PROVIDER_KEY;

    public function __construct(
        private readonly string $path,
        private readonly PrivateDataFile $privateFile,
    ) {}

    /** The key, or null when there is none. */
    public function read(): ?PlexProviderKey
    {
        $handle = @fopen($this->path, 'rb');
        if ($handle === false) {
            return null;
        }
        flock($handle, LOCK_SH);
        $raw = stream_get_contents($handle);
        fclose($handle);

        return is_string($raw) ? self::keyOf($raw) : null;
    }

    /**
     * The key, made when there is none.
     *
     * @return Result<PlexProviderKey>
     */
    public function readOrMake(): Result
    {
        return $this->change(static fn(?PlexProviderKey $key): PlexProviderKey => $key ?? new PlexProviderKey(self::newSecret(), bin2hex(random_bytes(32))));
    }

    /**
     * A key with a new secret part. The one before stops being the key at once.
     *
     * @return Result<PlexProviderKey>
     */
    public function replace(): Result
    {
        return $this->change(static fn(?PlexProviderKey $key): PlexProviderKey => $key === null
            ? new PlexProviderKey(self::newSecret(), bin2hex(random_bytes(32)))
            : new PlexProviderKey(self::newSecret(), $key->signingKey(), array_slice(
                [['hash' => SecretPath::hash($key->secret), 'identifier' => $key->identifier()], ...$key->replaced],
                0,
                SettingsRegistry::PLEX_PROVIDER_REPLACED_KEPT,
            )));
    }

    /**
     * @param \Closure(?PlexProviderKey): PlexProviderKey $next
     * @return Result<PlexProviderKey>
     */
    private function change(\Closure $next): Result
    {
        if (!is_dir(dirname($this->path))) {
            @mkdir(dirname($this->path), 0700, true);
        }
        $this->privateFile->createEmpty($this->path);
        $handle = @fopen($this->path, 'c+b');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            return Result::fileSystemFailure('The address could not be kept in ' . LogText::path($this->path) . '.')->withCategory(LogCategory::forClass(self::class));
        }
        $this->privateFile->restrict($this->path);
        $before = (string) stream_get_contents($handle);
        $known = self::keyOf($before);
        $key = $next($known);
        if ($key === $known) {
            fclose($handle);

            return Result::successWithObject($key, '', LogLevel::Debug);
        }
        $text = Json::encodeValue(['secret' => $key->secret, 'signing_key' => $key->signingKey(), 'replaced' => $key->replaced]) ?? '';
        $written = $text !== '' && self::put($handle, $text);
        if (!$written) {
            // The key that was there stays the key, because Plex keeps what it signed.
            self::put($handle, $before);
        }
        fclose($handle);

        return $written
            ? Result::successWithObject($key, '', LogLevel::Debug)
            : Result::fileSystemFailure('The address could not be kept in ' . LogText::path($this->path) . '.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes over a file from its start and cuts it to length after, so nothing is lost to a full disk first.
     *
     * @param resource $handle
     */
    private static function put($handle, #[\SensitiveParameter] string $text): bool
    {
        return rewind($handle) && @fwrite($handle, $text) === strlen($text) && @fflush($handle) && ftruncate($handle, strlen($text));
    }

    private static function keyOf(#[\SensitiveParameter] string $raw): ?PlexProviderKey
    {
        $fields = Json::decodeObjectOrEmpty($raw);
        $secret = Cast::toString($fields['secret'] ?? '');
        $signingKey = Cast::toString($fields['signing_key'] ?? '');
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', $secret) !== 1 || strlen($signingKey) !== 64) {
            return null;
        }
        $replaced = [];
        foreach (Cast::toList($fields['replaced'] ?? null) as $former) {
            $former = is_array($former) ? $former : [];
            $hash = Cast::toString($former['hash'] ?? '');
            if (strlen($hash) === 64) {
                $replaced[] = ['hash' => $hash, 'identifier' => Cast::toString($former['identifier'] ?? '')];
            }
        }

        return new PlexProviderKey($secret, $signingKey, $replaced);
    }

    /** 32 random bytes, 43 characters an address takes as they are. */
    private static function newSecret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
