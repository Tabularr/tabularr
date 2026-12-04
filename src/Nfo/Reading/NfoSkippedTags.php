<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

use App\Core\Utils\VisibleText;

/**
 * Counts the tags the reader passes over, by name, so a tag worth keeping is found by evidence.
 * The tags the app has no use for are not counted.
 */
final class NfoSkippedTags
{
    /** Kodi's own state, images, and file facts, and what no page of the app shows. */
    private const array UNCOUNTED = [
        'album', 'art', 'basepath', 'bookmarks', 'code', 'countrycode', 'crc32', 'criticrating', 'customrating',
        'dateadded', 'enddate', 'epbookmark', 'episodeguide', 'fanart', 'file', 'fileinfo', 'language',
        'lastplayed', 'path', 'playcount', 'playlist', 'rating', 'resume', 'scrapedmbid', 'showlink', 'showtitle', 'thumb',
        'top250', 'track', 'trailer', 'userrating', 'votes', 'watched',
    ];

    /** @var array<string, int> */
    private array $counts = [];

    public function add(string $name): void
    {
        if (in_array($name, self::UNCOUNTED, true)) {
            return;
        }
        $name = VisibleText::clean(mb_strcut($name, 0, NfoLimits::NAME, 'UTF-8'));
        if ($name === '') {
            return;
        }
        if (isset($this->counts[$name]) || count($this->counts) < NfoLimits::SKIPPED_NAMES) {
            $this->counts[$name] = ($this->counts[$name] ?? 0) + 1;
        }
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        return $this->counts;
    }
}
