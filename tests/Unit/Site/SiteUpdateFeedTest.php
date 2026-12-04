<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Core\AppVersion;
use App\Core\ReleaseFile;
use App\Updates\SignedFeed;
use App\Updates\UpdateFeedVerifier;
use App\Updates\UpdateManifest;
use App\Updates\UpdateManifestParser;
use App\Updates\UpdateSigningKeys;
use PHPUnit\Framework\TestCase;
use Site\Releases\DownloadNames;
use Site\Releases\Platform;
use Site\Releases\ReleaseFile as PublishedFile;
use Site\Releases\Releases;

/**
 * The update feed the website serves, held to the app that reads it and to the download page.
 *
 * Both are published together, so an install is never offered a file the page does not list.
 */
final class SiteUpdateFeedTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The platforms of the download page that offer a file of the feed. */
    private const array PLATFORMS = ['windows' => ReleaseFile::Windows, 'macos' => ReleaseFile::MacApp, 'deb' => ReleaseFile::Deb, 'rpm' => ReleaseFile::Rpm, 'opensuse' => ReleaseFile::Rpm, 'arch' => ReleaseFile::Arch];

    public function testTheServedFeedIsOneTheAppReads(): void
    {
        self::assertSame(AppVersion::WEBSITE . '/updates.json', AppVersion::UPDATE_FEED_URL);
        self::assertInstanceOf(UpdateManifest::class, $this->feed());
    }

    /** The feed and the page name the same files, or neither names any. */
    public function testTheFeedAndTheDownloadPageAgree(): void
    {
        $releases = Releases::load(self::ROOT . '/site/content');
        self::assertInstanceOf(Releases::class, $releases);
        $release = $this->feed()->forChannel(AppVersion::channelKey());
        if ($release === null) {
            self::assertSame([], array_merge(...array_map(static fn(Platform $platform): array => $platform->files, $releases->platforms)), 'The page offers a file the feed withdrew.');
            self::assertSame('', $releases->checksums);

            return;
        }

        // The feed names the build, 0.1.0.20490-beta, and the page the release, 0.1.0-beta.
        self::assertSame($releases->version, preg_replace('/^(\d+\.\d+\.\d+)\.\d+/', '$1', $release->version), 'The feed and the page name other versions.');
        foreach ($releases->platforms as $platform) {
            $kind = self::PLATFORMS[$platform->id] ?? null;
            if ($kind === null) {
                continue;
            }
            $file = $release->file($kind);
            self::assertSame(
                [[$kind->fileName($release->version), $file?->url, $file?->sha256, $file?->bytes]],
                array_map(static fn(PublishedFile $published): array => [$published->name, $published->url, $published->sha256, $published->size], $platform->files),
                $platform->id,
            );
        }
    }

    /** No cache may keep a withdrawn release offered. */
    public function testTheFeedIsServedUncached(): void
    {
        $htaccess = (string) file_get_contents(self::ROOT . '/site/public/.htaccess');

        self::assertMatchesRegularExpression('~<Files "updates\.json">\s+Header set Cache-Control "no-cache"\s+</Files>~', $htaccess);
    }

    /** A page that named a version would go stale, and a wildcard would match two downloads. */
    public function testNoPageNamesAFileItselfOrMatchesOneWithAWildcard(): void
    {
        $releases = Releases::load(self::ROOT . '/site/content');
        self::assertInstanceOf(Releases::class, $releases);
        $texts = ['README.md' => (string) file_get_contents(self::ROOT . '/README.md')];
        foreach ($releases->platforms as $platform) {
            $texts[$platform->id . "'s steps"] = $platform->steps();
        }
        foreach (glob(self::ROOT . '/site/content/*/*/*.md') ?: [] as $page) {
            $texts[basename($page)] = (string) file_get_contents($page);
        }
        self::assertGreaterThan(count($releases->platforms) + 1, count($texts));

        $problems = [];
        foreach ($texts as $where => $text) {
            if (preg_match('~(?:[Tt]abularr[._-]\S*(?:\*|<version>|\d)\S*\.(?:deb|rpm|exe|dmg|zst|tar\.gz)|releases/latest/download)~', $text, $match) === 1) {
                $problems[] = $where . ' has ' . $match[0];
            }
        }

        self::assertSame([], $problems);
    }

    /** Nothing in the app or the site uses the link to whatever release is newest. */
    public function testNothingLinksTheLatestDownload(): void
    {
        $linking = [];
        foreach (['src', 'site/src', 'site/templates', 'site/content', 'web/assets/js', 'desktop/src', 'deploy/homebrew'] as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && in_array($file->getExtension(), ['php', 'js', 'rs', 'md', 'yaml', 'rb'], true)
                    && str_contains((string) file_get_contents($file->getPathname()), 'releases/latest')) {
                    $linking[] = $file->getPathname();
                }
            }
        }

        self::assertSame([], $linking);
    }

    /** A command names the exact published file, and a placeholder before a release and in the app's help. */
    public function testACommandNamesTheExactPublishedFile(): void
    {
        $releases = Releases::from(['version' => '1', 'label' => '1', 'checksums' => '', 'platforms' => [[
            'id' => 'deb', 'name' => 'x', 'picker' => 'x', 'band' => 'x', 'title' => 'x', 'summary' => 'x', 'tested' => '', 'guide' => 'guides/a/b', 'steps' => 'x', 'note' => '',
            'files' => [['name' => ReleaseFile::Deb->fileName('0.1.0.12600-beta'), 'size' => 5, 'sha256' => str_repeat('a', 64), 'url' => 'https://example.test/a.deb']],
        ]]]);
        self::assertInstanceOf(Releases::class, $releases);
        $command = 'apt install ./{file:deb} ./{file:rpm}';

        self::assertSame(
            ['text' => 'apt install ./Tabularr.0.1.0.12600-beta.amd64.deb ./[[the-file-you-saved.rpm]]', 'problems' => []],
            DownloadNames::of($releases)->fill($command),
        );
        self::assertSame('apt install ./[[the-file-you-saved.deb]] ./[[the-file-you-saved.rpm]]', DownloadNames::unpublished()->fill($command)['text']);
        self::assertSame(['names the file of "haiku", which no platform has'], DownloadNames::unpublished()->fill('{file:haiku}')['problems']);
        self::assertSame('{file:haiku}', DownloadNames::unpublished()->fill('{file:haiku}')['text']);
        self::assertSame(DownloadNames::unpublished()->fill($command), DownloadNames::load(__DIR__)->fill($command));
    }

    private function feed(): UpdateManifest
    {
        $opened = new UpdateFeedVerifier(UpdateSigningKeys::fromFile())->open((string) file_get_contents(self::ROOT . '/site/public/updates.json'), []);
        self::assertTrue($opened->isSuccess(), $opened->getMessage());
        $signed = $opened->getValue();
        self::assertInstanceOf(SignedFeed::class, $signed);
        $result = new UpdateManifestParser()->parse($signed->payload);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $manifest = $result->getValue();
        self::assertInstanceOf(UpdateManifest::class, $manifest);

        return $manifest;
    }
}
