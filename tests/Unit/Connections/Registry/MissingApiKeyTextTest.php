<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\Connection;
use App\Connections\Registry\MissingApiKeyText;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/** The words that name the enabled connections with no API key, and which connections lack one. */
final class MissingApiKeyTextTest extends TestCase
{
    public function testTheClauseNamesEveryConnection(): void
    {
        $unnamed = new Connection('sonarr-2', '', 'sonarr', true, 'localhost', 8989, false, '', '', '');
        $plex = StubConnectionRegistry::connection('plex', apiKey: '');

        self::assertSame('', MissingApiKeyText::clause([]));
        self::assertSame('the connection "Plex" has no API key', MissingApiKeyText::clause([$plex]));
        self::assertSame('the connections "sonarr-2" and "Plex" have no API key', MissingApiKeyText::clause([$unnamed, $plex]));
    }

    /** Only an enabled connection whose service needs a key lacks one. */
    public function testAvailabilityListsTheEnabledConnectionsThatNeedAKeyAndHoldNone(): void
    {
        $blank = StubConnectionRegistry::connection('plex', apiKey: ' ');
        $placeholder = StubConnectionRegistry::connection('sonarr', apiKey: Connection::PLACEHOLDER_API_KEY);
        $availability = StubConnectionRegistry::of([
            $blank,
            $placeholder,
            StubConnectionRegistry::connection('radarr', apiKey: '', enabled: false),
            StubConnectionRegistry::connection('tdarr', apiKey: ''),
            StubConnectionRegistry::connection('emby'),
        ])->providers();

        self::assertSame([$blank, $placeholder], $availability->keylessConnections(['plex', 'sonarr', 'radarr', 'tdarr', 'emby']));
        self::assertSame([$blank], $availability->keylessConnections(['plex']));
        self::assertSame([], $availability->keylessConnections([]));
    }
}
