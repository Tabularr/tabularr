<?php

declare(strict_types=1);

namespace App\MetadataProvider\Details;

/**
 * A site a title's links name, which is one column of `metadataprovider_links`, so the enum's
 * value is that column's name.
 *
 * TMDB gives a Facebook, Instagram, or Twitter account as a bare name in `external_ids`, and
 * TheTVDB gives the official site and the social pages in `remoteIds`, sometimes as a whole
 * address and sometimes as a bare name. {@see link()} turns either into the page's address, so
 * a column of either provider holds addresses a person can open.
 */
enum LinkSite: string
{
    case OfficialSite = 'official_site';
    case Facebook = 'facebook';
    case Instagram = 'instagram';
    case Twitter = 'twitter';
    case YouTube = 'youtube';
    case Reddit = 'reddit';
    case TikTok = 'tiktok';

    /** The address a bare account name is put after, or '' for a site that has no accounts. */
    private function accountBase(): string
    {
        return match ($this) {
            self::OfficialSite => '',
            self::Facebook     => 'https://www.facebook.com/',
            self::Instagram    => 'https://www.instagram.com/',
            self::Twitter      => 'https://x.com/',
            self::YouTube      => 'https://www.youtube.com/',
            self::Reddit       => 'https://www.reddit.com/r/',
            self::TikTok       => 'https://www.tiktok.com/@',
        };
    }

    /** The column's name a person reads. */
    public function label(): string
    {
        return match ($this) {
            self::OfficialSite => 'Official Site',
            self::Facebook     => 'Facebook',
            self::Instagram    => 'Instagram',
            self::Twitter      => 'X (Twitter)',
            self::YouTube      => 'YouTube',
            self::Reddit       => 'Reddit',
            self::TikTok       => 'TikTok',
        };
    }

    /**
     * The site a TheTVDB `remoteIds` source names, by its `sourceName`, or null for a source that
     * is no site of this list, such as IMDB or EIDR. TheTVDB names X "X (Twitter)" and YouTube
     * "Youtube", and the older names stay accepted.
     */
    public static function fromTvdbSource(string $sourceName): ?self
    {
        return match (strtolower(trim($sourceName))) {
            'official website', 'official site' => self::OfficialSite,
            'facebook'                          => self::Facebook,
            'instagram'                         => self::Instagram,
            'x (twitter)', 'twitter', 'x'       => self::Twitter,
            'youtube'                           => self::YouTube,
            'reddit'                            => self::Reddit,
            'tiktok'                            => self::TikTok,
            default                             => null,
        };
    }

    /**
     * The address of the page the provider's value names, or '' when the value is neither an http
     * or https address nor an account name the site's own address can take. An address is kept as
     * the provider gave it, and an account name is put after the site's address, so `GameOfThrones`
     * on Facebook becomes `https://www.facebook.com/GameOfThrones`. A YouTube handle keeps its `@`,
     * because `youtube.com/@name` is the handle's page and `youtube.com/name` is another address,
     * while every other site's account name drops it.
     */
    public function link(string $value): string
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > 500) {
            return '';
        }
        if (preg_match('~^https?://[^\s"<>]+$~i', $value) === 1) {
            return $value;
        }
        $base = $this->accountBase();
        $name = $this === self::YouTube ? $value : ltrim($value, '@');

        return $base !== '' && preg_match('~^@?[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$~', $name) === 1 ? $base . $name : '';
    }
}
