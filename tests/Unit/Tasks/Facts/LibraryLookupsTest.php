<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Facts;

use App\Config\Model\MediaKind;
use App\Core\Models\Result;
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Tasks\BuildsTaskFacts;

/** LibraryLookups answers what the resolver, classifier and repositories answer, in plain values. */
final class LibraryLookupsTest extends TestCase
{
    use BuildsTaskFacts;

    public function testPathsAndKindComeFromTheResolverAndTheClassifier(): void
    {
        $paths = self::createStub(TitlePathResolver::class);
        $paths->method('getTitlePath')->willReturnMap([['/library/Show/Season 01/S01E01.mkv', '/library/Show']]);
        $paths->method('getRelativePath')->willReturnMap([['/library/Show/Season 01/S01E01.mkv', 'Season 01/S01E01.mkv']]);
        $classifier = self::createStub(MediaTypeClassifier::class);
        $classifier->method('getMediaKind')->willReturnMap([['/library/Show/Season 01/S01E01.mkv', MediaKind::Series]]);
        $lookups = self::libraryLookups($paths, $classifier);

        self::assertSame('/library/Show', $lookups->titlePath('/library/Show/Season 01/S01E01.mkv'));
        self::assertSame('Season 01/S01E01.mkv', $lookups->relativePath('/library/Show/Season 01/S01E01.mkv'));
        self::assertSame(MediaKind::Series, $lookups->mediaKind('/library/Show/Season 01/S01E01.mkv'));
    }

    public function testSiblingsAreTheOtherLiveFilesOfTheIdentityNewestFirst(): void
    {
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findLiveFileByPath')->willReturn(FileRowLookup::found(['media_file_id' => 7, 'media_item_id' => 3, 'media_entry_ids' => '[101]']));
        $files->method('findLiveFilesOfIdentity')->willReturnMap([[3, Result::successWithArray([
            ['id' => 9, 'file_path' => '/library/Show/S01E01 WEBDL.mkv', 'entry_ids' => [101]],
            ['id' => 7, 'file_path' => '/library/Show/S01E01.mkv', 'entry_ids' => [101]],
            ['id' => 8, 'file_path' => '/library/Show/S01E01-E02 HDTV.mkv', 'entry_ids' => [101]],
        ])]]);

        self::assertSame(
            ['/library/Show/S01E01 WEBDL.mkv', '/library/Show/S01E01-E02 HDTV.mkv'],
            self::libraryLookups(mediaFileRepository: $files)->episodeSiblingPaths('/library/Show/S01E01.mkv'),
        );
    }

    public function testAFileWithNoRowOrNoEpisodeHasNoSiblings(): void
    {
        $files = $this->createMock(MediaFileRepository::class);
        $files->method('findLiveFileByPath')->willReturnMap(FileRowLookup::map([
            ['/library/unindexed.mkv', null],
            ['/library/unresolved.mkv', ['media_file_id' => 7, 'media_item_id' => 3, 'media_entry_ids' => '[]']],
            ['/library/orphan.mkv', ['media_file_id' => 7, 'media_item_id' => 0, 'media_entry_ids' => '[101]']],
        ]));
        $files->expects(self::never())->method('findLiveFilesOfIdentity');
        $lookups = self::libraryLookups(mediaFileRepository: $files);

        self::assertSame([], $lookups->episodeSiblingPaths('/library/unindexed.mkv'));
        self::assertSame([], $lookups->episodeSiblingPaths('/library/unresolved.mkv'));
        self::assertSame([], $lookups->episodeSiblingPaths('/library/orphan.mkv'));
    }

    public function testEpisodeNumbersAreEachEntrysSeasonAndEpisode(): void
    {
        $identity = $this->createMock(MediaIdentityRepository::class);
        $identity->expects(self::once())->method('findSeasonEpisodeByEntryIds')->with([10, 11])
            ->willReturn([10 => ['season' => 2, 'episode' => 3], 11 => ['season' => 2, 'episode' => 14]]);

        self::assertSame([10 => [2, 3], 11 => [2, 14]], self::libraryLookups(mediaIdentityRepository: $identity)->episodeNumbers([10, 11]));
    }

    public function testExtensionGroupsExpandAndAnUnknownGroupIsNamed(): void
    {
        $groups = self::createStub(ExtensionGroupService::class);
        $groups->method('getMergedGroups')->willReturn(['video' => ['mkv', 'mp4']]);

        self::assertSame(
            ['extensions' => ['mkv', 'mp4', 'avi'], 'unknown_groups' => ['nope']],
            self::libraryLookups(extensionGroupService: $groups)->expandExtensions(['@video', '.AVI', '@nope', 'mkv']),
        );
    }
}
