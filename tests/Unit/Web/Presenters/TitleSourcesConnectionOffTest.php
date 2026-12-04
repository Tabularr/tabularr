<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\TitleSources;
use PHPUnit\Framework\TestCase;

/**
 * A source whose connection is off stays in the Overview's list, marked as not in use so the panel
 * can say so, but gives the band no rating and the peek card no overview, because Tabularr does not
 * use its values.
 */
final class TitleSourcesConnectionOffTest extends TestCase
{
    public function testTheOverviewsMarkASourceWhoseConnectionIsOff(): void
    {
        $overviews = TitleSources::overviews([$this->source('sonarr', 'Off overview', false), $this->source('plex', 'Plex overview', true)], 'Plex overview');

        self::assertSame([
            ['key' => 'plex', 'label' => 'plex', 'summary' => 'Plex overview', 'in_use' => true, 'matched' => false],
            ['key' => 'sonarr', 'label' => 'sonarr', 'summary' => 'Off overview', 'in_use' => false, 'matched' => false],
        ], $overviews);
    }

    public function testTheOverviewAndTheRatingsPassOverASourceWhoseConnectionIsOff(): void
    {
        $sources = [$this->source('sonarr', 'Off overview', false, 8.1), $this->source('plex', 'Plex overview', true, 7.2)];

        self::assertSame('Plex overview', TitleSources::overview($sources));
        self::assertSame([['label' => 'IMDb', 'value' => '7.2', 'logo' => 'imdb']], TitleSources::ratings($sources));
    }

    public function testASourceWithoutTheFlagCountsAsInUse(): void
    {
        $source = $this->source('sonarr', 'Overview', true);
        unset($source['details']['connection_in_use']);

        self::assertSame('Overview', TitleSources::overview([$source]));
        self::assertTrue(TitleSources::overviews([$source])[0]['in_use']);
    }

    /** @return array{key: string, label: string, url: string, details: array<string, mixed>} */
    private function source(string $key, string $summary, bool $inUse, ?float $imdb = null): array
    {
        return ['key' => $key, 'label' => $key, 'url' => 'https://example.test/' . $key, 'details' => ['summary' => $summary, 'connection_in_use' => $inUse, 'rating_imdb' => $imdb]];
    }
}
