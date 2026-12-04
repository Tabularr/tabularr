<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Content\LinkChecker;
use Site\Data\SiteData;
use Site\Http\StaticFiles;
use Site\Release\ReleasePlan;
use Site\Release\ReleaseState;
use Site\Release\ReleaseTree;
use Site\SiteApp;
use Site\View\ProductView;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds the release builder's file list, its refusals and its tree checks.
 */
final class SiteReleaseTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SITE = __DIR__ . '/../../../site';

    public function testThePlanCarriesTheSiteAndWhatTheDevelopmentServerReadsFromTheApp(): void
    {
        $files = (new ReleasePlan(self::SITE))->files();

        foreach (['public/index.php', 'public/.htaccess', 'public/assets/site.css', 'src/SiteApp.php', 'templates/layout.php', 'content/releases.yaml', 'composer.lock', 'public/openapi.json'] as $path) {
            self::assertArrayHasKey($path, $files);
        }
        foreach (StaticFiles::FONTS as $font) {
            self::assertArrayHasKey('public/assets/fonts/' . $font, $files);
        }
        foreach (array_keys(ProductView::LOGOS) as $logo) {
            foreach (ProductView::logoFiles($logo) as $file) {
                self::assertArrayHasKey('public/assets/logos/' . $file, $files);
            }
        }
        foreach ($files as $path => $source) {
            self::assertFileExists($source, "The tree's {$path} has no source.");
        }
    }

    public function testThePlanLeavesOutTheDevelopmentFiles(): void
    {
        $paths = array_keys((new ReleasePlan(self::SITE))->files());

        foreach ($paths as $path) {
            self::assertMatchesRegularExpression('~^(public|src|templates|content)/|^composer\.(json|lock)$~', $path);
        }
        self::assertNotContains('bin/dev-router.php', $paths);
        self::assertNotContains('README.md', $paths);
    }

    public function testACleanMasterWithEveryShotIsARelease(): void
    {
        $state = new ReleaseState('abc123', 'master', [], []);

        self::assertSame([], $state->reasons());
        self::assertSame(
            ['commit' => 'abc123', 'branch' => 'master', 'built' => '2026-11-02T10:00:00Z', 'preview' => false, 'reasons' => []],
            $state->stamp('2026-11-02T10:00:00Z'),
        );
    }

    public function testABranchAChangedFileAndAMissingShotEachMakeAPreview(): void
    {
        $state = new ReleaseState('abc123', 'claude/x', [' M site/README.md', '?? notes.txt'], ['templates/home.php shows the shot hero, which has no file in public/shots/dark/']);

        self::assertSame([
            'The checkout is on claude/x, and a release is cut from master.',
            'The working tree has 2 changed, untracked or ignored files, the first M site/README.md.',
            'templates/home.php shows the shot hero, which has no file in public/shots/dark/',
        ], $state->reasons());
        self::assertTrue($state->stamp('2026-11-02T10:00:00Z')['preview']);
    }

    public function testTheTreeCheckFindsTheRepositoryInEveryFormAPathTakes(): void
    {
        $tree = $this->createTemporaryDirectory('release');
        mkdir($tree . '/data');
        file_put_contents($tree . '/data/forward.php', "<?php return ['a' => 'C:/Work/Repo/site/content'];");
        file_put_contents($tree . '/data/back.txt', 'c:\\work\\repo\\api');
        file_put_contents($tree . '/data/escaped.php', "'C:\\\\Work\\\\Repo\\\\site'");
        file_put_contents($tree . '/data/json.json', '{"p": "C:\\/Work\\/Repo\\/x"}');
        file_put_contents($tree . '/data/clean.php', "<?php return ['a' => 'content/guides'];");

        self::assertSame(
            ['data/back.txt', 'data/escaped.php', 'data/forward.php', 'data/json.json'],
            (new ReleaseTree($tree))->filesNaming('C:\\Work\\Repo'),
        );
    }

    public function testTheTreeCheckFindsAFileAPageLoadsThatTheWebRootLacks(): void
    {
        $tree = $this->createTemporaryDirectory('release');
        mkdir($tree . '/public/assets/fonts', 0o777, true);
        file_put_contents($tree . '/public/assets/site.css', '@font-face { src: url("/assets/fonts/A.woff2") format("woff2"); } .x { background: url(/assets/b.svg); }');
        file_put_contents($tree . '/public/assets/fonts/A.woff2', 'font');
        $release = new ReleaseTree($tree);

        self::assertSame(['/assets/fonts/A.woff2', '/assets/b.svg'], $release->stylesheetFiles());
        self::assertSame(['/assets/b.svg', '/assets/x/../site.css'], $release->missingFromWebRoot([...$release->stylesheetFiles(), '/assets/site.css', '/assets/x/../site.css']));
    }

    public function testTheLinkCheckCollectsEveryFileThePagesLoad(): void
    {
        $data    = SiteData::load(self::SITE);
        $checker = new LinkChecker(new SiteApp(self::SITE, $data), $data);
        $checker->check();

        foreach (['/assets/site.css', '/assets/site.js', '/assets/theme.js', '/assets/logos/plex-on-dark.svg', '/openapi.json'] as $path) {
            self::assertContains($path, $checker->files);
        }
    }

    /**
     * Two builds of one commit give the same bytes, but for the stamp's time of the build, so the logo kit's zip and
     * the preset website's invented library take their dates from the time of the commit and never from the clock.
     */
    public function testTheBuildsDateTheZipAndTheInventedLibraryByTheCommit(): void
    {
        foreach (['site/bin/build-release.php' => 'zip($committed)', 'presets/bin/build.php' => '$builtAt)'] as $script => $use) {
            $code = (string) file_get_contents(self::SITE . '/../' . $script);

            self::assertDoesNotMatchRegularExpression('/(?<![\w>:$])time\(\)/', $code, "{$script} reads the clock.");
            self::assertStringContainsString("['log', '-1', '--format=%ct', 'HEAD']", $code, "{$script} reads the time of the commit.");
            self::assertStringContainsString($use, $code, $script);
        }
    }
}
