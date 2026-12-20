<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use App\Core\Database\Migration\PresetShapes;
use App\Core\Database\SqliteConnection;
use App\Library\TitleTags\TagSets\TagSetFileReader;
use App\MediaTable\Presets\PresetFileReader;
use App\Web\PresetPreview\PresetPreviewFactory;
use App\Web\PresetPreview\PreviewLibrary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PresetSite\Catalog\Catalog;
use PresetSite\Drawer\Drawer;
use PresetSite\Drawer\DrawerDoor;
use PresetSite\Drawer\DrawerFactory;
use PresetSite\Drawer\SiteRules;
use PresetSite\Drawings\DrawMode;
use PresetSite\Drawings\DrawnPreset;
use PresetSite\Drawings\DrawSeal;
use PresetSite\Http\WebRequest;
use PresetSite\Preview\DrawingCorpus;
use PresetSite\Preview\PresetFacts;
use PresetSite\Preview\PreviewFrames;
use PresetSite\Preview\RuleWords;
use PresetSite\Preview\StrictLogger;
use Site\Http\Request;
use Tests\Support\Presets\DrawingTree;
use Tests\Support\Presets\PresetHost;
use Tests\Support\Presets\SamplePresets;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds what the preset website's drawing process takes and refuses, what it answers, and who may ask it.
 */
final class PresetDrawerTest extends TestCase
{
    use CreatesTemporaryDirectories;
    /** The folders under src/ whose classes a preset's drawing loads, which are all the host of the presets site holds. */
    private const array DRAWING_FOLDERS = [
        'Config', 'Config/Model', 'Connections/Bazarr', 'Connections/FileFlows', 'Connections/Jellyfin',
        'Connections/Plex', 'Connections/Registry', 'Connections/Servarr', 'Connections/Tdarr', 'Connections/Tmdb',
        'Connections/Tvdb', 'Connections/Unmanic', 'Core', 'Core/Database', 'Core/Database/Migration',
        'Core/Diagnostics', 'Core/Files', 'Core/Http', 'Core/Lifecycle', 'Core/Logging', 'Core/Models', 'Core/Net',
        'Core/Process', 'Core/Utils', 'Kernel/Definitions', 'Library/Exclusions', 'Library/Extensions',
        'Library/Files', 'Library/Identity', 'Library/Libraries', 'Library/Merge', 'Library/MetadataChoices',
        'Library/References', 'Library/Release', 'Library/Scanner', 'Library/Statistics', 'Library/TitleNames',
        'Library/TitleTags', 'Library/TitleTags/Models', 'Library/TitleTags/TagSets', 'MediaInfo',
        'MediaInfo/Display', 'MediaManager', 'MediaManager/Models', 'MediaManager/Repositories', 'MediaServer',
        'MediaServer/Support', 'MediaTable/Fields', 'MediaTable/Presets', 'MetadataProvider/Details',
        'MetadataProvider/EpisodeMap', 'MetadataProvider/Models', 'MetadataProvider/NextEpisode',
        'MetadataProvider/Support', 'Nfo/Source', 'Web/Models', 'Web/Presenters', 'Web/PresetPreview', 'Web/Query',
        'Web/Repositories', 'Web/Services',
    ];

    private string $tree;

    private Drawer $drawer;

    protected function setUp(): void
    {
        $this->tree = $this->createTemporaryDirectory('presets-drawer');
        mkdir($this->tree . '/private');
        DrawingTree::write($this->tree);
        $this->drawer = DrawerFactory::create($this->tree . '/' . DrawerFactory::FOLDER);
    }

    protected function tearDown(): void
    {
        // Windows deletes no file that is open, and the library is open until its last holder is gone.
        unset($this->drawer);
        gc_collect_cycles();
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function taken(): iterable
    {
        yield 'a style' => [SamplePresets::style(), 'style', ['table', 'card', 'marks']];
        yield 'a filter' => [SamplePresets::filter(), 'filter', ['table', 'card']];
        yield 'columns' => [SamplePresets::column(), 'column', ['table', 'card']];
        yield 'a style with an icon of one character' => [SamplePresets::style(icon: 'utf:★'), 'style', ['table', 'card', 'marks']];
        yield 'a style with a family as its icon' => [SamplePresets::style(icon: 'utf:👨‍👩‍👧‍👦'), 'style', ['table', 'card', 'marks']];
        yield 'a style with a flag' => [SamplePresets::style(icon: 'utf:🇩🇪'), 'style', ['table', 'card', 'marks']];
        yield 'a style with an automatic icon' => [SamplePresets::style(icon: 'auto:file-type'), 'style', ['table', 'card', 'marks']];
        yield 'a style with a HEX color' => [SamplePresets::style(color: '#ff8800'), 'style', ['table', 'card', 'marks']];
        yield 'a name in Cyrillic' => [SamplePresets::filter('Только ремуксы'), 'filter', ['table', 'card']];
        yield 'a filter on a library by its name' => [SamplePresets::file('filter', 'One Library', ['rules' => [['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Movies'], 'by' => 'name']]]), 'filter', ['table', 'card']];
        yield 'a style on a library by its name' => [SamplePresets::style(style: ['columns' => [['source' => 'file', 'field' => 'library_id']], 'operator' => 'eq', 'values' => ['Movies'], 'by' => 'name']), 'style', ['table', 'card', 'marks']];
        yield 'a value with a file’s extension' => [SamplePresets::filter(values: ['x264.mkv', 'S01E01', '5.1', 'H.265']), 'filter', ['table', 'card']];
    }

    /**
     * @param list<string> $drawings
     */
    #[DataProvider('taken')]
    public function testAPresetIsDrawn(string $json, string $kind, array $drawings): void
    {
        $answer = $this->drawer->draw($json);
        $preset = $answer['preset'] ?? self::fail(implode("\n", $answer['problems'] ?? []));

        self::assertSame($kind, $preset['kind']);
        self::assertSame($drawings, array_keys($preset['drawings']));
        self::assertSame('Tabularr 0.1.0-beta', $preset['made_with']);
        foreach ($preset['drawings'] as $html) {
            self::assertStringContainsString(Catalog::THEME_MARK, $html);
            self::assertStringContainsString('href="' . Catalog::ASSETS_MARK . '/preview.css"', $html);
        }
        self::assertInstanceOf(DrawnPreset::class, DrawnPreset::fromAnswer($preset));

        // The file it gives is one Import takes whole, and holds what Import keeps.
        $again = (new PresetFileReader(new PresetShapes(), null))->read($preset['json'], $kind)->getValue();
        $first = (new PresetFileReader(new PresetShapes(), null))->read($json, $kind)->getValue();
        self::assertSame([], $again->notes);
        self::assertSame(self::withoutIds($first->config), self::withoutIds($again->config));
    }

    /** @return iterable<string, array{string, string}> */
    public static function refused(): iterable
    {
        yield 'no JSON' => ['{', 'The preset could not be read. Its text is not valid JSON.'];
        yield 'another file' => ['{"a":1}', 'This file is not a Media Table preset.'];
        yield 'text that is not UTF-8' => ["{\"name\":\"\xFF\"}", 'The preset could not be read. Its text is not valid JSON.'];
        yield 'a deep text' => [str_repeat('[', 600) . str_repeat(']', 600), 'The preset could not be read. Its text is not valid JSON.'];
        yield 'a part Import leaves out' => [SamplePresets::file('column', 'A', [['key' => 'file.filename'], ['key' => 'nothing.here']]), 'Column 2: “nothing.here” is not a column this version knows. The column was left out.'];
        yield 'a later format' => ['{"version":99,"preset_type":"style","name":"A","config":{"styles":[]}}', 'The preset is in format 99, and this version reads up to format 1.'];
        yield 'a name with a hidden character' => [SamplePresets::style("Quiet\u{200B}Quality"), 'The preset name has characters that do not show. They were removed.'];
        yield 'a name with an address' => [SamplePresets::filter('See example.com'), 'The name has an address in it.'];
        yield 'a name of two alphabets' => [SamplePresets::filter("Pl\u{0435}x Marks"), 'The name has a word that mixes two alphabets.'];
        yield 'a label with an address' => [SamplePresets::column(label: 'https://evil.example/x'), 'The name of column 1 has an address in it.'];
        yield 'a label with markup is text, with an address it is refused' => [SamplePresets::column(label: '<a href=//evil.example>x</a> a@evil.example'), 'The name of column 1 has an address in it.'];
        yield 'a value with an address' => [SamplePresets::filter(values: ['www.evil.example']), 'Rule 1: the value “www.evil.example” has an address in it.'];
        yield 'a library by its number' => [SamplePresets::file('filter', 'One Library', ['rules' => [['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['1']]]]), 'Rule 1 names a library by a number that means something only on the installation that wrote the file.'];
        yield 'a library whose name is an address' => [SamplePresets::file('filter', 'One Library', ['rules' => [['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['www.evil.example'], 'by' => 'name']]]), 'Rule 1: the value “www.evil.example” has an address in it.'];
        yield 'a library’s config key' => [SamplePresets::file('filter', 'One Library', ['rules' => [['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Movies'], 'by' => 'name', 'keys' => ['movies']]]]), 'Rule 1: “keys” is not a part of a rule this version knows.'];
        yield 'a value of a style with an address' => [SamplePresets::style(style: ['values' => ['http://a.b']]), 'Style 1: the value “http://a.b” has an address in it.'];
        yield 'an Only When value with an address' => [SamplePresets::style(style: ['when' => [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['http://a.b']]]]), 'Style 1, Only When rule 1: the value “http://a.b” has an address in it.'];
        foreach (['si-plex', 'sh-plex', 'mdi-star', 'ti-brand-netflix', 'fa-github', 'fa-nothing-here'] as $icon) {
            yield 'the icon ' . $icon => [SamplePresets::style(icon: $icon), "Style 1: the icon “{$icon}” does not come with Tabularr. Icons from an online catalog or a logo set are not taken."];
        }
        yield 'an icon in a color one cannot see' => [SamplePresets::style(icon: 'fa-star-#ffffff00'), 'Style 1: the icon “fa-star-#ffffff00” does not come with Tabularr. Icons from an online catalog or a logo set are not taken.'];
        foreach (['#ffffff00', '#fff0', 'rebeccapurple'] as $color) {
            yield 'the color ' . $color => [SamplePresets::style(color: $color), "Style 1: “{$color}” is not taken as a color. Use one of Tabularr’s own colors or a HEX value such as #ff8800."];
        }
        yield 'a color that is none' => [SamplePresets::style(color: 'transparent'), 'Style 1: “transparent” is not a color. Its fill color was removed.'];
        yield 'a color with more in it' => [SamplePresets::style(color: 'red;position:fixed'), 'Style 1: “red;position:fixed” is not a color. Its fill color was removed.'];
        yield 'a scale with a named color' => [SamplePresets::style(style: ['columns' => [['source' => 'file', 'field' => 'file_size']], 'operator' => 'gt', 'values' => ['1'], 'decoration' => ['display' => ['as' => 'bar', 'scale' => ['red', 'blue']]]]), 'Style 1: “red” is not taken as a color. Use one of Tabularr’s own colors or a HEX value such as #ff8800.'];
        yield 'a rule with no value' => [SamplePresets::filter(values: []), 'Rule 1: “release.quality_name” has no value.'];
        yield 'a value that is no date' => [SamplePresets::file('filter', 'New', ['rules' => [['source' => 'file', 'field' => 'file_mtime', 'operator' => 'gt', 'values' => ['1080p']]]]), 'Rule 1: “file.file_mtime” cannot read its value, because “1080p” is not a date.'];
        yield 'a style with no value' => [SamplePresets::style(style: ['values' => []]), 'No style of this preset can be used. Style 1 has no value.'];
        yield 'a task’s results' => [SamplePresets::style(style: ['columns' => [['source' => 'task_result', 'field' => 'match']], 'operator' => 'eq', 'values' => ['match']]), 'It names a column of a task’s results, which only that run can show.'];
    }

    #[DataProvider('refused')]
    public function testAPresetIsRefusedWithTheReason(string $json, string $problem): void
    {
        $answer = $this->drawer->draw($json);

        self::assertContains($problem, $answer['problems'] ?? []);
    }

    public function testATagSetIsDrawnWithTheInventedTitlesEachRuleTags(): void
    {
        $answer = $this->drawer->draw(SamplePresets::tagSet());
        $preset = $answer['preset'] ?? self::fail(implode("\n", $answer['problems'] ?? []));

        self::assertSame('tag_set', $preset['kind']);
        self::assertSame(['table', 'card'], array_keys($preset['drawings']));
        self::assertSame('Tabularr 0.1.0-beta', $preset['made_with']);
        self::assertSame([['label' => 'Remux', 'group' => 'Video'], ['label' => 'Atmos', 'group' => 'No group']], $preset['facts']['columns']);
        self::assertSame([['field' => 'Remux', 'operator' => 'gives', 'values' => 'Remux', 'join' => ''], ['field' => 'Atmos', 'operator' => 'gives', 'values' => 'Atmos', 'join' => ''], ], $preset['facts']['rules']);
        self::assertGreaterThan(0, $preset['facts']['matches']);
        self::assertSame([], $preset['facts']['empty']);
        $table = $preset['drawings']['table'];
        self::assertStringContainsString('<div class="tagset-name">Remux</div>', $table);
        self::assertStringContainsString('The Salt Meridian', $table, 'The remux of the invented library is tagged.');
        self::assertStringContainsString('class="title-tag-chip"', $table);
        self::assertStringContainsString('href="' . Catalog::ASSETS_MARK . '/preview.css"', $table);
        self::assertInstanceOf(DrawnPreset::class, DrawnPreset::fromAnswer($preset));

        // The file it gives is the set Import reads whole, without the source it was sent with.
        $again = (new TagSetFileReader())->read($preset['json']);
        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertSame((new TagSetFileReader())->read(SamplePresets::tagSet())->getValue()->config(), $again->getValue()->config());
    }

    /**
     * The page sizes a tag set's frame to the height its drawing measures, so a measure that falls short leaves its
     * last rules behind a scroll inside the frame. `frame.css` lays a header of 36 pixels, each rule of three lines in
     * 60 pixels of text, 17 of padding, and a border of 1, and the last rule without its border. Twelve rules of three
     * lines are 971 pixels in a browser at the width the page gives the frame.
     */
    public function testATagSetsMeasureHoldsEveryRuleWithItsBorder(): void
    {
        /** @var array{config: array{rules: list<array<string, mixed>>}} $file */
        $file = json_decode(SamplePresets::tagSet(), true, flags: JSON_THROW_ON_ERROR);
        $rule = $file['config']['rules'][0];
        $file['config']['rules'] = array_map(static fn(int $n): array => ['name' => "Remux {$n}"] + $rule, range(1, 12));
        $answer = $this->drawer->draw((string) json_encode($file, JSON_THROW_ON_ERROR));
        $preset = $answer['preset'] ?? self::fail(implode("
", $answer['problems'] ?? []));

        $laid = 36 + 11 * (60 + 17 + 1) + (60 + 17);
        self::assertGreaterThanOrEqual($laid, $preset['facts']['marks'], 'The frame would hide part of the last rule.');
        self::assertLessThanOrEqual($laid + 20, $preset['facts']['marks'], 'The frame would show an empty band under the rules.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedTagSets(): iterable
    {
        yield 'a link to a connection' => [SamplePresets::tagSet(tag: ['links' => [['remote_key' => '7']]]), 'Tag 1 holds “links”. A tag set never carries a link to a connection.'];
        yield 'a connection' => [SamplePresets::tagSet(config: ['connections' => [['config_key' => 'sonarr']]]), 'The set holds “connections”. A tag set never carries a connection.'];
        yield 'a send' => [SamplePresets::tagSet(rule: ['sends' => [['connection' => 2]]]), 'Rule 1 holds “sends”. A tag set never sends to a connection.'];
        yield 'a safety policy' => [SamplePresets::tagSet(config: ['policies' => [['name' => 'Keep']]]), 'The set holds “policies”. A tag set never carries a safety policy.'];
        yield 'a rule that is on' => [SamplePresets::tagSet(rule: ['enabled' => true]), 'Rule 1 holds “enabled”. Every rule of a tag set arrives turned off.'];
        yield 'a library' => [SamplePresets::tagSet(rule: ['conditions' => [['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Movies'], 'by' => 'name']]]), 'Rule 1, condition 1 reads Library. A tag set never names a library.'];
        yield 'a folder of a library' => [SamplePresets::tagSet(rule: ['conditions' => [['source' => 'file', 'field' => 'file_path', 'operator' => 'starts_with', 'values' => ['/mnt/user/Movies']]]]), 'Rule 1, condition 1 holds the folder “/mnt/user/Movies”. A tag set never names a library.'];
        yield 'an icon from a logo set' => [SamplePresets::tagSet(tag: ['icon' => 'fa-github']), 'Tag 1: the icon “fa-github” does not come with Tabularr. Icons from an online catalog or a logo set are not taken.'];
        yield 'a label with an address' => [SamplePresets::tagSet(tag: ['label' => 'See example.com']), 'Tag 1 has an address in it.'];
        yield 'a value with an address' => [SamplePresets::tagSet(rule: ['conditions' => [['source' => 'file', 'field' => 'filename', 'operator' => 'contains', 'values' => ['www.evil.example']]]]), 'Rule 1, condition 1: the value “www.evil.example” has an address in it.'];
        yield 'a name of two alphabets' => [SamplePresets::tagSet("Pl\u{0435}x Marks"), 'The name has a word that mixes two alphabets.'];
    }

    #[DataProvider('refusedTagSets')]
    public function testATagSetThatCarriesWhatItMayNotIsRefusedWithTheReason(string $json, string $problem): void
    {
        $answer = $this->drawer->draw($json);

        self::assertContains($problem, $answer['problems'] ?? [], implode("\n", $answer['problems'] ?? []));
    }

    public function testATagSetIsRefusedWhereTheAppThatDrawsHasNone(): void
    {
        $folder  = $this->tree . '/' . DrawerFactory::FOLDER;
        $words   = new RuleWords($folder);
        $library = new PreviewLibrary(new SqliteConnection($folder . '/' . DrawerFactory::LIBRARY, SQLITE3_OPEN_READONLY));
        $frames  = new PreviewFrames(PresetPreviewFactory::create($library, new StrictLogger()), $words, Catalog::ASSETS_MARK);
        $drawer  = new Drawer(new PresetFileReader(new PresetShapes(), null), new SiteRules([]), $frames, new PresetFacts($words));

        self::assertSame(['problems' => [Drawer::NO_TAG_SETS]], $drawer->draw(SamplePresets::tagSet()));
        self::assertArrayHasKey('preset', $drawer->draw(SamplePresets::filter()), 'Every other kind is drawn as before.');
        unset($drawer, $frames);
        $library->getDb()->close();
    }

    public function testMarkupInATextIsDrawnAsText(): void
    {
        $answer = $this->drawer->draw(SamplePresets::column(label: '"><script>alert(1)</script><img src=x onerror=y>'));
        $html   = implode('', $answer['preset']['drawings'] ?? []);

        self::assertNotSame('', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testAtMostTwelveProblemsAreNamed(): void
    {
        $answer = $this->drawer->draw(SamplePresets::filter(values: array_map(static fn(int $i): string => "www.a{$i}.example", range(1, 50))));

        self::assertCount(12, $answer['problems'] ?? []);
    }

    public function testAFileThatNamesNoMakerStaysSo(): void
    {
        $answer = $this->drawer->draw('{"version":1,"preset_type":"column","name":"A","config":[{"key":"file.filename","enabled":true}]}');
        $preset = $answer['preset'] ?? self::fail('It was not taken.');

        self::assertSame('', $preset['made_with']);
        self::assertStringNotContainsString('made_with', $preset['json']);
    }

    public function testTheDoorLetsOnlyTheSitesOwnRequestIn(): void
    {
        $now  = PresetHost::NOW;
        $seal = DrawSeal::make($this->tree);
        self::assertNotNull($seal);
        $body = SamplePresets::filter();

        self::assertSame(200, $this->ask($body, $seal->headers($body, $now), $now));
        self::assertSame(200, $this->ask($body, $seal->headers($body, $now), $now + 60));
        self::assertSame(403, $this->ask($body, $seal->headers($body, $now), $now + 61), 'An old request was let in.');
        self::assertSame(403, $this->ask($body . ' ', $seal->headers($body, $now), $now), 'Another body was let in.');
        self::assertSame(403, $this->ask($body, [], $now));
        self::assertSame(403, $this->ask($body, ['x-draw-time: ' . $now, 'x-draw-seal: ' . hash_hmac('sha256', $now . "\n\n" . $body, '')], $now));
        self::assertSame(403, $this->ask($body, $seal->headers($body, $now), $now, 'GET'));
        $large = str_repeat(' ', DrawSeal::MAX_BYTES + 1);
        self::assertSame(403, $this->ask($large, $seal->headers($large, $now), $now));

        unlink($this->tree . '/private/draw.key');
        self::assertSame(403, $this->ask($body, ['x-draw-time: ' . $now, 'x-draw-seal: ' . hash_hmac('sha256', $now . "\n\n" . $body, '')], $now), 'Without a key anyone is let in.');
    }

    public function testTheSealCoversWhatIsAskedOfTheDrawing(): void
    {
        $seal = DrawSeal::make($this->tree);
        self::assertNotNull($seal);
        $body = SamplePresets::file('column', 'A', [['key' => 'file.filename', 'enabled' => true], ['key' => 'nothing.here', 'enabled' => true]]);

        $whole = self::named($seal->headers($body, PresetHost::NOW));
        self::assertSame(['problems'], array_keys($this->said($body, $whole)));
        $part = $this->said($body, self::named($seal->headers($body, PresetHost::NOW, DrawMode::Part)));
        self::assertIsArray($part['preset'] ?? null);
        $drawn = DrawnPreset::fromAnswer($part['preset']);
        self::assertInstanceOf(DrawnPreset::class, $drawn);
        self::assertSame(['Column 2: “nothing.here” is not a column this version knows. The column was left out.'], $drawn->notes);
        self::assertSame(['problems' => []], $this->said($body, ['x-draw-mode' => 'part'] + $whole), 'A request is sealed for another drawing than it asks for.');
        self::assertSame(['problems' => []], $this->said($body, array_diff_key($whole, ['x-draw-mode' => ''])));
    }

    public function testTheKeyIsMadeOnceAndKept(): void
    {
        self::assertNotNull(DrawSeal::make($this->tree));
        $key = (string) file_get_contents($this->tree . '/private/draw.key');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $key);
        DrawSeal::make($this->tree);
        self::assertSame($key, (string) file_get_contents($this->tree . '/private/draw.key'));
        self::assertNull(DrawSeal::make($this->createTemporaryDirectory('presets-drawer')));
    }

    public function testAKeyThatWasNotWrittenWholeIsMadeAgain(): void
    {
        $file = $this->tree . '/' . DrawSeal::FILE;
        file_put_contents($file, '');
        self::assertNull(DrawSeal::make($this->tree), 'A key that another request writes at this moment was taken away.');
        touch($file, time() - 60);
        self::assertNotNull(DrawSeal::make($this->tree));
        self::assertSame(64, strlen((string) file_get_contents($file)));
    }

    public function testTheProcessOpensNoOtherFileOfTheHost(): void
    {
        $tree = $this->createTemporaryDirectory('presets-shut');
        foreach (['public', 'drawer', 'private/log', 'src', 'site/src'] as $folder) {
            mkdir($tree . '/' . $folder, recursive: true);
        }
        copy(__DIR__ . '/../../../presets/public/draw.php', $tree . '/public/draw.php');
        foreach (['private/config.json', 'private/draw.key', 'drawer/icons.json', 'src/A.php', 'site/src/B.php', 'outside.txt', 'private/backup.sql'] as $name) {
            file_put_contents($tree . '/' . $name, 'text');
        }
        // What the process loads first, in place of the classes that draw.
        file_put_contents($tree . '/drawer/autoload.php', '<?php foreach (["private/config.json", "private/draw.key", "drawer/icons.json", "src/A.php", "site/src/B.php", "outside.txt", "private/backup.sql"] as $name) { print $name . " " . (@file_get_contents(dirname(__DIR__) . "/" . $name) === "text" ? "read" : "shut") . "\n"; } print @file_put_contents(dirname(__DIR__) . "/private/log/a.log", "x") === 1 ? "log" : "no log"; exit;');
        exec('"' . PHP_BINARY . '" "' . $tree . '/public/draw.php"', $lines);
        self::assertSame(['private/config.json shut', 'private/draw.key read', 'drawer/icons.json read', 'src/A.php read', 'site/src/B.php read', 'outside.txt shut', 'private/backup.sql shut', 'log'], $lines);
    }

    public function testWhatGoesWrongIsWrittenDownWithoutTheText(): void
    {
        $seal = DrawSeal::make($this->tree);
        self::assertNotNull($seal);
        file_put_contents($this->tree . '/drawer/icons.json', '[');
        $body   = SamplePresets::filter('A secret name');
        $answer = (new DrawerDoor($this->tree, PresetHost::NOW))->answer(new WebRequest(new Request('POST', '/draw.php'), headers: self::named($seal->headers($body, PresetHost::NOW)), body: $body));

        self::assertSame(500, $answer->status);
        self::assertSame('{"problems":[]}', $answer->body);
        $log = (string) file_get_contents($this->tree . '/private/log/2026-12.log');
        self::assertStringContainsString('A preset could not be drawn: ', $log);
        self::assertStringNotContainsString('secret', $log);
    }

    public function testAnAnswerThatIsNoPresetIsNotOne(): void
    {
        $good = ['kind' => 'filter', 'name' => 'a', 'json' => '{}', 'made_with' => '', 'facts' => [], 'drawings' => ['table' => 'x', 'card' => 'y', 'other' => 'z']];
        $read = DrawnPreset::fromAnswer($good);
        self::assertInstanceOf(DrawnPreset::class, $read);
        self::assertSame(['table', 'card'], array_keys($read->drawings));
        foreach ([['kind' => 'track'], ['name' => null], ['drawings' => ['table' => 'x']], ['drawings' => null]] as $change) {
            self::assertNull(DrawnPreset::fromAnswer($change + $good));
        }
        self::assertSame('Its preview is too large to show. Use fewer columns.', DrawnPreset::fromAnswer(['drawings' => ['table' => str_repeat('x', 3_200_000), 'card' => '']] + $good));
    }

    /** The folder on the host holds what a drawing loads, and nothing of what the app does with a library. */
    public function testOnlyWhatADrawingLoadsTravels(): void
    {
        $root    = dirname(__DIR__, 3);
        $process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'memory_limit=1G', $root . '/presets/bin/record-drawing.php', $root, $this->tree . '/drawer'], [1 => ['pipe', 'w'], 2 => ['file', $this->tree . '/errors', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        self::assertSame(0, proc_close($process), (string) file_get_contents($this->tree . '/errors'));
        $record = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($record);

        self::assertGreaterThan(200, $record['drawn']);
        self::assertIsArray($record['files']);
        self::assertContains('src/MediaTable/Presets/PresetFileReader.php', $record['files']);
        self::assertContains('src/Core/Database/Migration/PresetShapes.php', $record['files']);
        self::assertContains('src/MediaTable/Presets/FilterValueCheck.php', $record['files']);
        self::assertContains('src/Library/Exclusions/ExtensionListParser.php', $record['files'], 'A tag set whose rule names its files, as the starter rules that come with Tabularr do, cannot be drawn on the host.');
        self::assertContains('src/Core/Database/LikePattern.php', $record['files'], 'A filter rule escapes the text it matches through the one LIKE helper.');
        // One more helper beside those a drawing loads changes nothing the host must not hold, so the
        // folders are held by name, and the count only to a bound that a whole new part of the app passes.
        $folders = array_values(array_unique(array_map(static fn(string $file): string => substr(dirname($file), strlen('src/')), array_filter($record['files'], is_string(...)))));
        self::assertSame([], array_values(array_diff($folders, self::DRAWING_FOLDERS)), 'A drawing loads a part of the app it did not load before. Add its folder to DRAWING_FOLDERS when a preset needs it on the host.');
        self::assertLessThan(400, count($record['files']), 'A drawing loads much more of the app than it did.');
        self::assertIsArray($record['refused']);
        self::assertSame(
            ['Rule 1: “file.file_size” has no value.', 'Rule 1: “file.file_mtime” cannot read its value, because “1080p” is not a date.'],
            array_values(preg_grep('/no value|cannot read its/', array_filter($record['refused'], is_string(...))) ?: []),
            'A made up preset holds a value its field does not read.',
        );
        self::assertSame([], array_values(preg_grep('~^src/(?:Auth|Backup|Tasks|MediaProcessing|Web/Controllers|Core/Process/(?!WindowsLongPath)|Core/Database/Schema|Kernel/Bootstrap)~', array_filter($record['files'], is_string(...))) ?: []));
    }

    /**
     * The made up tag sets use every key a tag set's file may hold for a group, a tag, and a rule, because the host
     * holds only the classes that drawing them loads, so a key they leave out can need a class the host then lacks.
     */
    public function testTheMadeUpTagSetsUseEveryKeyOfATagSetsFile(): void
    {
        $used = ['groups' => [], 'tags' => [], 'rules' => []];
        foreach (DrawingCorpus::files() as $json) {
            // Some of the made up files are no JSON, which the drawing refuses.
            $file = json_decode($json, true);
            if (!is_array($file) || ($file['preset_type'] ?? '') !== 'tag_set' || !is_array($file['config'] ?? null)) {
                continue;
            }
            foreach (array_keys($used) as $part) {
                foreach (is_array($file['config'][$part] ?? null) ? $file['config'][$part] : [] as $row) {
                    $used[$part] += is_array($row) ? array_fill_keys(array_keys($row), true) : [];
                }
            }
        }
        $reader = new \ReflectionClass(TagSetFileReader::class);
        foreach (['groups' => 'GROUP_KEYS', 'tags' => 'TAG_KEYS', 'rules' => 'RULE_KEYS'] as $part => $constant) {
            $keys = $reader->getConstant($constant);
            self::assertIsArray($keys);
            $unused = array_values(array_filter($keys, static fn(mixed $key): bool => !is_string($key) || !isset($used[$part][$key])));
            self::assertSame([], $unused, 'No made up tag set uses these keys of its ' . $part . '.');
        }
    }

    /**
     * What the door says to a request.
     *
     * @param array<string, string> $headers
     * @return array<array-key, mixed>
     */
    private function said(string $body, array $headers): array
    {
        return (array) json_decode((new DrawerDoor($this->tree, PresetHost::NOW))->answer(new WebRequest(new Request('POST', '/draw.php'), headers: $headers, body: $body))->body, true);
    }

    /**
     * @param list<string> $headers
     */
    private function ask(string $body, array $headers, int $at, string $method = 'POST'): int
    {
        return (new DrawerDoor($this->tree, $at))->answer(new WebRequest(new Request($method, '/draw.php'), headers: self::named($headers), body: $body))->status;
    }

    /**
     * @param list<string> $headers
     * @return array<string, string>
     */
    private static function named(array $headers): array
    {
        $named = [];
        foreach ($headers as $header) {
            [$name, $value] = explode(': ', $header, 2) + [1 => ''];
            $named[$name]   = $value;
        }

        return $named;
    }

    private static function withoutIds(mixed $part): mixed
    {
        if (!is_array($part)) {
            return $part;
        }
        unset($part['id']);

        return array_map(self::withoutIds(...), $part);
    }
}
