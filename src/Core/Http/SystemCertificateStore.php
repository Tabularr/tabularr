<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Config\AppDataRoot;
use App\Core\Platform\HostPlatform;

/**
 * Whether an outgoing HTTPS request trusts the operating system's certificate store as well as
 * the bundle that PHP's ini names, and the single authority for that answer.
 *
 * On Windows the ini names the `cacert.pem` that Setup installs beside FrankenPHP, so a request
 * trusted only the authorities in that file. An antivirus program or a company network that
 * inspects encrypted connections puts its own authority into the Windows certificate store and
 * signs each site's certificate with it, so every feed and provider request failed on such a
 * computer, and an authority added to the file by hand was gone after the next Setup. libcurl's
 * `CURLSSLOPT_NATIVE_CA` makes it read the Windows store too, beside the file, so both are
 * trusted and every certificate is still checked. libcurl built with OpenSSL reads the system's
 * store only on Windows, and a Linux or macOS install already trusts its system's authorities
 * through the bundle its package names, so every other system keeps libcurl's default.
 *
 * libcurl reads the store's intermediate authorities as well as its roots, and by default it
 * trusts a chain that ends at any certificate it was given, so a certificate that an intermediate
 * in the store issued passed even when no store held that intermediate's root and Windows itself
 * called the chain partial. `CURLSSLOPT_NO_PARTIALCHAIN` makes every chain end at a root, so an
 * intermediate from the store still completes a chain, as Windows uses it, and stops being an
 * authority of its own.
 *
 * libcurl's read of the store also takes the CA stores, where any program of the same account can
 * put a self-signed certificate without a question, and OpenSSL trusts such a certificate as a root
 * while Windows calls it UntrustedRoot, and no libcurl option changes that. So an installed Tabularr
 * does not let libcurl read the store at all: `deploy\render-php-ini.ps1` writes the shipped
 * bundle and the Windows root stores alone into {@see TRUSTED_ROOTS_FILE} at every start, and the
 * ini names it as `curl.cainfo`. Only where the ini names no such file, such as a checkout or a
 * start whose file could not be written, does libcurl read the store itself.
 *
 * Every cURL handle Tabularr makes sets `CURLOPT_SSL_OPTIONS` from {@see sslOptions()}, which
 * {@see \Tests\Unit\Core\Http\SystemCertificateStoreTest} holds, because a handle without it
 * fails on such a computer while every other request works.
 */
final class SystemCertificateStore
{
    /** The file of trusted roots that `deploy\render-php-ini.ps1` writes beside the ini on Windows. */
    public const string TRUSTED_ROOTS_FILE = AppDataRoot::TRUSTED_ROOTS;

    /**
     * How long, in seconds, a cURL handle that is used for many requests keeps the trusted roots it
     * read, which every such handle sets as `CURLOPT_CA_CACHE_TIMEOUT`. libcurl keeps them for 24
     * hours by default, even after `curl_reset()`, so a root added to or removed from Windows would
     * reach that handle only a day after `deploy\run-app.ps1` wrote it into {@see TRUSTED_ROOTS_FILE}.
     * The value is the supervisor's `$trustedRootsCheckSeconds`, so the handle reads the file again
     * as often as the supervisor writes it.
     *
     * Such a handle is also replaced with a new one once it is this old, and as soon as
     * {@see trustedRootsStamp()} changes, because it keeps its connection to the server and
     * resumes its TLS session, and neither is checked against the trusted roots again, so a server
     * whose root was removed would stay trusted on it.
     */
    public const int CA_CACHE_SECONDS = 60;

    private function __construct() {}

    /**
     * What tells one writing of the file of trusted roots from the next: its size and the times it
     * was modified and created, read from the disk and not from PHP's cache of file details. The
     * supervisor writes the file only when what it holds changed, and moves a new file into its
     * place, so the stamp changes when a root was added to Windows or removed from it, and a
     * handle that compares it before each request replaces itself within moments of the write
     * rather than at its next {@see CA_CACHE_SECONDS}. It is '' where the bundle is no such file,
     * on every system but an installed Windows, so a handle there is replaced by its age alone.
     *
     * @param string|null $caInfo The bundle every handle trusts, and null is the ini's `curl.cainfo`.
     */
    public static function trustedRootsStamp(?string $caInfo = null): string
    {
        $file = $caInfo ?? (string) ini_get('curl.cainfo');
        if (basename(str_replace('\\', '/', $file)) !== self::TRUSTED_ROOTS_FILE) {
            return '';
        }

        clearstatcache(true, $file);
        $stat = is_file($file) ? stat($file) : false;
        if ($stat === false) {
            return 'missing';
        }

        return $stat['size'] . ':' . $stat['mtime'] . ':' . $stat['ctime'];
    }

    /**
     * The `CURLOPT_SSL_OPTIONS` bits for a handle on `$platform`. On Windows they are
     * `CURLSSLOPT_NO_PARTIALCHAIN`, with `CURLSSLOPT_NATIVE_CA` only when `$caInfo` names no file
     * of trusted roots, and everywhere else 0, libcurl's default.
     *
     * @param HostPlatform|null $platform Null is this computer.
     * @param string|null $caInfo The bundle every handle trusts, and null is the ini's `curl.cainfo`.
     */
    public static function sslOptions(?HostPlatform $platform = null, ?string $caInfo = null): int
    {
        if (!($platform ?? HostPlatform::current())->isWindows() || !defined('CURLSSLOPT_NATIVE_CA')) {
            return 0;
        }
        $bundle = str_replace('\\', '/', $caInfo ?? (string) ini_get('curl.cainfo'));

        return basename($bundle) === self::TRUSTED_ROOTS_FILE
            ? CURLSSLOPT_NO_PARTIALCHAIN
            : CURLSSLOPT_NATIVE_CA | CURLSSLOPT_NO_PARTIALCHAIN;
    }
}
