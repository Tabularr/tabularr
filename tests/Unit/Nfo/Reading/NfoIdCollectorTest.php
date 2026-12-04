<?php

declare(strict_types=1);

namespace Tests\Unit\Nfo\Reading;

use App\Nfo\Reading\NfoElement;
use App\Nfo\Reading\NfoIdCollector;
use App\Nfo\Reading\NfoIds;
use App\Nfo\Reading\NfoRoot;
use PHPUnit\Framework\TestCase;

/**
 * A Sonarr that serves another source's data writes its NFO files with the stand-ins it keeps in
 * the TheTVDB id field: 1,000,000,000 plus the TMDB id for a series TheTVDB does not list, and
 * ids from 180,000,000 upward for the episodes it builds. Neither is read as a TheTVDB id, and the
 * file's other ids stand.
 */
final class NfoIdCollectorTest extends TestCase
{
    public function testATvdbIdTheTvdbNeverIssuedIsNotRead(): void
    {
        foreach (['1000012345', '180000001', '100000000'] as $standIn) {
            $collector = new NfoIdCollector();
            $collector->addElement(self::element('uniqueid', $standIn, ['type' => 'tvdb']));
            $collector->addElement(self::element('tvdbid', $standIn));
            $collector->addElement(self::element('uniqueid', '12345', ['type' => 'tmdb']));

            self::assertEquals(new NfoIds(tmdb: 12345), $collector->ids(), $standIn);
        }
    }

    public function testATvdbIdTheTvdbIssuedIsRead(): void
    {
        $collector = new NfoIdCollector();
        $collector->addElement(self::element('uniqueid', '99999999', ['type' => 'tvdb']));
        $collector->addAddress('https://thetvdb.com/?tab=series&id=99999999', NfoRoot::Show);

        self::assertEquals(new NfoIds(tvdb: 99999999), $collector->ids());
    }

    public function testATheTvdbAddressWithAStandInIsNotRead(): void
    {
        $collector = new NfoIdCollector();
        $collector->addAddress('https://thetvdb.com/?tab=series&id=1000012345', NfoRoot::Show);

        self::assertEquals(new NfoIds(), $collector->ids());
    }

    /** @param array<string, string> $attributes */
    private static function element(string $name, string $text, array $attributes = []): NfoElement
    {
        $element = new NfoElement($name, $attributes);
        $element->text = $text;

        return $element;
    }
}
