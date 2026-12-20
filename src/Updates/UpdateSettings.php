<?php

declare(strict_types=1);

namespace App\Updates;

use App\Config\Config;
use App\Core\AppVersion;

/**
 * The configured values the update feature reads, in one place.
 *
 * Each of these keys has a way of being read wrongly, and every one of those ways fails
 * without saying so.
 *
 * `updates.feed_url` is `store=file`, so it must be read with `fileSettingString()`.
 * `settingString()` on a store=file key returns the registry default whatever config.json
 * holds.
 *
 * `updates.channel` is `store=db`, so it must be read with `settingString()`.
 *
 * An empty channel does not mean no channel. It means whatever channel this build is on. An
 * empty feed URL does not mean no feed either, as {@see feedUrl()} says.
 *
 * There is no key for whether the daily check runs. The check is a system schedule and
 * Settings, Schedules owns whether it runs.
 *
 * A caller asks this class rather than remembering which of those applies where.
 */
final readonly class UpdateSettings
{
    /** The `updates.feed_url` value that stops every check, the Check Now button's included. */
    public const string OFF = 'off';

    /**
     * @param bool|null $packaged Whether this is a packaged build, or null to ask
     *                            {@see AppVersion::isPackaged()}, which no test run is.
     */
    public function __construct(
        private Config $config,
        private ?bool $packaged = null,
    ) {}

    /**
     * The release feed, or `''` when this installation asks no feed.
     *
     * | `updates.feed_url` | A packaged build | Any other tree |
     * |---|---|---|
     * | Empty or missing | {@see AppVersion::UPDATE_FEED_URL} | No feed |
     * | `off` | No feed | No feed |
     * | A URL | That URL | That URL |
     *
     * The default follows the build rather than sitting in the registry row, because a
     * checkout and a test run must not ask the project's feed.
     */
    public function feedUrl(): string
    {
        if ($this->isTurnedOff()) {
            return '';
        }

        $configured = $this->configuredFeed();
        if ($configured !== '') {
            return $configured;
        }

        return $this->packaged ?? AppVersion::isPackaged() ? AppVersion::UPDATE_FEED_URL : '';
    }

    /** The host the feed is asked at, or `''` when there is no feed or no host in its URL. */
    public function feedHost(): string
    {
        $host = parse_url($this->feedUrl(), PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    /** Whether config.json says `off`, rather than this build having no feed of its own. */
    public function isTurnedOff(): bool
    {
        return strtolower($this->configuredFeed()) === self::OFF;
    }

    public function isConfigured(): bool
    {
        return $this->feedUrl() !== '';
    }

    /**
     * The channel this installation follows.
     *
     * An unset preference means the channel this build is on, which is the answer that
     * keeps working when `beta` is dropped at 1.0. At that point an install pinned to a
     * literal `beta` follows a key the feed no longer publishes, and updates stop with no
     * error anywhere.
     */
    public function channel(): string
    {
        return $this->pin() !== '' ? $this->pin() : AppVersion::channelKey();
    }

    /**
     * The stored pin itself, where `''` means whatever channel this build is on.
     *
     * It is distinct from {@see channel()} on purpose. The settings control has to show
     * which of the two the user chose, and `channel()` has collapsed them. A picker seeded
     * from `channel()` would show `beta` selected on every unpinned install and turn the
     * next save into a real pin nobody asked for.
     */
    public function pin(): string
    {
        return trim($this->config->settingString('updates.channel'));
    }

    /**
     * The options the channel picker offers, in display order.
     *
     * The list comes from the app rather than from the feed. The feed's channel list is
     * only knowable after a successful fetch and nothing persists it, so a picker built
     * from it would be empty on a machine that has never checked, or after an outage, which
     * is when someone goes looking for it. It offers this build's own channel,
     * {@see AppVersion::channelKey()}, and no other, because one channel is published until
     * 1.0, so a beta build offers no Stable, which would publish nothing and leave the install
     * hearing of no update. That method answers {@see AppVersion::STABLE_CHANNEL} once
     * {@see AppVersion::CHANNEL} is emptied at 1.0, so a stable build offers Stable. Neither
     * is restated here.
     *
     * The empty option stays first and stays the recommended one, for the reason the
     * registry row gives. Its label is the name Automatic alone, and the channel it follows
     * goes on the option's second line, because an option's name carries no explanation. Every
     * other option says on its second line what it follows too, because a menu describes every
     * option or none. A
     * literal pin is a second copy of the channel to forget at 1.0, and an install pinned to a
     * channel the feed stopped publishing goes quiet with no error anywhere.
     *
     * A pin that is neither, meaning someone following a channel this build has no name
     * for, is appended rather than dropped, so opening the page cannot offer to replace a
     * deliberate choice with something else.
     *
     * @return list<array{value: string, label: string, description: string}>
     */
    public function channelChoices(): array
    {
        return self::choicesFor(AppVersion::channelKey(), $this->pin());
    }

    /**
     * The options {@see channelChoices()} offers for a build of the channel `$own` with the pin
     * `$pin`, apart so a test can ask for a beta build's list, which a repository whose version
     * constants are empty never builds.
     *
     * @return list<array{value: string, label: string, description: string}>
     */
    public static function choicesFor(string $own, string $pin): array
    {
        $choices = [
            ['value' => '', 'label' => 'Automatic', 'description' => sprintf('Follows the %s channel, which this build of Tabularr came from.', ucfirst($own))],
            ['value' => $own, 'label' => ucfirst($own), 'description' => sprintf('Follows the %s channel by its name, even after this build of Tabularr stops coming from it.', ucfirst($own))],
        ];

        if ($pin !== '' && !in_array($pin, array_column($choices, 'value'), true)) {
            $choices[] = ['value' => $pin, 'label' => ucfirst($pin), 'description' => sprintf('Follows the %s channel, which this build of Tabularr has no name for.', ucfirst($pin))];
        }

        return $choices;
    }

    private function configuredFeed(): string
    {
        return trim($this->config->fileSettingString('updates.feed_url'));
    }
}
