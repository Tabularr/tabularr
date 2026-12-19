<?php

declare(strict_types=1);

namespace App\Core;

use App\Config\Config;
use App\Core\Utils\NameMark;

/**
 * The address people open the app at, which links sent out of the app start with.
 *
 * The app cannot learn it, because a reverse proxy, a port mapping or a DNS name sits between
 * it and the browser, so the user writes it in {@see KEY} on Settings → General. Blank means
 * unknown, and a link is then left out rather than guessed.
 */
final class AppAddress
{
    /** The setting that holds the address. */
    public const string KEY = 'server.app_address';

    public function __construct(private readonly Config $config) {}

    /**
     * Why a value cannot be stored as the address, or null when it can. Blank is allowed and
     * means unknown.
     */
    public static function problem(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $parts = parse_url($value);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($parts === false || !in_array($scheme, ['http', 'https'], true) || (string) ($parts['host'] ?? '') === '') {
            return NameMark::fromStars('*Tabularr Address* must start with http:// or https:// and name a host.');
        }
        if (isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            return NameMark::fromStars('*Tabularr Address* takes no user name, query, or fragment.');
        }

        return null;
    }

    /** The stored address without its trailing slash, or '' when none is set or it is unusable. */
    public function base(): string
    {
        $value = trim($this->config->fileSettingString(self::KEY));

        return $value === '' || self::problem($value) !== null ? '' : rtrim($value, '/');
    }

    /**
     * The address another app calls Tabularr at: Tabularr Address when it is set, else the address
     * this browser opened Tabularr at, without a trailing slash. A trigger's URL starts with it, so
     * the trigger wizard, its check, and the webhook Tabularr adds for a trigger all name one address.
     *
     * @param string $browserAddress the scheme, host, and port this browser opened Tabularr at
     */
    public function forApps(string $browserAddress): string
    {
        $base = $this->base();

        return $base !== '' ? $base : rtrim(trim($browserAddress), '/');
    }

    /** A link to `$path` in the app, which starts with a slash, or null when no address is set. */
    public function link(string $path): ?string
    {
        $base = $this->base();

        return $base === '' ? null : $base . '/' . ltrim($path, '/');
    }
}
