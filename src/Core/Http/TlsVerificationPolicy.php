<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Config\Config;
use App\Core\Net\AsciiHostUrl;
use App\Core\Net\IpRange;

/**
 * Decides how strictly an outbound HTTPS certificate is validated.
 *
 * It is Sonarr's "Certificate Validation" setting applied to the addresses a user types, such
 * as a Servarr, Plex or Lidarr connection or a self-hosted notification server. The three
 * levels match Sonarr's:
 *
 *  - `enabled`, the default, verifies everything. It is cURL's own default.
 *  - `disabled_for_local_addresses` skips verification for hosts on the LAN, where a
 *    self-signed certificate on `https://192.168.1.4:32400` is the normal case and no
 *    public CA can vouch for it.
 *  - `disabled` never verifies. It exists for parity, and the UI says what it costs.
 *
 * The fixed internet services in {@see self::ALWAYS_VERIFIED_DOMAINS} are verified at every
 * level, because each carries an account token and none ever presents a self-signed
 * certificate.
 *
 * The local-address decision reuses {@see IpRange}, the authority the inbound auth gate
 * also uses, so "local" means one thing in this codebase rather than two.
 *
 * Hostnames are not resolved, and only a literal IP host counts as local. A DNS lookup per
 * request would be a latency and failure mode of its own, and a name that resolves to a
 * private address today can resolve elsewhere tomorrow, which makes trusting the resolution
 * a rebinding hazard.
 */
class TlsVerificationPolicy
{
    public const string ENABLED = 'enabled';
    public const string DISABLED_FOR_LOCAL = 'disabled_for_local_addresses';
    public const string DISABLED = 'disabled';

    /**
     * The fixed internet services the app calls, matched with their subdomains.
     *
     * A connection type's fixed base URL outside it fails `ConnectionTypes::install()`, and
     * `TlsVerificationPolicyTest` holds the artwork hosts to it.
     *
     * @var list<string>
     */
    public const array ALWAYS_VERIFIED_DOMAINS = [
        'plex.tv',
        'themoviedb.org',
        'tmdb.org',
        'thetvdb.com',
        'discord.com',
        'discordapp.com',
        'ntfy.sh',
    ];

    public function __construct(private readonly Config $config) {}

    /**
     * Whether the certificate for this URL is verified.
     *
     * Anything not recognizably relaxable verifies. An unparseable URL, an unknown setting
     * value, a fixed internet service and a hostname rather than a literal IP all end at
     * "verify", because the failure that matters is accepting a forged certificate.
     */
    public function shouldVerify(string $url): bool
    {
        $setting = strtolower(trim($this->config->getSecurityCertificateValidation()));
        if ($setting !== self::DISABLED && $setting !== self::DISABLED_FOR_LOCAL) {
            return true;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (is_string($host) && self::isAlwaysVerified($host)) {
            return true;
        }

        if ($setting === self::DISABLED) {
            return false;
        }

        if (!is_string($host) || $host === '') {
            return true;
        }

        // Literal IPs only. The class docblock says why names are not resolved.
        return !IpRange::isLocal($host);
    }

    /**
     * Whether the host is one of the fixed internet services or a subdomain of one, read as
     * the name curl looks up, so a percent-encoded or Unicode spelling of one counts as it.
     */
    public static function isAlwaysVerified(string $host): bool
    {
        $host = AsciiHostUrl::lookupName($host);
        foreach (self::ALWAYS_VERIFIED_DOMAINS as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }

        return false;
    }
}
