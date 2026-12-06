<?php

declare(strict_types=1);

namespace App\Core\Net;

use App\Core\AppVersion;

/**
 * Hides the addresses and names that identify a user in text bound for a log or an event.
 *
 * A log file is what an operator pastes into a bug report, so the line is redacted when it is
 * written, as {@see UrlRedactor} does for credentials. Public IP addresses are masked, public
 * host names become the connection's name or `[host]`, and home folder names become `[user]`.
 * Private addresses, local names and the services the app calls stay readable. An address
 * after a {@see self::KEEP_ADDRESS_AFTER} phrase stays whole, so fail2ban can block it, and
 * {@see redactForSharing()} gives it a stand-in in a file that leaves this machine.
 * Redacting text twice changes nothing. docs/SECURITY.md "Addresses in logs" has the rules.
 */
final class AddressRedactor
{
    /** Starts every failed sign-in line, followed by the client address. */
    public const string FAILED_SIGN_IN_FROM = 'Sign-in failed from ';

    /** Starts every lockout line, followed by the client address. */
    public const string SIGN_IN_LOCKED_FOR = 'Sign-in locked for ';

    /** Starts every refused API request line, followed by the client address. */
    public const string API_TOKEN_REFUSED_FROM = 'API token refused from ';

    public const string HOST_PLACEHOLDER = '[host]';
    public const string USER_PLACEHOLDER = '[user]';
    public const string ID_PLACEHOLDER = '[id]';

    /**
     * Phrases after which an address is written whole, because the address belongs to whoever
     * tried to sign in and a blocklist needs all of it.
     *
     * @var list<string>
     */
    private const array KEEP_ADDRESS_AFTER = [
        self::FAILED_SIGN_IN_FROM,
        self::SIGN_IN_LOCKED_FOR,
        self::API_TOKEN_REFUSED_FROM,
    ];

    /**
     * Name suffixes that only resolve inside a network or are reserved for documentation.
     *
     * @var list<string>
     */
    private const array LOCAL_SUFFIXES = [
        '.local',
        '.lan',
        '.home',
        '.internal',
        '.localdomain',
        '.localhost',
        '.home.arpa',
        '.test',
        '.example',
        '.invalid',
    ];

    /**
     * Public services the app or its connections call, matched with their subdomains.
     *
     * A line naming one of them says nothing about who runs the install, and the name is what
     * makes a failed download or a metadata lookup readable.
     *
     * @var list<string>
     */
    private const array SERVICE_DOMAINS = [
        'example.com',
        'example.net',
        'example.org',
        'github.com',
        'githubusercontent.com',
        'plex.tv',
        'themoviedb.org',
        'tmdb.org',
        'thetvdb.com',
        'tvmaze.com',
        'imdb.com',
        'trakt.tv',
        'fanart.tv',
        'musicbrainz.org',
        'coverartarchive.org',
        'servarr.com',
        'sonarr.tv',
        'radarr.video',
        'lidarr.audio',
        'jellyfin.org',
        'emby.media',
        'mediaarea.net',
        'mkvtoolnix.download',
        'ffmpeg.org',
        'gyan.dev',
        'iconify.design',
        'jsdelivr.net',
        'fedoraproject.org',
        'rpmfusion.org',
        'mdblist.com',
        'letterboxd.com',
        'selfh.st',
        'fontawesome.com',
    ];

    /** A `plex.direct` host, whose first label spells the server's address with dashes. */
    private const string PLEX_DIRECT = '~(?<![\w.-])(\d{1,3}(?:-\d{1,3}){3})\.([0-9a-f]{16,})(\.plex\.direct)(?![\w-])~i';

    /** The host of a URL, plain or JSON-escaped, after any user information. */
    private const string URL_HOST = '~(://|:\x5C/\x5C/)([^\s/@?#\x5C"\'<>]*@)?([a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+)(?![\w-]|\.[\w-])~i';

    /** The server of a UNC path, plain, JSON-escaped or in a long-path prefix. */
    private const string UNC_HOST = '~(?<![\w\x5C/])(\x5C{2}\?\x5CUNC\x5C|//\./UNC/|\x5C{4}|\x5C{2})([a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+)(?=[\x5C/])~i';

    /**
     * A bare host after a phrase that names one, as cURL's errors and the relay warning do. A name
     * with no phrase before it stays, because a file name can look like a host.
     */
    private const string NAMED_HOST = '~(\b(?:resolve(?: host| proxy)?|connect to|connection to|getaddrinfo for|host ?name|this computer itself asked for)(?::| of)?[ \t]+["\']?)([a-z0-9](?:[a-z0-9_-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9_-]*[a-z0-9])?)+)(?![\w-]|\.[\w-])~i';

    /** An IPv4 address, wrapped by {@see afterKeptPhrase()} before use. */
    private const string IPV4 = '(?<![\w.-])(\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3})(?![\w-]|\.\w)';

    /**
     * A run of hex groups and colons that ends on a group or on `::`, validated as IPv6 before it
     * is touched. A colon after it is the sentence's.
     */
    private const string IPV6 = '(?<![\w:.])((?:[0-9a-f]{1,4})?(?::[0-9a-f]{0,4}){2,7})(?<!(?<!:):)(?<!:::)(?!\w|:[0-9a-f:]|\.\d)';

    /** The folder after `C:\Users\` or `C:\Documents and Settings\`, which is the Windows account name. */
    private const string HOME_WINDOWS = '~(?<!\w)([a-z]:(?:\x5C{1,2}|/)(?:Users|Documents and Settings)(?:\x5C{1,2}|/))(?!(?:Public|Default|All Users)(?:[\x5C/"\'\s]|$))([^\x5C/"\'<>:|*?\r\n]+(?=[\x5C/])|[^\x5C/\s"\'<>:|*?]+)~i';

    /** The folder after a NAS's, a Unix host's or WSL's home folders, which is the account name. */
    private const string HOME_UNIX = '~(?<![\w.:])(/(?:(?:export/|usr/|var/)?home|(?:volume\d+|var/services|share|mnt/user)/homes|(?:mnt/[a-z]/)?Users)/)(?!Shared(?:/|$))([^/"\'<>:|*?\r\n]+(?=/)|[^/\s"\'<>:|*?]+)~';

    /** The folder after a server's `homes` share, plain or JSON-escaped, which is the account name. */
    private const string HOME_SHARE = '~(?<![\w\x5C/])((?:\x5C{2}\?\x5CUNC\x5C|//\./UNC/|smb://|\x5C{4}|\x5C{2}|//)(?:[\w.@-]+|\[host\])(?:\x5C{1,2}|/)homes(?:\x5C{1,2}|/))([^\x5C/"\'<>:|*?\r\n]+(?=[\x5C/])|[^\x5C/\s"\'<>:|*?]+)~i';

    public function __construct(
        private readonly ?HostLabelSource $hostLabelSource = null,
    ) {}

    /** Redacts the text, naming the hosts of the configured connections. */
    public function redact(string $text): string
    {
        return self::redactWith($text, $this->hostLabelSource?->hostLabels());
    }

    /** Redacts the text as {@see redact()} does, and gives each public address it would keep its stand-in. */
    public function redactForSharing(string $text, AddressStandIns $standIns): string
    {
        return self::redactWith($text, $this->hostLabelSource?->hostLabels(), $standIns);
    }

    /**
     * A value that is a host, perhaps with a port or a path after it, as a `Host` header or a
     * mount's source is. A public name reads `[host]`, which {@see redact()} shows only where
     * the text around a name says that it is one.
     */
    public static function redactHost(string $value): string
    {
        $redacted = self::redactWith($value);
        return self::replace(
            '~\A((?://)?(?:[^\s/@]+@)?)([a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+)(?=[:/]|\z)~i',
            $redacted,
            static fn(array $m): string => $m[1] . (self::isPublicHost($m[2]) ? self::HOST_PLACEHOLDER : $m[2]),
        );
    }

    /**
     * Redacts the text, naming the given connection hosts, or none. The address of a refused
     * caller stays whole without `$standIns`.
     */
    public static function redactWith(string $text, ?HostLabels $labels = null, ?AddressStandIns $standIns = null): string
    {
        if ($text === '') {
            return $text;
        }
        $text = SecretPath::redact($text);

        $text = self::replace(self::PLEX_DIRECT, $text, static function (array $m): string {
            $dotted = str_replace('-', '.', $m[1]);
            $address = self::isPublicIp($dotted) ? str_replace('.', '-', self::maskIpv4($dotted)) : $m[1];
            return $address . '.' . self::ID_PLACEHOLDER . $m[3];
        });

        $pattern = $labels?->pattern() ?? '';
        if ($pattern !== '' && $labels !== null) {
            $text = self::replace($pattern, $text, static function (array $m) use ($labels): string {
                $port = $m[2] ?? '';
                return $labels->labelFor($m[1], $port !== '' ? (int) $port : null) . ($port !== '' ? ':' . $port : '');
            });
        }

        $text = self::replace(self::URL_HOST, $text, static fn(array $m): string => $m[1] . $m[2]
            . (self::isPublicHost($m[3]) ? self::HOST_PLACEHOLDER : $m[3]));

        $text = self::replace(self::UNC_HOST, $text, static fn(array $m): string => $m[1]
            . (self::isPublicHost($m[2]) ? self::HOST_PLACEHOLDER : $m[2]));

        $text = self::replace(self::NAMED_HOST, $text, static fn(array $m): string => $m[1]
            . (self::isPublicHost($m[2]) && filter_var($m[2], FILTER_VALIDATE_IP) === false ? self::HOST_PLACEHOLDER : $m[2]));

        // Group 1 is the phrase that keeps the address whole, or empty.
        $shown = static fn(string $phrase, string $address, string $mask): string => $phrase . match (true) {
            !self::isPublicIp($address) => $address,
            $phrase === ''              => $mask,
            default                     => $standIns?->of($address) ?? $address,
        };
        $text = self::replace(self::afterKeptPhrase(self::IPV4), $text, static fn(array $m): string => $shown($m[1], $m[2], self::maskIpv4($m[2])));

        $text = self::replace(self::afterKeptPhrase(self::IPV6, 'i'), $text, static function (array $m) use ($shown): string {
            if (filter_var($m[2], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return $m[1] . $m[2];
            }
            $groups = explode(':', $m[2]);

            return $shown($m[1], $m[2], $groups[0] . ':*:*:' . $groups[count($groups) - 1]);
        });

        $text = self::replace(self::HOME_SHARE, $text, static fn(array $m): string => $m[1] . self::USER_PLACEHOLDER);
        $text = self::replace(self::HOME_WINDOWS, $text, static fn(array $m): string => $m[1] . self::USER_PLACEHOLDER);

        return self::replace(self::HOME_UNIX, $text, static fn(array $m): string => $m[1] . self::USER_PLACEHOLDER);
    }

    /**
     * Whether a host name or address identifies its owner outside their own network.
     *
     * A single-label name, a local suffix, a listed service and a private, loopback or
     * link-local address do not.
     */
    public static function isPublicHost(string $host): bool
    {
        $host = strtolower(rtrim(trim($host, '[]'), '.'));
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicIp($host);
        }
        if (!str_contains($host, '.')) {
            return false;
        }
        foreach (self::LOCAL_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }
        foreach ([...self::SERVICE_DOMAINS, self::ownSiteHost()] as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The host of Tabularr's own website, which stays in a line as the services above do, because
     * a link to a guide says nothing about the install. It is read from AppVersion::WEBSITE, the
     * one place the address is written.
     */
    private static function ownSiteHost(): string
    {
        return (string) parse_url(AppVersion::WEBSITE, PHP_URL_HOST);
    }

    private static function isPublicIp(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function maskIpv4(string $address): string
    {
        $octets = explode('.', $address);
        return $octets[0] . '.*.*.' . $octets[3];
    }

    /** Wraps an address pattern so group 1 holds a preceding keep phrase, or nothing. */
    private static function afterKeptPhrase(string $address, string $flags = ''): string
    {
        $phrases = array_map(static fn(string $phrase): string => preg_quote($phrase, '~'), self::KEEP_ADDRESS_AFTER);

        return '~((?:' . implode('|', $phrases) . ')?)' . $address . '~' . $flags;
    }

    /**
     * Runs one replacement, leaving the text unchanged when PCRE fails.
     *
     * An unmatched group in the middle of a match arrives as '', and one at the end is absent.
     *
     * @param \Closure(array<string>): string $replace
     */
    private static function replace(string $pattern, string $text, \Closure $replace): string
    {
        return preg_replace_callback($pattern, $replace, $text) ?? $text;
    }
}
