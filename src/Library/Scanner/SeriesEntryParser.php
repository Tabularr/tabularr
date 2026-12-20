<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\EpisodeCode;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Paths\TitlePathResolver;
use App\Library\ValueObjects\EntryNumbers;

/**
 * Reads the season, the episodes and their absolute numbers from a series file name.
 *
 * It wraps {@see EpisodeParser} with the notations the file's library path reads and the season
 * its folder states. Both are asked per file, because one scan crosses library paths that answer
 * differently. Neither is a query.
 */
class SeriesEntryParser implements MediaKindEntryParser
{
    private ?EpisodeParser $episodeParser = null;

    public function __construct(
        private readonly EpisodeParserFactory       $episodeParserFactory,
        private readonly LibraryOptionsFactory $libraryOptionsFactory,
        private readonly LibraryRegistry            $libraryRegistry,
        private readonly TitlePathResolver          $titlePathResolver,
        private readonly LoggerInterface            $logger,
    ) {}

    /** @param bool $quiet Whether a refused episode range goes unsaid, as {@see EpisodeParser::parse()} says. */
    public function parse(string $filePath, bool $quiet = false): EntryNumbers
    {
        $episodeInfo = $this->episodeParser()->parse(
            basename($filePath),
            $this->libraryRegistry->getEpisodeNotationsForPath($filePath),
            $this->titlePathResolver->extractSeasonNumber($filePath),
            $quiet,
        );
        $season = $episodeInfo->getSeason();
        $episodes = $episodeInfo->getEpisodes();
        $code = EpisodeCode::ofFile(array_map(static fn(int $episode): array => [$season, $episode], $episodes));
        $this->logger->debug('Show episode → ' . ($code === '' ? 'none' : $code), LogCategory::forClass(self::class));

        return new EntryNumbers($season, $episodes, $episodeInfo->getAbsoluteNumbers());
    }

    /** The parser for the range pattern the run options name, built once, since they do not change within a process. */
    private function episodeParser(): EpisodeParser
    {
        if ($this->episodeParser === null) {
            $this->episodeParser = $this->episodeParserFactory->create(
                $this->libraryOptionsFactory->create()->getEpisodeRangePattern(),
            );
        }

        return $this->episodeParser;
    }
}
