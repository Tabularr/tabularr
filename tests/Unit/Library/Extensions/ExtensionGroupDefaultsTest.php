<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Extensions;

use App\Config\SettingsRegistry;
use App\Library\Exclusions\ExtensionListParser;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Extensions\ExtensionGroupDefaults;
use App\Library\Extensions\FileTypeService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DeclaredCatalogs;

final class ExtensionGroupDefaultsTest extends TestCase
{
    public function testOverridesKeepZeroExtensionsAndRemoveBlanks(): void
    {
        self::assertSame(['0', 'mkv'], ExtensionGroupDefaults::merge(['custom' => ['', '0', 'MKV', '0']])['custom']);
    }

    // BUILT_IN_GROUPS

    public function testBuiltInGroupsContainsExpectedCategories(): void
    {
        $groups = ExtensionGroupDefaults::BUILT_IN_GROUPS;

        self::assertArrayHasKey('video', $groups);
        self::assertArrayHasKey('audio', $groups);
        self::assertArrayHasKey('subtitle', $groups);
        self::assertArrayHasKey('image', $groups);
    }

    public function testBuiltInVideoGroupContainsCommonExtensions(): void
    {
        $videoExts = ExtensionGroupDefaults::BUILT_IN_GROUPS['video'];

        self::assertContains('mkv', $videoExts);
        self::assertContains('mp4', $videoExts);
        self::assertContains('avi', $videoExts);
        self::assertContains('vob', $videoExts);
        self::assertContains('ogv', $videoExts);
    }

    /**
     * The four panel categories must match FileTypeService membership. `text` is a
     * skip-list vocabulary and is allowed to differ.
     */
    public function testBuiltInGroupMembershipMatchesFileTypeServiceForPanelCategories(): void
    {
        $map = DeclaredCatalogs::fileTypes();
        foreach (FileTypeService::PANEL_CATEGORIES as $category) {
            $fromType = [];
            foreach ($map as $ext => $info) {
                if ($info[0] === $category) {
                    $fromType[] = $ext;
                }
            }
            $fromGroup = ExtensionGroupDefaults::BUILT_IN_GROUPS[$category];
            sort($fromType);
            $sortedGroup = $fromGroup;
            sort($sortedGroup);
            self::assertSame($fromType, $sortedGroup, $category . ' group drifted from FileTypeService');
        }
    }

    /**
     * A disc image is a movie or episode file to Radarr, Sonarr, Jellyfin and Emby, so the
     * enrichment default names the `disc` group and such a file gets their data.
     */
    public function testTheEnrichmentDefaultEnrichesDiscImagesAndNotTheirMetadata(): void
    {
        $disc = ExtensionGroupDefaults::BUILT_IN_GROUPS['disc'];
        self::assertSame(['img', 'iso'], $disc);
        foreach ($disc as $extension) {
            self::assertSame(FileTypeService::CATEGORY_DISC, FileTypeService::getCategory($extension));
            self::assertFalse(FileTypeService::isPrimaryMediaExtension($extension), $extension . ' would join a conversion task');
        }

        $policy = ScanExclusionPolicy::fromLists(
            [],
            [],
            [],
            [],
            [],
            ExtensionListParser::parse(
                SettingsRegistry::defaultFor('library.enrich.only_extensions'),
                ExtensionGroupDefaults::BUILT_IN_GROUPS,
            ),
        );

        self::assertFalse($policy->suppressesEnrichment('/media/Videos/Documentary/Loose Change (2009)/Loose Change.img'));
        self::assertFalse($policy->suppressesEnrichment('/media/Videos/Movies/A Movie (2001)/A Movie.ISO'));
        self::assertFalse($policy->suppressesEnrichment('/media/Videos/Movies/A Movie (2001)/A Movie.mkv'));
        self::assertTrue($policy->suppressesEnrichment('/media/Videos/Movies/A Movie (2001)/BDMV/index.bdmv'));
        self::assertTrue($policy->suppressesEnrichment('/media/Videos/Movies/A Movie (2001)/movie.nfo'));
    }

    public function testBuiltInAudioGroupContainsCommonExtensions(): void
    {
        $audioExts = ExtensionGroupDefaults::BUILT_IN_GROUPS['audio'];

        self::assertContains('mp3', $audioExts);
        self::assertContains('flac', $audioExts);
        self::assertContains('aac', $audioExts);
    }

    public function testTextGroupKeepsBinaryDatabaseFilesOut(): void
    {
        $groups = ExtensionGroupDefaults::BUILT_IN_GROUPS;

        self::assertArrayNotHasKey('database', $groups);
        self::assertNotContains('db', $groups['text']);
        self::assertContains('nfo', $groups['text']);
        self::assertContains('sfv', $groups['text']);
    }

    /**
     * WavPack and Monkey's Audio are audio on both sides.
     *
     * A copy of a real library holds five albums, 40 `.wv` and 17 `.ape` files, whose only
     * entry-linked items came from the identity resolver reaching the entry branch before it
     * asked what the extension was. Once a companion file may no longer mint an entry, those
     * albums keep their track lists only while these two extensions carry media, and
     * enrichment reaches them only while `@audio` names them, which is the
     * `library.enrich.only_extensions` default.
     */
    public function testWavPackAndMonkeysAudioAreAudio(): void
    {
        $audioExts = ExtensionGroupDefaults::BUILT_IN_GROUPS['audio'];

        self::assertContains('wv', $audioExts);
        self::assertContains('ape', $audioExts);
        self::assertTrue(FileTypeService::isPrimaryMediaExtension('wv'));
        self::assertTrue(FileTypeService::isPrimaryMediaExtension('ape'));
    }

    /**
     * The music formats the music tag tasks write are audio on both sides, so a scan indexes them
     * without a person adding them to the `audio` group.
     *
     * @return iterable<string, array{string}>
     */
    public static function musicTagExtensions(): iterable
    {
        foreach (['mpc', 'spx', 'tak', 'ofr', 'm4b', 'aifc', 'dsf'] as $extension) {
            yield $extension => [$extension];
        }
    }

    #[DataProvider('musicTagExtensions')]
    public function testEveryMusicTagFormatIsAudio(string $extension): void
    {
        self::assertContains($extension, ExtensionGroupDefaults::BUILT_IN_GROUPS['audio']);
        self::assertSame(FileTypeService::CATEGORY_AUDIO, FileTypeService::getCategory($extension));
        self::assertTrue(FileTypeService::isPrimaryAudioExtension($extension));
    }

    // isBuiltIn()

    public function testIsBuiltInReturnsTrueForBuiltInGroup(): void
    {
        self::assertTrue(ExtensionGroupDefaults::isBuiltIn('video'));
        self::assertTrue(ExtensionGroupDefaults::isBuiltIn('audio'));
        self::assertTrue(ExtensionGroupDefaults::isBuiltIn('subtitle'));
        self::assertTrue(ExtensionGroupDefaults::isBuiltIn('image'));
    }

    public function testIsBuiltInReturnsFalseForCustomGroup(): void
    {
        self::assertFalse(ExtensionGroupDefaults::isBuiltIn('my-custom-group'));
        self::assertFalse(ExtensionGroupDefaults::isBuiltIn('archives'));
    }

    // getBuiltInGroup()

    public function testGetBuiltInGroupReturnsExtensionsForExistingGroup(): void
    {
        $exts = ExtensionGroupDefaults::getBuiltInGroup('video');
        self::assertNotEmpty($exts);
        self::assertContains('mkv', $exts);
    }

    public function testGetBuiltInGroupReturnsEmptyForMissingGroup(): void
    {
        $exts = ExtensionGroupDefaults::getBuiltInGroup('nonexistent');
        self::assertSame([], $exts);
    }

    // merge()

    public function testMergeReturnsBuiltInWhenNoOverrides(): void
    {
        $merged = ExtensionGroupDefaults::merge([]);

        self::assertEquals(ExtensionGroupDefaults::BUILT_IN_GROUPS, $merged);
    }

    public function testMergeAppliesUserOverrides(): void
    {
        $overrides = ['video' => ['custom-ext']];
        $merged = ExtensionGroupDefaults::merge($overrides);

        self::assertSame(['custom-ext'], $merged['video']);
    }

    public function testMergeAddsNewGroup(): void
    {
        $overrides = ['archives' => ['zip', 'rar']];
        $merged = ExtensionGroupDefaults::merge($overrides);

        self::assertArrayHasKey('archives', $merged);
        self::assertSame(['zip', 'rar'], $merged['archives']);
        // Built-in groups are preserved
        self::assertArrayHasKey('video', $merged);
    }

    public function testMergeNormalizesOverrideExtensions(): void
    {
        $overrides = ['video' => [' MKV ', 'MP4', 'mkv']]; // duplicate + whitespace + uppercase

        $merged = ExtensionGroupDefaults::merge($overrides);

        self::assertSame(['mkv', 'mp4'], $merged['video']);
    }

    public function testMergeSkipsNonArrayOverrides(): void
    {
        $overrides = ['video' => 'not-an-array']; // invalid override

        /** @phpstan-ignore argument.type */
        $merged = ExtensionGroupDefaults::merge($overrides);

        // video should still be the built-in list
        self::assertEquals(ExtensionGroupDefaults::BUILT_IN_GROUPS['video'], $merged['video']);
    }
}
