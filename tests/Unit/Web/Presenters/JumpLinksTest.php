<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Http\Request;
use App\Web\Presenters\JumpLinks;
use PHPUnit\Framework\TestCase;

/**
 * Verifies that each href names what its left click keeps from the tab, as
 * docs/MEDIA_CONTROL_REGISTRY.md "Places, lenses and view settings" rules.
 */
final class JumpLinksTest extends TestCase
{
    /** A tab standing in a folder of one library under a preset, with a search, a tag and Also Show. */
    private const array TAB = [
        'path' => '/media/tv',
        'library_ids' => '3',
        'filter_preset_id' => '11',
        'task_result_job_id' => '7',
        'q' => 'dark',
        'temp_filters' => '[{"field":"title_tags"}]',
        'additional_files' => 'all',
    ];

    /** @return array<int|string, mixed> */
    private static function params(string $url): array
    {
        self::assertStringStartsWith('/media?', $url);
        parse_str(substr($url, strlen('/media?')), $params);

        return $params;
    }

    public function testTheTabStateIsReadUnderItsPrefixAndABlankSaysNothing(): void
    {
        $tab = JumpLinks::tabFromRequest(new Request('GET', '/', [
            'tab_path' => ' /media/tv ',
            'tab_library_ids' => '__all__',
            'tab_q' => '',
            'tab_temp_filters' => '[]',
            'path' => '/media/favorite',
        ]));

        self::assertSame(['path' => '/media/tv', 'library_ids' => '__all__'], $tab);
    }

    public function testAJumpToAFolderKeepsTheLibraryAndThePresetAndDropsTheRest(): void
    {
        $params = self::params((new JumpLinks(self::TAB, true, false, false))->toPath('/media/films'));

        self::assertSame(['path' => '/media/films', 'library_ids' => '3', 'filter_preset_id' => '11'], $params);
    }

    public function testEachKeepSwitchCarriesItsLens(): void
    {
        $params = self::params((new JumpLinks(self::TAB, true, true, true))->toPath('/media/films'));

        self::assertSame('dark', $params['q'] ?? null);
        self::assertSame(self::TAB['temp_filters'], $params['temp_filters'] ?? null);
        self::assertSame('all', $params['additional_files'] ?? null);
        self::assertArrayNotHasKey('task_result_job_id', $params);
    }

    public function testAJumpThatDropsThePresetNamesNoPreset(): void
    {
        $params = self::params((new JumpLinks([], false, true, true))->toPath('/media/films'));

        self::assertSame(['path' => '/media/films', 'filter_preset_id' => '__none__'], $params);
    }

    /** A jump that drops a lens resets Also Show to Matching files, so the href leaves it out. */
    public function testAlsoShowStaysOnlyWhenTheJumpDropsNoLens(): void
    {
        $tab = ['additional_files' => 'all', 'q' => 'dark'];

        self::assertArrayNotHasKey('additional_files', self::params((new JumpLinks($tab, true, false, true))->toPath('/a')));
        self::assertSame('all', self::params((new JumpLinks($tab, true, true, true))->toPath('/a'))['additional_files'] ?? null);
    }

    public function testAJumpToEveryLibraryNamesAllAndLeavesTheFolder(): void
    {
        $params = self::params((new JumpLinks(self::TAB, true, false, false))->toAllLibraries(['q' => 'nolan']));

        self::assertSame(['q' => 'nolan', 'library_ids' => '__all__', 'filter_preset_id' => '11'], $params);
    }

    public function testALensInsideThePlacesKeepsEverythingTheTabHolds(): void
    {
        $url = (new JumpLinks(self::TAB, false, false, false))->withinPlaces(['temp_filters' => '[{"field":"person"}]', 'q' => null]);

        self::assertStringStartsWith('/media?temp_filters=', $url);
        $expected = ['temp_filters' => '[{"field":"person"}]'] + self::TAB;
        unset($expected['q']);
        self::assertSame($expected, self::params($url));
    }

    public function testATabThatSentNothingNamesOnlyWhatTheClickSets(): void
    {
        $links = new JumpLinks([], true, true, true);

        self::assertSame('/media?q=nolan', $links->withinPlaces(['q' => 'nolan']));
        self::assertSame('/media?q=nolan&library_ids=__all__', $links->toAllLibraries(['q' => 'nolan']));
        self::assertSame('/media?path=%2Fmedia%2Ftv', $links->toPath('/media/tv'));
    }

    /** Opening a title follows its own switches, both off by default, and never keeps the search. */
    public function testOpeningATitleKeepsTheLibraryAndDropsEveryLensByDefault(): void
    {
        $url = (new JumpLinks(self::TAB, true, true, true))->toTitle(42, 'The Wire', ['select_file' => '9']);

        self::assertStringStartsWith('/media/title/42/the-wire?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        self::assertSame(['select_file' => '9', 'library_ids' => '3', 'filter_preset_id' => '__none__'], $params);
    }

    public function testTheTitleSwitchesKeepThePresetAndTheTemporaryFilter(): void
    {
        $url = (new JumpLinks(self::TAB, false, true, false, true, true))->toTitle(42, 'The Wire');

        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        self::assertSame(['library_ids' => '3', 'filter_preset_id' => '11', 'temp_filters' => self::TAB['temp_filters']], $params);
    }

    public function testATitleLinkLeavesOutALensTheClickDrops(): void
    {
        $links = new JumpLinks(['q' => 'dark'], true, true, true, true, true);

        self::assertSame('/media/title/5/up', $links->toTitle(5, 'Up', ['q' => null]));
    }
}
