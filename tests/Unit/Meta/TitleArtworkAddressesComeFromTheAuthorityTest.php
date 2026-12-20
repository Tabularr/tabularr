<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Only {@see \App\Web\Services\TitleArtworkUrls} gives the address of a title's image, so every
 * page shows the image of the source the authority chose. Seven places once wrote the address
 * themselves and asked the media sources alone, and every poster on the Metadata Matches lists
 * broke on an install where only TMDB held them.
 *
 * `TitleArtworkAddressMustUseAuthorityRule` refuses the builder and the route's path in PHP code.
 * This guard reads every file of `src/`, the views and their markup included, and every script of
 * `web/assets/js/app/`, which PHPStan does not read, and refuses the artwork route's path written
 * anywhere outside the files that own it or only read it.
 */
final class TitleArtworkAddressesComeFromTheAuthorityTest extends TestCase
{
    /**
     * The files that may write the route's path, each with why.
     *
     * @var array<string, string>
     */
    private const array OWNERS = [
        'src/Web/Services/TitleArtworkUrls.php' => 'is the authority',
        'src/Web/Services/ArtworkProxyUrlBuilder.php' => 'writes the addresses for the authority',
        'src/Web/Controllers/MediaArtworkController.php' => 'is the route',
        'src/Web/Routing/ArtworkAndHealthRoutes.php' => 'registers the route',
        'src/Web/Runtime/SlowRequestNames.php' => 'words the Events row of a slow artwork request, and builds no address',
        'web/assets/js/app/picture-retry.js' => 'matches the address a page was given, to ask again for a picture the server was too busy to send',
        'web/assets/js/app/metadata-choices.js' => "matches the address a page was given, to read the title's id from it",
    ];

    /** The folders the guard reads, with the extensions of the files it reads in each. */
    private const array FOLDERS = [
        'src' => ['php', 'js', 'html', 'css', 'json'],
        'web/assets/js/app' => ['js'],
    ];

    /** The route's path segment, which a TheTVDB host name such as `artworks.thetvdb.com` does not match. */
    private const string ROUTE = '#/artwork\b#';

    public function testNoFileOutsideTheAuthorityWritesTheArtworkRoute(): void
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        $read = array_fill_keys(array_keys(self::FOLDERS), 0);
        foreach (self::FOLDERS as $folder => $extensions) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                    continue;
                }
                $relative = $folder . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root . '/' . $folder . '/')));
                if (isset(self::OWNERS[$relative]) || !in_array($file->getExtension(), $extensions, true)) {
                    continue;
                }
                $source = file_get_contents($file->getPathname());
                self::assertIsString($source);
                $read[$folder]++;
                foreach (self::lines($source) as $line) {
                    $found[] = $relative . ':' . $line;
                }
            }
        }

        self::assertGreaterThan(1000, $read['src'], 'The guard read too few source files to prove anything.');
        self::assertGreaterThan(100, $read['web/assets/js/app'], 'The guard read too few scripts to prove anything.');
        self::assertSame([], $found, "These lines write the artwork route's path outside TitleArtworkUrls. Ask TitleArtworkUrls for the address instead:\n" . implode("\n", $found));
    }

    /** Each way of writing the path is found, so the guard cannot pass by reading nothing. */
    #[DataProvider('writings')]
    public function testEachWayOfWritingThePathIsFound(string $source, bool $found): void
    {
        self::assertSame($found, self::lines($source) !== []);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function writings(): iterable
    {
        yield 'a concatenated address' => ["return '/media/' . \$id . '/artwork?type=poster';", true];
        yield 'an interpolated address' => ['return "/media/{$id}/artwork?type=poster";', true];
        yield 'an address in markup' => ['<img src="/media/<?= $id ?>/artwork?type=poster">', true];
        yield 'an address in a script' => ['image.src = `/media/${titleId}/artwork?type=poster`;', true];
        yield 'the route in a comment' => ['// asks /media/{id}/artwork', true];
        yield "TheTVDB's image host" => ["'https://artworks.thetvdb.com/banners/posters/1.jpg'", false];
        yield 'the cache folder by name' => ["CachePaths::directory(\$root, 'database', 'artwork')", false];
    }

    /**
     * The numbers of the lines that write the path.
     *
     * @return list<int>
     */
    private static function lines(string $source): array
    {
        $lines = [];
        foreach (explode("\n", $source) as $index => $line) {
            if (preg_match(self::ROUTE, $line) === 1) {
                $lines[] = $index + 1;
            }
        }

        return $lines;
    }
}
