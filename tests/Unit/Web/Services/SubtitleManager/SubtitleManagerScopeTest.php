<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Config\SettingsRegistry;
use App\Web\Http\Request;
use App\Web\Services\SubtitleManager\SubtitleManagerScope;
use PHPUnit\Framework\TestCase;

final class SubtitleManagerScopeTest extends TestCase
{
    public function testAFolderWinsOverFileIds(): void
    {
        $scope = SubtitleManagerScope::fromRequest(new Request('GET', '/partials/subtitles', ['folder_path' => ' /tv/Show/Season 01 ', 'file_ids' => ['4']]));

        self::assertTrue($scope->isFolder());
        self::assertSame('/tv/Show/Season 01', $scope->folderPath);
        self::assertSame([], $scope->fileIds);
        self::assertSame('folder_path=%2Ftv%2FShow%2FSeason%2001', $scope->queryString());
    }

    public function testFileIdsKeepTheirOrderAndDropDuplicatesAndNonsense(): void
    {
        $scope = SubtitleManagerScope::fromRequest(new Request('GET', '/partials/subtitles', ['file_ids' => ['12', '4', '12', '0', 'x', '-3']]));

        self::assertFalse($scope->isFolder());
        self::assertFalse($scope->isEmpty());
        self::assertSame([12, 4], $scope->fileIds);
        parse_str($scope->queryString(), $query);
        self::assertSame(['file_ids' => ['12', '4']], $query);
    }

    public function testTheOpenedSubtitleFilesStayOutOfTheScopeEveryLaterRequestCarries(): void
    {
        $folder = SubtitleManagerScope::fromRequest(new Request('GET', '/partials/subtitles', ['folder_path' => '/tv/Show', 'opened_ids' => ['9', '9', 'x', '10']]));
        $files = SubtitleManagerScope::fromRequest(new Request('GET', '/partials/subtitles', ['file_ids' => ['4'], 'opened_ids' => ['9']]));

        self::assertSame([9, 10], $folder->openedFileIds);
        self::assertSame('folder_path=%2Ftv%2FShow', $folder->queryString());
        self::assertSame([[4], [9]], [$files->fileIds, $files->openedFileIds]);
        self::assertSame('file_ids%5B0%5D=4', $files->queryString());
        self::assertSame([[7], [8]], [SubtitleManagerScope::ofFiles(7)->openedOn([8])->fileIds, SubtitleManagerScope::ofFiles(7)->openedOn([8])->openedFileIds]);
        self::assertTrue(SubtitleManagerScope::fromRequest(new Request('GET', '/partials/subtitles', ['opened_ids' => ['9']]))->isEmpty());
    }

    public function testTheOpenedTracksAreEmbeddedKeysWithoutRepeatsAndStayOutOfLaterRequests(): void
    {
        $scope = SubtitleManagerScope::fromRequest(new Request('GET', '/partials/subtitles', [
            'file_ids' => ['4'],
            'opened_keys' => ['embedded:4:uid:555', ' embedded:4:uid:555 ', 'embedded:4:order:3', 'external:4:/tv/a.srt', 'embedded:x:uid:1', '', ['nested']],
        ]));

        self::assertSame(['embedded:4:uid:555', 'embedded:4:order:3'], $scope->openedTrackKeys);
        self::assertSame('file_ids%5B0%5D=4', $scope->queryString());
        self::assertSame(['embedded:4:uid:555', 'embedded:4:order:3'], $scope->openedOn([8])->openedTrackKeys);
    }

    /**
     * The tree reads the first SUBTITLE_MANAGER_MAX_VIDEOS files of a scope, and one more tells
     * it the scope was cut, so the scope every later request carries names no more than those,
     * which keeps a selection of the whole library from filling the dialog's markup.
     */
    public function testTheScopeALaterRequestCarriesNamesOneFileMoreThanTheTreeReads(): void
    {
        $limit = SettingsRegistry::SUBTITLE_MANAGER_MAX_VIDEOS;
        $scope = SubtitleManagerScope::ofFiles(...range(1, $limit * 3));

        self::assertSame(range(1, $limit + 1), self::namedIds($scope->queryString()));
        self::assertCount($limit * 3, $scope->fileIds, 'the scope itself keeps every file');
        self::assertSame(range(1, $limit), self::namedIds(SubtitleManagerScope::ofFiles(...range(1, $limit))->queryString()));
    }

    /**
     * The file ids a query string names, read by hand, because parse_str() stops at PHP's
     * `max_input_vars`.
     *
     * @return list<int>
     */
    private static function namedIds(string $query): array
    {
        preg_match_all('/(?:^|&)file_ids%5B[0-9]+%5D=([0-9]+)/', $query, $matches);

        return array_map(intval(...), $matches[1]);
    }

    /**
     * The tree reads the first 1,000 files and asks only whether there are more, so the scope
     * keeps one file more than that and reads no further, and a selection of every file of a
     * large library takes no copy of its whole list: 700,000 ids hold 11 MB, and the scope takes
     * less than 2 MB more.
     */
    public function testTheScopeKeepsOneFileMoreThanTheTreeReadsAndCopiesNoLongerList(): void
    {
        $ids = array_map('strval', range(1, 700_000));
        $request = new Request('GET', '/partials/subtitles', ['file_ids' => $ids]);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $scope = SubtitleManagerScope::fromRequest($request);
        $taken = memory_get_peak_usage() - $before;

        self::assertCount(SettingsRegistry::SUBTITLE_MANAGER_MAX_VIDEOS + 1, $scope->fileIds);
        self::assertSame([1, 2, 3], array_slice($scope->fileIds, 0, 3));
        self::assertLessThan(2_000_000, $taken, 'The scope took ' . $taken . ' bytes over the list it was given.');
    }

    public function testNothingNamedIsEmpty(): void
    {
        self::assertTrue(SubtitleManagerScope::fromRequest(new Request('GET', '/partials/subtitles'))->isEmpty());
        self::assertSame([7, 8], SubtitleManagerScope::ofFiles(7, 8)->fileIds);
    }
}
