<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LoggerInterface;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\ValueObjects\LibraryScanOptions;
use App\MediaProcessing\Splitting\SplitEpisodeResolver;

/**
 * Builds a {@see SplitEpisodeResolver} whose identity repository answers nothing, so a file
 * takes the `EpisodeParser` fallback over its own basename.
 *
 * That is the path a file no scan could read takes, and the one a test holding no database can
 * reach. A test about the identity chain seeds `media_entry_items` and builds the resolver
 * against a real repository instead.
 *
 * The range pattern is the one `LibraryOptionsFactory` ships, so a fixture name splits
 * here exactly as it splits under a scan.
 */
trait BuildsASplitEpisodeResolver
{
    private const string SPLIT_RANGE_PATTERN = '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i';

    private function resolverParsingFromTheFilename(string $mediaType = 'series'): SplitEpisodeResolver
    {
        $logger = self::createStub(LoggerInterface::class);

        $mediaTypeClassifier = self::createStub(MediaTypeClassifier::class);
        $mediaTypeClassifier->method('getMediaKind')->willReturn(MediaKind::fromPathType($mediaType));

        $optionsFactory = self::createStub(LibraryOptionsFactory::class);
        $optionsFactory->method('create')
            ->willReturn(new LibraryScanOptions(self::SPLIT_RANGE_PATTERN));

        $identity = self::createStub(MediaIdentityRepository::class);

        return new SplitEpisodeResolver(
            $identity,
            new MediaItemIdentityResolver(
                $identity,
                $mediaTypeClassifier,
                new MediaKindEntryParsers(new SeriesEntryParser(new EpisodeParserFactory($logger), $optionsFactory, self::createStub(LibraryRegistry::class), self::createStub(TitlePathResolver::class), $logger)),
                new FilmFileRoleParser(),
                new \App\Library\Identity\FilmPartStacks($identity, new FilmFileRoleParser(), new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain($identity, new \App\Library\Scanner\MediaPartParser(), $logger), $logger),
                new \App\Library\Identity\EntryPartStacks($identity, new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain($identity, new \App\Library\Scanner\MediaPartParser(), $logger), $logger),
                $logger,
            ),
            $logger,
        );
    }
}
