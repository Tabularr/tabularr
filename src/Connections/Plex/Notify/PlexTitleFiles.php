<?php

declare(strict_types=1);

namespace App\Connections\Plex\Notify;

use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/** Reads the files Plex lists of one title, a movie's own or every episode's of a show, by its rating key. */
final readonly class PlexTitleFiles
{
    /** How many episodes of a show one read of its files lists. */
    private const int LEAVES_PER_PAGE = 500;

    /**
     * @param string $section the key of the section the title is in, '' where Plex did not say
     * @param list<string> $files every file of every version, as Plex names them
     */
    private function __construct(public string $section, public array $files) {}

    /**
     * The files of the title, or null where Plex holds no such item.
     *
     * @return Result<self|null>
     */
    public static function read(PlexApiClient $plex, Connection $connection, string $baseUrl, string $ratingKey): Result
    {
        $read = $plex->getMetadata($baseUrl, $connection->apiKey, (int) $ratingKey);
        if ($read->isFailure()) {
            return $read;
        }
        $item = $read->getValue();
        if ($item === null) {
            /** @var Result<self|null> */
            return Result::success('', LogLevel::Debug);
        }
        $section = Cast::toString($item['librarySectionID'] ?? '');
        if (Cast::toString($item['type'] ?? '') === 'movie') {
            return Result::successWithObject(new self($section, self::files($item)), '', LogLevel::Debug);
        }
        $files = [];
        for ($start = 0; ; $start += self::LEAVES_PER_PAGE) {
            $page = $plex->getAllLeaves($baseUrl, $connection->apiKey, (int) $ratingKey, $start, self::LEAVES_PER_PAGE);
            if ($page->isFailure()) {
                return $page;
            }
            foreach ($page->getValue()['items'] as $leaf) {
                $files = [...$files, ...self::files($leaf)];
            }
            $total = $page->getValue()['total'] ?? null;
            if (count($page->getValue()['items']) < self::LEAVES_PER_PAGE || ($total !== null && $start + self::LEAVES_PER_PAGE >= $total)) {
                break;
            }
        }

        return Result::successWithObject(new self($section, $files), '', LogLevel::Debug);
    }

    /**
     * The files of an item's parts.
     *
     * @param array<array-key, mixed> $item
     * @return list<string>
     */
    private static function files(array $item): array
    {
        $files = [];
        foreach (Cast::toList($item['Media'] ?? null) as $media) {
            foreach (Cast::toList(Cast::toStringKeyedArray($media)['Part'] ?? null) as $part) {
                $file = Cast::toString(Cast::toStringKeyedArray($part)['file'] ?? '');
                if ($file !== '') {
                    $files[] = $file;
                }
            }
        }

        return $files;
    }
}
