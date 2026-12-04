<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * The metadata provider keys this build carries, sent by a connection that holds no key of
 * its own.
 *
 * Both constants are empty in the repository, the arrangement `AppVersion::BUILD` uses. Every
 * packaging script writes them into its staged copy through `deploy/stamp-provider-keys.php`,
 * from the key file `TABULARR_PROVIDER_KEYS` names, and refuses to build without both unless
 * it is asked for a package without the keys. `ProviderKeyStampTest` fails when a key is
 * committed. A checkout and such a package carry no key, and their provider connections ask
 * for the user's own.
 */
final class ProviderProjectKeys
{
    /** The TMDB read access token, sent as a bearer header. */
    public const string THEMOVIEDB = '';

    /** The TheTVDB project key, which the TheTVDB adapter sends to log in. */
    public const string THETVDB = '';

    /**
     * The stamped TMDB key, or an empty string in a checkout or a package built without it.
     *
     * A method rather than the constant, because PHPStan folds the constant to its committed
     * empty literal and reports every comparison with it as always true.
     */
    public static function theMovieDb(): string
    {
        return self::THEMOVIEDB;
    }

    /** The stamped TheTVDB key, or an empty string in a checkout or a package built without it. */
    public static function theTvdb(): string
    {
        return self::THETVDB;
    }
}
