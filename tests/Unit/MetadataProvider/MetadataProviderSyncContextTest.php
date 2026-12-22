<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Connections\Registry\Connection;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderSyncContext;
use App\MetadataProvider\Models\MetadataProviderLocale;
use PHPUnit\Framework\TestCase;

/**
 * What a provider pass carries from one round to the next, saved by a lane that ends its process
 * and read back by the lane that starts again: every part that saves a request or keeps a count,
 * and no key or token of the connection.
 */
final class MetadataProviderSyncContextTest extends TestCase
{
    public function testASavedPassReadsBackWithItsConversionsFoldersFetchesCountsAndStats(): void
    {
        $connection = new Connection('tmdb-1', 'TMDB', 'themoviedb', true, '', 443, true, '', 'secret-key-1', '');
        $context = new MetadataProviderSyncContext($connection, 3, new MetadataProviderLocale('en-US', 'US'), ['sonarr'], '2026-11-29 01:00:00');
        $context->coversEveryTitle = true;
        $context->reanchorSince = '2026-11-29 01:00:00';
        $context->conversions = ['movie:imdb:tt0133093' => '603', 'series:tvdb:121361' => '', 'movie:tmdb:42' => '7'];
        $context->conversionAbsences = ['series:tvdb:121361' => true];
        $context->serverFolders = ['plex-1' => ['/media/Movies', '/media/TV'], 'jellyfin-1' => null];
        $context->fetchedTitles = [5 => true, 9 => true];
        $context->pass->recordAnswer();
        $context->pass->recordAnswer(429);
        $context->stats->noteTitle(5);
        $context->stats->noteTitle(9);
        $context->stats->fetched = 2;
        $context->stats->requests = 3;
        $context->stats->refetched = 1;
        $context->stats->noteWritten([5, 9]);
        $context->stats->noteChanged([9]);
        $context->stats->noteFailedWrites([11]);
        $context->stats->endedBy = MetadataProviderFailure::RateLimited;
        $context->stats->endMessage = 'ended';
        $context->stats->factTitles = 4;
        $context->stats->unlistedDayChecks = 7;
        $context->stats->unlistedDayTitles = 2;
        $context->stats->noteFailure('/media/Movies/Film (2001)', MetadataProviderFailure::NotFound);
        $context->stats->noteFailure('/media/TV/Show (2010)', MetadataProviderFailure::Unreachable);

        $json = (string) json_encode($context->toSaved());
        self::assertStringNotContainsString('secret-key-1', $json, 'No key is saved.');
        $again = MetadataProviderSyncContext::fromSaved(self::decoded($json), $connection, 3, new MetadataProviderLocale('en-US', 'US'), ['sonarr'], null);

        self::assertSame('2026-11-29 01:00:00', $again->startedAt);
        self::assertTrue($again->coversEveryTitle);
        self::assertSame('2026-11-29 01:00:00', $again->reanchorSince);
        self::assertSame($context->conversions, $again->conversions, 'A key that reads as a number stays the string it was.');
        self::assertSame($context->conversionAbsences, $again->conversionAbsences);
        self::assertSame($context->serverFolders, $again->serverFolders);
        self::assertSame($context->fetchedTitles, $again->fetchedTitles);
        self::assertSame([2, 1], [$again->pass->answers(), $again->pass->throttledAnswers()]);
        self::assertSame($context->stats->toSaved(), $again->stats->toSaved());
        self::assertSame($context->stats->summary('TMDB'), $again->stats->summary('TMDB'));
        self::assertSame(4, $again->stats->factTitles);
        self::assertSame([7, 2], [$again->stats->unlistedDayChecks, $again->stats->unlistedDayTitles]);
        self::assertSame($context->stats->failureWarning('TMDB'), $again->stats->failureWarning('TMDB'), 'The warning names the titles the first process could not look up.');
        self::assertSame([5, 9], $again->stats->writtenTitleIds());
        self::assertSame([9], $again->stats->changedTitleIds());
        self::assertSame([11], $again->stats->failedTitleIds());
        $again->stats->noteTitle(5);
        self::assertSame(2, $again->stats->titles, 'A title the first process counted is not counted twice.');
    }

    /**
     * Reads a saved state back from its JSON, as the lane reads it from runtime.db.
     *
     * @return array<mixed>
     */
    private static function decoded(string $json): array
    {
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
