<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Content\Credits;
use Site\Data\SiteData;
use Site\Http\Request;
use Site\Markdown\SnippetRenderer;
use Site\Releases\Platform;
use Site\Releases\ReleaseFile;
use Site\Releases\Releases;
use Site\SiteApp;
use Site\View\ProductView;
use Site\View\Shots;
use Site\View\SiteUrls;
use Site\View\Templates;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds `content/releases.yaml` to its keys, and the download page to what the file says.
 */
final class SiteReleasesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SITE = __DIR__ . '/../../../site';

    public function testTheReleasesFileIsValid(): void
    {
        $releases = Releases::load(self::SITE . '/content');

        self::assertInstanceOf(Releases::class, $releases, implode("\n", is_array($releases) ? $releases : []));
        self::assertSame(['windows', 'macos', 'deb', 'rpm', 'opensuse', 'arch', 'docker'], array_map(static fn(Platform $p): string => $p->id, $releases->platforms));
    }

    /** 510 item 2: the website writes the version as the release is named, such as `0.1.0-beta`, as the preset website does. */
    public function testTheWebsiteWritesTheVersionAsTheReleaseIsNamed(): void
    {
        $releases = Releases::load(self::SITE . '/content');

        self::assertInstanceOf(Releases::class, $releases);
        self::assertSame($releases->version, $releases->label);
    }

    public function testEveryPlatformShowsItsStepsOrWaitsOnItsImage(): void
    {
        $releases = Releases::load(self::SITE . '/content');
        self::assertInstanceOf(Releases::class, $releases);

        foreach ($releases->platforms as $platform) {
            if ($platform->image === '') {
                self::assertStringNotContainsString(Platform::IMAGE_TOKEN, $platform->steps(), $platform->id);
            } else {
                self::assertNotSame('', $platform->steps(), $platform->id);
            }
        }
    }

    public function testEachProblemInTheFileIsNamed(): void
    {
        $platform = $this->platform([]);
        $keys     = $this->platform(['shade' => 'teal', 'title' => ' ']);
        unset($keys['note']);
        $values = $this->platform([
            'id'    => 'Windows',
            'guide' => 'manual/x/y',
            'files' => [['name' => 'a.deb', 'size' => 'big', 'sha256' => 'abc', 'url' => 'http://example.com/a.deb']],
        ]);

        $problems = Releases::from(['version' => '1', 'label' => '1', 'checksums' => 'ftp://x', 'platforms' => [$platform, $keys, $values, $platform]]);

        self::assertSame([
            'releases.yaml platform 2 has the unknown key "shade"',
            'releases.yaml platform 2 has a blank "title"',
            'releases.yaml platform 2 is missing the key "note"',
            'releases.yaml platform 3 has an id that is not lowercase letters, digits and hyphens',
            'releases.yaml platform 3 has a guide that is not a page under guides/',
            'releases.yaml platform 3 file 1 has a size that is not a number of bytes',
            'releases.yaml platform 3 file 1 has a sha256 that is not 64 lowercase hex digits',
            'releases.yaml platform 3 file 1 has a url that is not an https URL',
            'releases.yaml names the platform "deb" twice',
            'releases.yaml has a "checksums" that is not an https URL',
        ], $problems);
        self::assertSame(['releases.yaml is missing the key "platforms"'], Releases::from(['version' => '1', 'label' => '1', 'checksums' => '']));
    }

    /**
     * The website, the preset website, and the feedback website go live at the same time, so the
     * file gives both addresses and both menus link to Presets and the footer to the form.
     */
    public function testTheFileGivesThePresetAndTheFeedbackAddresses(): void
    {
        $data = Yaml::parseFile(self::SITE . '/content/releases.yaml');

        self::assertIsArray($data);
        self::assertSame(SiteUrls::PRESETS, $data['presets'] ?? null);
        self::assertSame(SiteUrls::FEEDBACK, $data['feedback'] ?? null);
        self::assertTrue(Releases::presetsAreLive(self::SITE . '/content'));
        self::assertTrue(Releases::feedbackIsLive(self::SITE . '/content'));
    }

    public function testThePresetWebsitesAddressIsItsOwnOrEmpty(): void
    {
        $releases = static fn(string $presets): Releases|array => Releases::from(['version' => '1', 'label' => '1', 'checksums' => '', 'presets' => $presets, 'platforms' => []]);

        self::assertSame(['releases.yaml lists no platform'], $releases(''));
        self::assertSame(['releases.yaml lists no platform'], $releases('https://presets.tabularr.com'));
        self::assertSame(['releases.yaml has a "presets" that is not https://presets.tabularr.com', ], array_slice((array) $releases('https://example.com'), 0, 1));
    }

    public function testStepsNamingTheImageWaitUntilItIsPublished(): void
    {
        $unpublished = Platform::from($this->platform(['steps' => 'image: {image}']), 'test');
        $published   = Platform::from($this->platform(['steps' => 'image: {image}', 'image' => 'example/app:1']), 'test');

        self::assertInstanceOf(Platform::class, $unpublished);
        self::assertInstanceOf(Platform::class, $published);
        self::assertSame('', $unpublished->steps());
        self::assertSame('image: example/app:1', $published->steps());
    }

    public function testAPlatformWithNoFileShowsNoDownloadButton(): void
    {
        $html = $this->download([]);

        self::assertStringContainsString('Published with the<br>first public release', $html);
        self::assertStringNotContainsString('>Download</a>', $html);
    }

    public function testAPublishedImageShowsItsAddressInsteadOfTheWaitingText(): void
    {
        $html = $this->download([], 'example/app:latest');

        self::assertStringContainsString('<small>example/app:latest<br>64-bit Intel, AMD, or ARM</small>', $html);
        self::assertStringNotContainsString('first public release', $html);
        self::assertStringNotContainsString('>Download</a>', $html);
    }

    public function testAPublishedFileShowsItsDownloadButtonAndSize(): void
    {
        $file = ['name' => 'tabularr_1_amd64.deb', 'detail' => '64-bit', 'size' => 48_200_000, 'sha256' => str_repeat('ab', 32), 'url' => 'https://example.com/tabularr_1_amd64.deb'];
        $html = $this->download([$file]);

        self::assertStringContainsString('<small>tabularr_1_amd64.deb<br>64-bit, 48.2 MB</small>', $html);
        self::assertStringContainsString('<a class="btn primary" href="https://example.com/tabularr_1_amd64.deb">Download</a>', $html);
        self::assertStringContainsString('<p class="checksum">SHA-256 of tabularr_1_amd64.deb <code>' . str_repeat('ab', 32) . '</code></p>', $html);
        self::assertStringNotContainsString('first public release', $html);
    }

    public function testAProblemInTheFileAnswersTheSitesOwn500(): void
    {
        $root = $this->createTemporaryDirectory('site-releases');
        mkdir($root . '/content');
        file_put_contents($root . '/content/' . Releases::FILE, "version: 1\nlabel: [\n");

        $app      = new SiteApp(self::SITE, SiteData::load($root));
        $download = $app->handle(new Request('GET', '/download'));
        $home     = $app->handle(new Request('GET', '/'));

        self::assertSame(500, $download->status);
        self::assertSame(500, $home->status);
        self::assertStringContainsString('<h1>Page not available</h1>', $download->body);
    }

    public function testASizeReadsInTheLargestUnitAtOrAboveOne(): void
    {
        $size = static fn(int $bytes): string => new ReleaseFile('f', '', $bytes, '', '')->sizeLabel();

        self::assertSame('512 bytes', $size(512));
        self::assertSame('1.5 KB', $size(1_500));
        self::assertSame('48.2 MB', $size(48_200_000));
        self::assertSame('1.2 GB', $size(1_200_000_000));
    }

    public function testASnippetEscapesMarkupAndKeepsTheFormatsNames(): void
    {
        $snippets = new SnippetRenderer();

        self::assertSame('&lt;b&gt;x&lt;/b&gt; <code><span class="code-keep">y</span></code> <span class="ui-name">Run Task</span>', $snippets->inline('<b>x</b> `y` *Run Task*'));
        self::assertStringContainsString('<div class="code"><div class="label"><span>Terminal</span>', $snippets->block("```console title=\"Terminal\"\n\$ ls\n```"));
    }

    /**
     * @param list<array<string, mixed>> $files
     */
    private function download(array $files, string $image = ''): string
    {
        $releases = Releases::from([
            'version'   => '1.0.0',
            'label'     => '1.0',
            'checksums' => '',
            'platforms' => [$this->platform(['files' => $files, 'image' => $image])],
        ]);
        self::assertInstanceOf(Releases::class, $releases, implode("\n", is_array($releases) ? $releases : []));

        $view = new ProductView(new Shots(self::SITE . '/public/shots'), $releases, SiteData::load(self::SITE)->menu(), Credits::load(self::SITE . '/content'));

        return new Templates(self::SITE . '/templates')->render('download', $view);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function platform(array $overrides): array
    {
        return [...[
            'id'      => 'deb',
            'name'    => 'Debian',
            'picker'  => 'Debian',
            'band'    => 'A .deb',
            'title'   => 'Debian package',
            'summary' => 'Installs the server.',
            'tested'  => '',
            'guide'   => 'guides/getting-started/debian-and-ubuntu',
            'files'   => [],
            'steps'   => '1. Install it.',
            'note'    => '',
        ], ...$overrides];
    }
}
