<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

/**
 * The episodes a file holds, read from the identity chain and parsed only when it has none.
 *
 * The scan reads a name once and writes what it made of it to `media_entries`, linked to the
 * file through `media_entry_items`, so the chain is the answer and a second parse is a second
 * opinion. A file with no entry is one no scan could read, and `EpisodeParser` is asked again
 * there with the notations its library path reads, which is the parse the chain would have come
 * from.
 *
 * The chain also carries what Sonarr refined, so a file whose name says nothing and whose
 * episodes came from a media manager is split correctly here.
 */
final class SplitEpisodeResolver
{
    public function __construct(
        private readonly MediaIdentityRepository   $mediaIdentityRepository,
        private readonly MediaItemIdentityResolver $mediaItemIdentityResolver,
        private readonly LoggerInterface           $logger,
    ) {}

    /**
     * The season, the episodes and their stored titles and absolute numbers of one file, in the order its entries
     * are linked. A file the chain does not know carries no stored title. A read of the chain the
     * database does not answer is a failure, because a file split by part of its episodes would
     * be cut wrong.
     *
     * @return Result<SplitEpisodes>
     */
    public function episodesFor(TaskRunFile $taskRunFile): Result
    {
        $read = $this->fromIdentityChain($taskRunFile);
        if ($read->isFailure()) {
            return $read;
        }
        $fromChain = $read->getValue();
        if ($fromChain->numbers !== []) {
            $this->logger->debug(sprintf(
                'Split episodes from the identity chain: S%s E%s',
                $fromChain->season !== null ? sprintf('%02d', $fromChain->season) : '??',
                implode(',', $fromChain->numbers),
            ), LogCategory::forClass(self::class));

            return $read;
        }

        [, $parsedSeason, $parsedEpisodes] = $this->mediaItemIdentityResolver
            ->parseFileEntries($taskRunFile->getRealPath());

        return Result::successWithObject(new SplitEpisodes($parsedSeason, $parsedEpisodes));
    }

    /**
     * The episode numbers the file's name gives, such as 1 and 2 for `S01E01-E02`, or none. Adjust
     * Cuts offers these and the episodes Sonarr links the file to as the episodes a part becomes.
     *
     * @return list<int>
     */
    public function namedEpisodes(string $path): array
    {
        $parsed = $this->mediaItemIdentityResolver->parseFileEntries($path);
        $episodes = $parsed[2] ?? [];

        return is_array($episodes) ? array_values(array_map(Cast::toInt(...), $episodes)) : [];
    }

    /** @return Result<SplitEpisodes> */
    private function fromIdentityChain(TaskRunFile $taskRunFile): Result
    {
        $season = null;
        $episodes = [];
        $titles = [];
        $absoluteNumbers = [];
        $runtimes = [];

        foreach ($taskRunFile->getMediaEntryIds() as $entryId) {
            $entryRead = $this->mediaIdentityRepository->findEntryById($entryId);
            if ($entryRead->isFailure()) {
                return self::unread($entryRead);
            }
            $entry = $entryRead->getValue();
            if ($entry === null) {
                continue;
            }

            $episodes[] = RowCast::int($entry['number'] ?? null);
            $titles[] = trim(RowCast::string($entry['name'] ?? ''));
            $absoluteNumbers[] = RowCast::nullableInt($entry['absolute_number'] ?? null);
            $runtime = RowCast::nullableFloat($entry['duration'] ?? null);
            $runtimes[] = $runtime !== null && $runtime > 0.0 ? $runtime : null;

            // Every entry of one item belongs to one volume, so the first answer is the
            // season and the rest would repeat the same query.
            if ($season === null) {
                $volumeRead = $this->mediaIdentityRepository->findVolumeById(
                    RowCast::int($entry['media_volume_id'] ?? null),
                );
                if ($volumeRead->isFailure()) {
                    return self::unread($volumeRead);
                }
                $volume = $volumeRead->getValue();
                $season = $volume === null ? null : RowCast::nullableInt($volume['number'] ?? null);
            }
        }

        return Result::successWithObject(new SplitEpisodes($season, $episodes, $titles, $absoluteNumbers, $runtimes));
    }

    /**
     * @param Result<mixed> $read
     * @return Result<SplitEpisodes>
     */
    private static function unread(Result $read): Result
    {
        return Result::databaseFailure('The database did not answer for the episodes of the file.')
            ->withCategory(LogCategory::forClass(self::class))
            ->withCause($read);
    }
}
