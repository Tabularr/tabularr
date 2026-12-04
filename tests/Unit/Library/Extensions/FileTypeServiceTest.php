<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Extensions;

use App\Config\SettingsRegistry;
use App\Library\Extensions\FileTypeService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class FileTypeServiceTest extends TestCase
{
    // ---------------------------------------------------------------
    //  getCategory
    // ---------------------------------------------------------------

    public function testGetCategoryVideo(): void
    {
        self::assertSame('video', FileTypeService::getCategory('mkv'));
        self::assertSame('video', FileTypeService::getCategory('MP4'));
        self::assertSame('video', FileTypeService::getCategory('AVI'));
    }

    public function testGetCategoryAudio(): void
    {
        self::assertSame('audio', FileTypeService::getCategory('mp3'));
        self::assertSame('audio', FileTypeService::getCategory('flac'));
    }

    public function testGetCategoryImage(): void
    {
        self::assertSame('image', FileTypeService::getCategory('jpg'));
        self::assertSame('image', FileTypeService::getCategory('png'));
    }

    public function testIsPrimaryAudioExtension(): void
    {
        self::assertTrue(FileTypeService::isPrimaryAudioExtension('flac'));
        self::assertTrue(FileTypeService::isPrimaryAudioExtension('MP3'));
        self::assertTrue(FileTypeService::isPrimaryAudioExtension('m4a'));
        // Sidecars/artwork/cue are never primary tracks.
        self::assertFalse(FileTypeService::isPrimaryAudioExtension('lrc'));
        self::assertFalse(FileTypeService::isPrimaryAudioExtension('jpg'));
        self::assertFalse(FileTypeService::isPrimaryAudioExtension('cue'));
        self::assertFalse(FileTypeService::isPrimaryAudioExtension('mkv'));
    }

    /** Every extension of a category, and only those, each lowercase without the dot. */
    public function testExtensionsInListsOneCategory(): void
    {
        $audio = FileTypeService::extensionsIn(FileTypeService::CATEGORY_AUDIO);

        self::assertContains('mp3', $audio);
        self::assertContains('flac', $audio);
        self::assertNotContains('mkv', $audio);
        self::assertNotContains('cue', $audio);
        foreach ($audio as $extension) {
            self::assertSame(FileTypeService::CATEGORY_AUDIO, FileTypeService::getCategory($extension));
            self::assertSame(strtolower($extension), $extension);
        }
        self::assertSame([], FileTypeService::extensionsIn('no such category'));
    }

    public function testGetCategorySubtitle(): void
    {
        self::assertSame('subtitle', FileTypeService::getCategory('srt'));
        self::assertSame('subtitle', FileTypeService::getCategory('ass'));
    }

    public function testGetCategoryText(): void
    {
        self::assertSame('text', FileTypeService::getCategory('nfo'));
        self::assertSame('text', FileTypeService::getCategory('txt'));
    }

    public function testGetCategoryTorrent(): void
    {
        self::assertSame('torrent', FileTypeService::getCategory('torrent'));
        self::assertSame('torrent', FileTypeService::getCategory('nzb'));
    }

    public function testGetCategoryDisc(): void
    {
        self::assertSame('disc', FileTypeService::getCategory('iso'));
        self::assertSame('disc', FileTypeService::getCategory('img'));
    }

    public function testGetCategoryPlaylist(): void
    {
        self::assertSame('playlist', FileTypeService::getCategory('m3u'));
        self::assertSame('playlist', FileTypeService::getCategory('cue'));
    }

    public function testGetCategoryUnknownReturnsOther(): void
    {
        self::assertSame('other', FileTypeService::getCategory('xyz'));
        self::assertSame('other', FileTypeService::getCategory(''));
    }

    public function testGetCategoryCaseInsensitive(): void
    {
        self::assertSame('video', FileTypeService::getCategory('MKV'));
        self::assertSame('video', FileTypeService::getCategory('Mkv'));
    }

    public function testGetCategoryTrimsWhitespace(): void
    {
        self::assertSame('video', FileTypeService::getCategory('  mkv  '));
    }

    // ---------------------------------------------------------------
    //  getLabel
    // ---------------------------------------------------------------

    public function testGetLabelKnownExtension(): void
    {
        self::assertSame('Matroska Video', FileTypeService::getLabel('mkv'));
        self::assertSame('MP3 Audio', FileTypeService::getLabel('mp3'));
        self::assertSame('SubRip Text', FileTypeService::getLabel('srt'));
        self::assertSame('JPEG Image', FileTypeService::getLabel('jpg'));
        self::assertSame('Plain Text', FileTypeService::getLabel('txt'));
        self::assertSame('ISO Disc Image', FileTypeService::getLabel('iso'));
        self::assertSame('BitTorrent File', FileTypeService::getLabel('torrent'));
        self::assertSame('M3U Playlist', FileTypeService::getLabel('m3u'));
    }

    public function testGetLabelCaseInsensitive(): void
    {
        self::assertSame('Matroska Video', FileTypeService::getLabel('MKV'));
        self::assertSame('Matroska Video', FileTypeService::getLabel('Mkv'));
    }

    public function testGetLabelUnknownFallsBackToCategoryLabel(): void
    {
        // Unknown extension in video "family" → "Video"
        self::assertSame('File', FileTypeService::getLabel('xyz'));
        self::assertSame('File', FileTypeService::getLabel(''));
    }

    // ---------------------------------------------------------------
    //  getInfo
    // ---------------------------------------------------------------

    // ---------------------------------------------------------------
    //  getPanelCategories
    // ---------------------------------------------------------------

    public function testGetPanelCategories(): void
    {
        $categories = FileTypeService::getPanelCategories();
        self::assertArrayHasKey('video', $categories);
        self::assertArrayHasKey('audio', $categories);
        self::assertArrayHasKey('image', $categories);
        self::assertArrayHasKey('subtitle', $categories);

        self::assertSame('Videos', $categories['video']['label']);
        self::assertSame('fa-film', $categories['video']['icon']);
        self::assertSame('Audio', $categories['audio']['label']);
        self::assertSame('fa-music', $categories['audio']['icon']);
    }

    public function testPanelCategoriesOnlyHasFourEntries(): void
    {
        self::assertCount(4, FileTypeService::getPanelCategories());
    }

    // ---------------------------------------------------------------
    //  getMap
    // ---------------------------------------------------------------

    // ---------------------------------------------------------------
    //  Panel categories constant
    // ---------------------------------------------------------------

    public function testPanelCategoriesConstantMatchesGetPanelCategories(): void
    {
        $panel = FileTypeService::PANEL_CATEGORIES;
        self::assertContains('video', $panel);
        self::assertContains('audio', $panel);
        self::assertContains('image', $panel);
        self::assertContains('subtitle', $panel);
        self::assertCount(4, $panel);
    }

    // ---------------------------------------------------------------
    //  The sync this class's docblock claims with SettingsRegistry
    // ---------------------------------------------------------------
    //
    // "Families are kept in sync with SettingsRegistry::FILE_ICON_DEFAULT_MAP color
    // groupings". 87 hand-maintained entries on each side, kept in step by nothing but
    // that sentence. Both maps are keyed by extension and answer different halves of the
    // same question: this one gives a file its category and label, the registry gives it
    // an icon and color. A file listed in only one gets half an identity, and neither
    // side errors. It renders with a generic glyph, or lands in the "other" category and
    // quietly stops matching a category chip in the library stats panel.
    //
    // The same two-copies-one-vocabulary shape shipped a real bug in PreviewableMedia,
    // where the PHP list and its JavaScript counterpart had drifted 21 entries apart. The
    // maps below are in sync today; these tests are what keeps them that way.

    /** Neither map may know an extension the other does not. */
    public function testBothExtensionMapsCoverExactlyTheSameExtensions(): void
    {
        $categorized = array_keys(self::categoryMap());
        $iconised = array_keys(SettingsRegistry::FILE_ICON_DEFAULT_MAP);

        sort($categorized);
        sort($iconised);

        self::assertSame(
            $categorized,
            $iconised,
            "The two extension maps disagree.\n"
            . 'Only categorized: ' . implode(' ', array_diff($categorized, $iconised)) . "\n"
            . 'Only iconised   : ' . implode(' ', array_diff($iconised, $categorized)),
        );
    }

    /**
     * The stronger half of the contract. Matching keys is not enough: an extension can be
     * present in both and still contradict itself. An icon from the audio family against
     * a category of `video`, say, which renders a speaker glyph on a file the panel files
     * under Video.
     *
     * The rule is that a glyph belongs to exactly one category. Several glyphs may share a
     * category (torrents use both fa-magnet and fa-file-arrow-down), but no glyph may span
     * two, so a new entry whose icon family disagrees with its category fails here.
     */
    public function testEachIconGlyphBelongsToExactlyOneCategory(): void
    {
        $categories = self::categoryMap();

        /** @var array<string, array<string, true>> $categoriesByGlyph */
        $categoriesByGlyph = [];
        foreach (SettingsRegistry::FILE_ICON_DEFAULT_MAP as $extension => $spec) {
            $glyph = (string) preg_replace('/-#.*$/', '', $spec);
            $category = $categories[$extension] ?? '(unknown)';
            $categoriesByGlyph[$glyph][$category] = true;
        }

        foreach ($categoriesByGlyph as $glyph => $seen) {
            self::assertCount(
                1,
                $seen,
                sprintf('The %s glyph is used for more than one category: %s.', $glyph, implode(', ', array_keys($seen))),
            );
        }
    }

    /**
     * The floor. Both halves above compare one map against the other, so if the reflection
     * ever came back empty they would compare nothing to nothing and pass.
     */
    public function testBothMapsWereActuallyRead(): void
    {
        self::assertGreaterThanOrEqual(80, count(self::categoryMap()));
        self::assertGreaterThanOrEqual(80, count(SettingsRegistry::FILE_ICON_DEFAULT_MAP));
    }

    /**
     * Extension → category, read out of the private FileTypeService::MAP.
     *
     * Private deliberately. Callers go through getCategory()/getLabel(). So the test
     * reflects rather than restating 87 entries, which would drift from the class exactly
     * the way the class could drift from the registry. Every entry is validated on the way
     * out, so a malformed row fails here instead of silently shaping the comparisons.
     *
     * @return array<string, string>
     */
    private static function categoryMap(): array
    {
        $raw = (new ReflectionClass(FileTypeService::class))->getConstant('MAP');
        self::assertIsArray($raw, 'FileTypeService::MAP is no longer an array constant.');

        $categories = [];
        foreach ($raw as $extension => $entry) {
            self::assertIsString($extension, 'Extensions are the keys of MAP.');
            self::assertIsArray($entry, $extension . ' does not map to [category, label].');
            self::assertArrayHasKey(0, $entry, $extension . ' has no category.');
            self::assertIsString($entry[0], $extension . ' has a non-string category.');
            $categories[$extension] = $entry[0];
        }

        return $categories;
    }
}
