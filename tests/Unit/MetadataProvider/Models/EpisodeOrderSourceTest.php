<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Models;

use App\MetadataProvider\Models\EpisodeOrderSource;
use PHPUnit\Framework\TestCase;

/**
 * OWNER-ORDER-TAG-FROM-SONARR: the words after an episode order's name say "matches" for a source
 * that named only a kind of order, such as Sonarr's series type, and "from" only for a source that
 * named the provider's order itself by its id, such as a TMDB episode group a media server sets.
 */
final class EpisodeOrderSourceTest extends TestCase
{
    public function testASourceThatNamedOnlyAKindOfOrderSaysMatches(): void
    {
        self::assertSame('matches Sonarr', EpisodeOrderSource::MediaManager->tag(managedBy: 'Sonarr'), 'Sonarr offers no TMDB order, only the kind its files are numbered in.');
        self::assertSame('matches Plex', EpisodeOrderSource::MediaServer->tag(servedBy: 'Plex'));
        self::assertSame('matches the NFO file', EpisodeOrderSource::NfoFile->tag());
        self::assertSame('matches the media manager', EpisodeOrderSource::MediaManager->tag(), 'A media manager whose name is not known is named by its role.');
        self::assertSame('matches the media server', EpisodeOrderSource::MediaServer->tag());
    }

    public function testASourceThatNamedTheOrderItselfSaysFrom(): void
    {
        self::assertSame('from Plex', EpisodeOrderSource::MediaServer->tag(namedTheOrder: true, servedBy: 'Plex'));
        self::assertSame('from the media server', EpisodeOrderSource::MediaServer->tag(namedTheOrder: true));
        self::assertSame('matches the NFO file', EpisodeOrderSource::NfoFile->tag(namedTheOrder: true), 'An NFO file names no provider, so its order only matches one.');
    }

    public function testALibraryPathsOrderAPersonsChoiceAndTheDefaultHaveWordsOfTheirOwn(): void
    {
        self::assertSame("the library's default", EpisodeOrderSource::Library->tag());
        self::assertSame('your choice', EpisodeOrderSource::User->tag(namedTheOrder: true));
        self::assertSame('the default', EpisodeOrderSource::Default->tag());
    }

    public function testAStoredRequestNamesTheOrderOnlyByAnIdItsEpisodesWereFetchedIn(): void
    {
        self::assertTrue(EpisodeOrderSource::requestNamesTheOrder('id:6498eaf3bbd0b000adf10439', false));
        self::assertFalse(EpisodeOrderSource::requestNamesTheOrder('id:6498eaf3bbd0b000adf10439', true), 'An order the provider did not offer was replaced by another.');
        self::assertFalse(EpisodeOrderSource::requestNamesTheOrder('aired', false));
        self::assertFalse(EpisodeOrderSource::requestNamesTheOrder('alternate:2009 Series', false));
    }
}
