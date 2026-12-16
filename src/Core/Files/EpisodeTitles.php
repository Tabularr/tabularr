<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The titles of the episodes of a file of two or more episodes, as a rename that writes its name
 * knows them, so Long Name Handling can cut the name where one title ends as Sonarr does, even
 * when a title holds the joiner itself, as `Pride and Prejudice` holds ` and `.
 *
 * `$titles` are the titles `{Episode Title}` joins with ` + `, and `$cleanTitles` the ones
 * `{Episode CleanTitle}` joins with ` and `, each in the episodes' order.
 */
final readonly class EpisodeTitles
{
    /**
     * @param list<string> $titles
     * @param list<string> $cleanTitles
     */
    public function __construct(
        public array $titles,
        public array $cleanTitles,
    ) {}

    /**
     * The titles and their joiner as they stand joined in `$text`, the last place they stand when
     * they stand more than once, or null when `$text` holds neither list joined. Each list holds
     * two titles or more, because the name of one episode joins nothing.
     *
     * @return array{offset: int, titles: list<string>, joiner: string}|null
     */
    public function joinedIn(string $text): ?array
    {
        $found = null;
        foreach ([[$this->titles, ' + '], [$this->cleanTitles, ' and ']] as [$titles, $joiner]) {
            if (count($titles) < 2 || in_array('', $titles, true)) {
                continue;
            }
            $offset = strrpos($text, implode($joiner, $titles));
            if ($offset !== false && ($found === null || $offset > $found['offset'])) {
                $found = ['offset' => $offset, 'titles' => $titles, 'joiner' => $joiner];
            }
        }

        return $found;
    }
}
