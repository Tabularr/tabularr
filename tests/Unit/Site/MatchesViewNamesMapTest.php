<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Web\Presenters\MatchesArea;
use App\Web\Presenters\MatchesViewName;
use PHPUnit\Framework\TestCase;

/**
 * The Metadata Matches page of the manual holds the map of the terms its views are named by, the
 * same terms and meanings as the legend under each area's heading, so the two never say different
 * things.
 */
final class MatchesViewNamesMapTest extends TestCase
{
    private const string PAGE = __DIR__ . '/../../../site/content/manual/media-table/metadata-matches.md';

    public function testTheManualListsEachAreasTermsAsItsLegendDoes(): void
    {
        $page = (string) file_get_contents(self::PAGE);
        $map = substr($page, (int) strpos($page, "## The names of the views\n"));
        $map = substr($map, 0, (int) strpos($map, "\n## ", 1));

        foreach (MatchesArea::cases() as $area) {
            $section = substr($map, (int) strpos($map, '### ' . $area->label() . ', or ' . $area->shortName() . "\n"));
            $section = substr($section, 0, strpos($section, "\n### ", 1) ?: strlen($section));
            $rows = [];
            foreach (MatchesViewName::legend($area) as $entry) {
                $rows[] = '| *' . $entry['term'] . '* | ' . $entry['meaning'] . ' |';
            }
            preg_match_all('/^\| \*.*\|$/m', $section, $found);
            self::assertSame($rows, $found[0], $area->label() . "'s terms in the manual differ from its legend.");
        }
    }
}
