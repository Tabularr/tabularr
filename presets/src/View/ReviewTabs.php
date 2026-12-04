<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Reviews\ReviewList;

/**
 * The tabs above every page of the review.
 */
final readonly class ReviewTabs
{
    public const string REPORTS = '/review/reports';
    public const string COLLECTIONS = '/review/collections';
    public const string RATINGS = '/review/ratings';
    public const string PEOPLE = '/review/people';
    public const string LOG = '/review/log';
    public const string RELEASE = '/review/release';

    /**
     * @param string $path    The tab shown.
     * @param int    $waiting How many versions wait.
     * @param int    $behind  How many presets the upload's release takes otherwise than as they were, and has not seen.
     * @param int    $reported How many presets have open reports.
     * @param int    $bursts  How many bursts of ratings the last night listed.
     * @param int    $collections How many collections wait.
     */
    public function __construct(
        private string $path,
        private int $waiting,
        private int $behind,
        private int $reported = 0,
        private int $bursts = 0,
        private int $collections = 0,
    ) {}

    /**
     * @return list<array{url: string, label: string, count: int, current: bool}>
     */
    public function links(): array
    {
        $links = [];
        foreach (ReviewList::cases() as $list) {
            $links[] = $this->link(self::url($list), $list->label(), $list === ReviewList::Waiting ? $this->waiting : 0);
            if ($list === ReviewList::Waiting) {
                $links[] = $this->link(self::REPORTS, 'Reports', $this->reported);
                $links[] = $this->link(self::COLLECTIONS, 'Collections', $this->collections);
            }
        }

        return [...$links, $this->link(self::RATINGS, 'Ratings', $this->bursts), $this->link(self::PEOPLE, 'People'), $this->link(self::RELEASE, 'New release', $this->behind), $this->link(self::LOG, 'Log')];
    }

    public static function url(ReviewList $list): string
    {
        return '/review' . ($list === ReviewList::Waiting ? '' : '/' . $list->value);
    }

    /**
     * @return array{url: string, label: string, count: int, current: bool}
     */
    private function link(string $url, string $label, int $count = 0): array
    {
        return ['url' => $url, 'label' => $label, 'count' => $count, 'current' => $this->path === $url];
    }
}
