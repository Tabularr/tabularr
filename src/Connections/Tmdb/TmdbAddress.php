<?php

declare(strict_types=1);

namespace App\Connections\Tmdb;

use App\Config\Config;

/**
 * The address TMDB's v3 requests go to: TMDB's own, unless a development install names another
 * in config.json.
 *
 * The other address is for a lab stand-in, which answers a guest that holds no provider key and
 * reaches no TMDB, so a fetch that changes a title's text can be shown there. It counts only
 * while `development_mode` is on, as every developer surface does, and only a person editing
 * config.json sets either key, because every request carries the TMDB key to the address.
 *
 * It is read on every request, so a config.json edit reaches a long-lived worker on its next
 * request, as {@see Config::fileSettingString()} promises.
 */
final readonly class TmdbAddress
{
    /** The config.json key that names the other address, such as `http://192.168.1.50:8099/3`. */
    public const string SETTING = 'development.tmdb_base_url';

    /**
     * @param Config|null $config The install's settings, or null for TMDB's address alone, as a test that sends no real request needs.
     * @param string $tmdbBaseUrl TMDB's own v3 base, which a contract test points at its recordings.
     */
    public function __construct(
        private ?Config $config = null,
        private string $tmdbBaseUrl = TmdbModule::BASE_URL,
    ) {}

    /** The v3 base a request's path follows, with no slash at its end. */
    public function baseUrl(): string
    {
        if ($this->config === null || !$this->config->fileSettingBool('development_mode')) {
            return $this->tmdbBaseUrl;
        }

        $address = rtrim($this->config->fileSettingString(self::SETTING), '/');
        $scheme  = parse_url($address, PHP_URL_SCHEME);
        $host    = parse_url($address, PHP_URL_HOST);

        return in_array($scheme, ['http', 'https'], true) && is_string($host) && $host !== ''
            ? $address
            : $this->tmdbBaseUrl;
    }
}
