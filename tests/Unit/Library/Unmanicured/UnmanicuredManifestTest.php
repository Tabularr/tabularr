<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Unmanicured;

use App\Library\Extensions\FileTypeService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnmanicuredFamily;
use UnmanicuredFixtures;

require_once __DIR__ . '/../../../Support/Unmanicured/unmanicured-fixtures.php';

/**
 * The manifest `make-unmanicured-media.php` writes beside the generated tree, checked before a
 * clone exists.
 *
 * The lab's rows assert database counts against `MANIFEST.json`, so a manifest that is wrong
 * turns every row it feeds into a wrong verdict, and a scan that was right would be filed as a
 * bug. The numbers come from applying the parser rules to the catalog, and this pins both that
 * they add up and that the claims the catalog makes in prose are the claims the numbers make.
 *
 * It does not assert a total file count. That is the file-count gate, where `find` over the
 * generated tree is compared to the manifest, and a number repeated here would only be a third copy
 * of the list.
 *
 * @phpstan-type ManifestRow array{root: string, media_type: string, title_depth: int,
 *     purpose: string, files: int, titles: int, files_with_entry: int, files_on_title_item: int,
 *     files_on_dedicated_item: int, files_on_extra_item: int, media_volumes: int,
 *     media_entries: int, media_items: int}
 */
final class UnmanicuredManifestTest extends TestCase
{
    /**
     * Every file is on exactly one of the four kinds of item, so the four add up to the files.
     *
     * @param ManifestRow $row
     */
    #[DataProvider('manifestProvider')]
    public function testEveryFileLandsOnExactlyOneKindOfItem(string $key, array $row): void
    {
        self::assertSame(
            $row['files'],
            $row['files_with_entry'] + $row['files_on_title_item'] + $row['files_on_dedicated_item'] + $row['files_on_extra_item'],
            $key . ' loses or double-counts a file between the four item branches',
        );
    }

    /**
     * An item holds at least one file and a family has at least one item, so the item count sits
     * between one and the file count. A family whose items equal its files shares nothing, and
     * one below that is where a collapse gets measured.
     *
     * @param ManifestRow $row
     */
    #[DataProvider('manifestProvider')]
    public function testItemCountIsBoundedByTheFileCount(string $key, array $row): void
    {
        self::assertGreaterThanOrEqual(1, $row['media_items'], $key);
        self::assertLessThanOrEqual($row['files'], $row['media_items'], $key);
        self::assertLessThanOrEqual($row['files'], $row['titles'], $key);
    }

    /**
     * Only a series library resolves a volume and an entry from a name. A movie library puts
     * every file on a title item, a music file waits for its tags, and an unknown library
     * parses nothing, which is the parser rule the preparer family depends on.
     *
     * @param ManifestRow $row
     */
    #[DataProvider('manifestProvider')]
    public function testOnlySeriesReachesAnEntryFromAName(string $key, array $row): void
    {
        $parsesEntries = $row['media_type'] === 'series';

        self::assertSame($parsesEntries, $row['files_with_entry'] > 0, $key);
        self::assertSame($parsesEntries, $row['media_volumes'] > 0, $key);
        self::assertSame($parsesEntries, $row['media_entries'] > 0, $key);
    }

    /**
     * A volume exists only because an entry does, and there are never more volumes than entries.
     *
     * @param ManifestRow $row
     */
    #[DataProvider('manifestProvider')]
    public function testVolumesAndEntriesAgree(string $key, array $row): void
    {
        self::assertSame($row['media_volumes'] === 0, $row['media_entries'] === 0, $key);
        self::assertLessThanOrEqual($row['media_entries'], $row['media_volumes'], $key);
    }

    /**
     * Only a movie library gives an extra an item of its own, so F7's `Extras` and
     * `Featurettes` season folders stay where a series library puts them.
     *
     * @param ManifestRow $row
     */
    #[DataProvider('manifestProvider')]
    public function testOnlyAMovieLibraryGivesAnExtraAnItem(string $key, array $row): void
    {
        if ($row['media_type'] !== 'movie') {
            self::assertSame(0, $row['files_on_extra_item'], $key);
        }
        self::assertGreaterThanOrEqual(0, $row['files_on_extra_item'], $key);
    }

    /**
     * F15's seven extras take seven items, and its film, versions, parts, disc trees, disc
     * image and the film's subtitle stay on the eight title items its seven films and second
     * part give.
     */
    public function testTheFilmShapesFamilyGivesEachExtraAnItem(): void
    {
        $row = UnmanicuredFixtures::manifest()['F15'];

        self::assertSame(7, $row['files_on_extra_item']);
        self::assertSame(21, $row['files_on_title_item']);
        self::assertSame(15, $row['media_items']);
    }

    /** @return iterable<string, array{0: string, 1: ManifestRow}> */
    public static function manifestProvider(): iterable
    {
        foreach (UnmanicuredFixtures::manifest() as $key => $row) {
            yield $key => [$key, $row];
        }
    }

    /**
     * The catalog's own primary-media list is the app's.
     *
     * `media_items` is derived from it, because a file with no entry gets an item of its own
     * when it carries media and joins the title's when it accompanies it. A category moving in
     * {@see FileTypeService} would silently change every manifest count, so it fails here
     * instead.
     */
    #[DataProvider('extensionProvider')]
    public function testPrimaryMediaMatchesTheApp(string $extension): void
    {
        self::assertSame(
            FileTypeService::isPrimaryMediaExtension($extension),
            UnmanicuredFixtures::isPrimaryMedia('file.' . $extension),
            $extension,
        );
    }

    /** @return iterable<string, array{0: string}> */
    public static function extensionProvider(): iterable
    {
        foreach (UnmanicuredFixtures::allExtensions() as $extension) {
            yield $extension => [$extension];
        }
    }

    /**
     * Paths are relative, forward-slashed and unique inside their family, which is what lets the
     * generator join them onto a root and what lets a row's SQL find them by prefix.
     */
    #[DataProvider('familyProvider')]
    public function testPathsAreRelativeUniqueAndForwardSlashed(UnmanicuredFamily $family): void
    {
        $seen = [];
        foreach ($family->files as $file) {
            self::assertStringNotContainsString('\\', $file->path, $family->key);
            self::assertStringStartsNotWith('/', $file->path, $family->key);
            self::assertStringEndsNotWith('/', $file->path, $family->key);
            self::assertArrayNotHasKey($file->path, $seen, $family->key . ' repeats a path');
            $seen[$file->path] = true;
        }

        self::assertNotSame([], $family->files, $family->key . ' has no files');
    }

    /** @return iterable<string, array{0: UnmanicuredFamily}> */
    public static function familyProvider(): iterable
    {
        foreach (UnmanicuredFixtures::families() as $family) {
            yield $family->key => [$family];
        }
    }

    /**
     * Byte-distinct fixtures cost a real copy rather than a hardlink, so only the families whose
     * rows measure rename detection carry them. One row renames F3's files and another renames one
     * of F6's, and both assert the row survived, which is a size and edge-hash comparison a shared
     * inode would answer for free.
     */
    /**
     * The extended-notation rule belongs to the family built for it, and says something.
     *
     * A block on any other family means either a real finding or a verdict written on the
     * wrong name, and both are worth stopping for. Within F6 the two readings have to differ
     * in the direction the feature claims: more files reach an entry, fewer sit on an item of
     * their own, and the file count does not move, because a notation reads names rather than
     * creating or removing files.
     */
    public function testOnlyTheNotationFamilyChangesUnderExtendedNotations(): void
    {
        $manifest = UnmanicuredFixtures::manifest();

        $declared = array_keys(array_filter(
            $manifest,
            static fn(array $row): bool => isset($row['on_extended_notations']),
        ));
        self::assertSame(['F6'], $declared);

        $strict = $manifest['F6'];
        // The assertion above says F6 is the family that has one, and this is the read of it.
        if (!isset($strict['on_extended_notations'])) {
            self::fail('F6 must declare what its names parse to under the extended notations.');
        }
        $extended = $strict['on_extended_notations'];

        self::assertGreaterThan($strict['files_with_entry'], $extended['files_with_entry']);
        self::assertLessThan($strict['files_on_dedicated_item'], $extended['files_on_dedicated_item']);
        self::assertGreaterThan($strict['media_entries'], $extended['media_entries']);

        // Every file still lands on exactly one item, whichever way its name is read.
        self::assertSame($strict['media_items'], $extended['media_items']);
        self::assertSame(
            $strict['files'],
            $extended['files_with_entry'] + $extended['files_on_dedicated_item'] + $extended['files_on_title_item'] + $extended['files_on_extra_item'],
        );
    }

    /**
     * The one family whose answer depends on the filesystem says so, and says it consistently.
     *
     * A declared unreachable file has to be a file the family actually holds, and the declared
     * title count has to be lower than the Linux one, or the rule is describing a family that
     * reads the same everywhere and is noise.
     */
    public function testTheFoldingFilesystemRuleNamesFilesTheFamilyHolds(): void
    {
        $declared = [];
        foreach (UnmanicuredFixtures::families() as $family) {
            if ($family->onFoldingFilesystem === null) {
                continue;
            }
            $declared[] = $family->key;

            $paths = array_map(static fn(\UnmanicuredFile $file): string => $file->path, $family->files);
            foreach ($family->onFoldingFilesystem['unreachable_files'] as $unreachable) {
                self::assertContains($unreachable, $paths, $family->key . ' names a file it does not hold');
            }

            self::assertLessThan(
                count($family->titles),
                $family->onFoldingFilesystem['titles'],
                $family->key . ' declares a folding rule that changes nothing',
            );
            self::assertNotSame('', $family->onFoldingFilesystem['reason']);
        }

        // F10 is the family built for this, and the only one that should carry the rule. A
        // second one appearing here is either a real finding or a rule written on the wrong
        // family, and both are worth stopping for.
        self::assertSame(['F10'], $declared);
    }

    public function testOnlyTheRenameFamiliesNeedDistinctBytes(): void
    {
        $families = [];
        foreach (UnmanicuredFixtures::families() as $family) {
            foreach ($family->files as $file) {
                if ($file->distinctBytes) {
                    $families[$family->key] = true;
                }
            }
        }

        self::assertSame(['F3', 'F6'], array_keys($families));
    }

    /**
     * The split: ten loose episodes are ten titles, and every one of them carries
     * the same name, which is what makes the library page unusable rather than merely untidy.
     */
    public function testLooseEpisodesSplitIntoOneTitlePerFile(): void
    {
        $family = self::family('F4');
        $names = [];
        foreach ($family->titles as $title) {
            $names[$title->title] = true;
        }

        self::assertCount(10, $family->files);
        self::assertCount(10, $family->titles);
        self::assertSame(['56 Days'], array_keys($names));
    }

    /**
     * The collapse does not reach music. A discography folder at title depth 1 is
     * one album, and its two albums' track 1 files still land on two items, because no track is
     * read from a name and every file waits on a dedicated item for its tags.
     */
    public function testTheDiscographyFolderKeepsTwoAlbumsTracksApart(): void
    {
        $row = UnmanicuredFixtures::manifest()['F8b'];

        self::assertSame(8, $row['files']);
        self::assertSame(0, $row['media_entries']);
        self::assertSame(8, $row['files_on_dedicated_item']);
        self::assertSame(8, $row['media_items']);
    }

    /**
     * The fabrication, the sharpest thing the unit suite found, now the other way round.
     *
     * A `.part`, a `.!qB` and a `.crdownload` carry the episode number of the download they are
     * half of, and the series branch of the identity resolver parsed a basename before it asked
     * what the extension was, so three unfinished downloads minted episodes 11, 12 and 13 for a
     * show that has ten. A companion file may now find an episode and never create one, so the
     * three still name 11, 12 and 13 and the show still has ten.
     */
    public function testPartialDownloadsMintNoEpisodeTheShowDoesNotHave(): void
    {
        $row = UnmanicuredFixtures::manifest()['F9'];
        $partials = [];
        foreach (self::family('F9')->files as $file) {
            if ($file->episodes !== [] && !UnmanicuredFixtures::isPrimaryMedia($file->path)
                && !str_ends_with($file->path, '.srt') && !str_ends_with($file->path, '.idx')
                && !str_ends_with($file->path, '.sub')) {
                $partials[] = $file->episodes;
            }
        }

        self::assertSame([[11], [12], [13]], $partials);
        self::assertSame(10, $row['media_entries'], 'a ten-episode show with three partial downloads');
        // The three join the show's own item, which is where the seven pieces of junk that
        // parse no episode at all already sat.
        self::assertSame(13, $row['files_on_title_item']);
    }

    /**
     * The other half of the rule: a sidecar that names an episode the show does have keeps riding
     * that episode's item, which is F1's verdict and what the lab's junk row measures. F9 holds
     * four, an `.en.srt`, an `.eng.forced.srt` and an `.idx` with its `.sub`, and F3's `Subs/`
     * sidecar is the same case one folder deeper.
     */
    public function testASidecarForAnEpisodeThatExistsStillRidesIt(): void
    {
        $f9 = UnmanicuredFixtures::manifest()['F9'];
        $f3 = UnmanicuredFixtures::manifest()['F3'];

        // Nine media files, four sidecars that found their episode, and one sample that is
        // media in its own right and shares episode 1's item.
        self::assertSame(14, $f9['files_with_entry']);
        self::assertSame(10, $f9['media_items'], 'nine entry items and the show item');
        // Five episodes, the sample on episode 1's item and the sidecar on it as well.
        self::assertSame(7, $f3['files_with_entry']);
        self::assertSame(6, $f3['media_items']);
    }

    /**
     * The silent case: fourteen of the eighteen notations yield nothing, and the files
     * land on dedicated items where Season and Episode render empty.
     */
    public function testMostEpisodeNotationsYieldNothing(): void
    {
        $row = UnmanicuredFixtures::manifest()['F6'];

        self::assertSame(18, $row['files']);
        self::assertSame(4, $row['files_with_entry']);
        self::assertSame(14, $row['files_on_dedicated_item']);
    }

    /**
     * The preparer's library parses no episode and no track, because the media type decides that
     * and unknown parses neither. Its videos and audio still take an item each, which is not
     * what one would guess and is what the code does.
     */
    public function testThePreparerLibraryParsesNothingAndStillSplitsItsMedia(): void
    {
        $row = UnmanicuredFixtures::manifest()['F11'];

        self::assertSame('unknown', $row['media_type']);
        self::assertSame(0, $row['files_with_entry']);
        self::assertSame(17, $row['files_on_dedicated_item']);
        self::assertSame(5, $row['files_on_title_item']);
    }

    private static function family(string $key): UnmanicuredFamily
    {
        foreach (UnmanicuredFixtures::families() as $family) {
            if ($family->key === $key) {
                return $family;
            }
        }

        self::fail('No such family: ' . $key);
    }
}
