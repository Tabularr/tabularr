<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\LibraryPathSpelling;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Process\CommandLine;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Pins docs/LIBRARY_SCAN_CONTRACT.md "A linked folder is walked under one path": a path below
 * a link keeps the link's spelling unless a library owns the target. Each case builds a real
 * symbolic link or junction in a temporary directory and removes the link itself before the
 * directory is cleaned up.
 */
final class LibraryPathSpellingLinksTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $base = '';

    /** @var list<string> */
    private array $links = [];

    protected function setUp(): void
    {
        $created = $this->createTemporaryDirectory('tabularr-link-spelling');
        $this->base = PathNormalizer::normalize((string) realpath($created));
        mkdir($this->base . '/library');
        mkdir($this->base . '/outside/Show A/Season 01', 0777, true);
        file_put_contents($this->base . '/outside/Show A/Season 01/Episode One.mkv', 'x');
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->links) as $link) {
            PHP_OS_FAMILY === 'Windows' ? @rmdir($link) : @unlink($link);
        }
        $this->links = [];
        parent::tearDown();
    }

    #[DataProvider('linkKinds')]
    public function testAFileBelowALinkToOutsideEveryLibraryKeepsTheLinkSpelling(string $kind): void
    {
        $this->link($kind, $this->base . '/outside/Show A', $this->base . '/library/Show A (2020)');

        self::assertSame(
            $this->base . '/library/Show A (2020)/Season 01/Episode One.mkv',
            LibraryPathSpelling::canonicalize(
                $this->libraries($this->base . '/library'),
                $this->base . '/library/Show A (2020)/Season 01/Episode One.mkv',
            ),
        );
    }

    #[DataProvider('linkKinds')]
    public function testTheLinkedFolderItselfKeepsTheLinkSpelling(string $kind): void
    {
        $this->link($kind, $this->base . '/outside/Show A', $this->base . '/library/Show A (2020)');

        self::assertSame(
            $this->base . '/library/Show A (2020)',
            LibraryPathSpelling::canonicalize($this->libraries($this->base . '/library'), $this->base . '/library/Show A (2020)'),
        );
    }

    /** A folder a library owns is indexed under its own path, so the link resolves to it. */
    #[DataProvider('linkKinds')]
    public function testALinkToAFolderInsideAnotherLibraryResolvesToThatFolder(string $kind): void
    {
        mkdir($this->base . '/other/Show B', 0777, true);
        file_put_contents($this->base . '/other/Show B/Episode.mkv', 'x');
        $this->link($kind, $this->base . '/other/Show B', $this->base . '/library/Show B');

        self::assertSame(
            $this->base . '/other/Show B/Episode.mkv',
            LibraryPathSpelling::canonicalize(
                $this->libraries($this->base . '/library', $this->base . '/other'),
                $this->base . '/library/Show B/Episode.mkv',
            ),
        );
    }

    /** A `..` after a link is resolved through the link, the way the filesystem reads it. */
    #[DataProvider('linkKinds')]
    public function testAPathWithParentSegmentsAfterALinkResolvesPhysically(string $kind): void
    {
        $this->link($kind, $this->base . '/outside/Show A', $this->base . '/library/Show A (2020)');

        self::assertSame(
            $this->base . '/outside/Show A',
            LibraryPathSpelling::canonicalize(
                $this->libraries($this->base . '/library'),
                $this->base . '/library/Show A (2020)/Season 01/..',
            ),
        );
    }

    /** A library whose configured root is itself a link stores its files under that root. */
    #[DataProvider('linkKinds')]
    public function testALibraryRootThatIsALinkKeepsItsConfiguredSpelling(string $kind): void
    {
        $this->link($kind, $this->base . '/outside', $this->base . '/linked-root');

        self::assertSame(
            $this->base . '/linked-root/Show A/Season 01',
            LibraryPathSpelling::canonicalize($this->libraries($this->base . '/linked-root'), $this->base . '/linked-root/Show A/Season 01'),
        );
    }

    /** A typed path in the wrong case names the rows the walk stored, link name included. */
    #[DataProvider('linkKinds')]
    #[RequiresOperatingSystemFamily('Windows')]
    public function testAMiscasedPathBelowALinkTakesTheDiskCasing(string $kind): void
    {
        mkdir($this->base . '/library/Shows');
        $this->link($kind, $this->base . '/outside/Show A', $this->base . '/library/Shows/Show A (2020)');

        self::assertSame(
            $this->base . '/library/Shows/Show A (2020)/Season 01/Episode One.mkv',
            LibraryPathSpelling::canonicalize(
                $this->libraries($this->base . '/library'),
                $this->base . '/library/SHOWS/show a (2020)/SEASON 01/episode one.MKV',
            ),
        );
    }

    /** A link into a library that is itself reached through a link keeps both link names. */
    #[DataProvider('linkKinds')]
    public function testALinkInsideALinkedFolderKeepsBothLinkSpellings(string $kind): void
    {
        mkdir($this->base . '/extras/Featurettes', 0777, true);
        file_put_contents($this->base . '/extras/Featurettes/Making Of.mkv', 'x');
        $this->link($kind, $this->base . '/outside/Show A', $this->base . '/library/Show A (2020)');
        $this->link($kind, $this->base . '/extras/Featurettes', $this->base . '/outside/Show A/Extras');

        self::assertSame(
            $this->base . '/library/Show A (2020)/Extras/Making Of.mkv',
            LibraryPathSpelling::canonicalize(
                $this->libraries($this->base . '/library'),
                $this->base . '/library/Show A (2020)/Extras/Making Of.mkv',
            ),
        );
    }

    /** A link that no library owns as written resolves to its target, as before. */
    #[DataProvider('linkKinds')]
    public function testALinkOutsideEveryLibraryResolvesToItsTarget(string $kind): void
    {
        $this->link($kind, $this->base . '/outside/Show A', $this->base . '/elsewhere');

        self::assertSame(
            $this->base . '/outside/Show A/Season 01',
            LibraryPathSpelling::canonicalize($this->libraries($this->base . '/library'), $this->base . '/elsewhere/Season 01'),
        );
    }

    /** The link rule reads the library list a second time, so a generator is read once. */
    public function testAGeneratorOfLibrariesServesTheLinkRule(): void
    {
        $this->link('symlink', $this->base . '/outside/Show A', $this->base . '/library/Show A (2020)');
        $libraries = (function (): \Generator {
            yield from $this->libraries($this->base . '/library');
        })();

        self::assertSame(
            $this->base . '/library/Show A (2020)/Season 01',
            LibraryPathSpelling::canonicalize($libraries, $this->base . '/library/Show A (2020)/Season 01'),
        );
    }

    #[DataProvider('linkKinds')]
    public function testResolvedKeepingLinksAnswersTheLinkSpellingOnlyForAnUnownedTarget(string $kind): void
    {
        $this->link($kind, $this->base . '/outside/Show A', $this->base . '/library/Show A (2020)');
        $libraries = $this->libraries($this->base . '/library');
        $linked = $this->base . '/library/Show A (2020)/Season 01';

        self::assertSame($linked, LibraryPathSpelling::resolvedKeepingLinks($libraries, $linked, (string) PathNormalizer::resolveReal($linked)));
        self::assertSame(
            $this->base . '/outside/Show A/Season 01',
            LibraryPathSpelling::resolvedKeepingLinks([], $linked, (string) PathNormalizer::resolveReal($linked)),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function linkKinds(): iterable
    {
        yield 'symlink' => ['symlink'];
        yield 'junction' => ['junction'];
    }

    /** @return list<Library> */
    private function libraries(string ...$roots): array
    {
        $paths = [];
        foreach ($roots as $root) {
            $paths[] = new LibraryPath($root, 'tv', 1, null, false);
        }

        return [new Library('lib', 'Library', '', $paths)];
    }

    private function link(string $kind, string $target, string $link): void
    {
        if ($kind === 'junction') {
            if (PHP_OS_FAMILY !== 'Windows') {
                self::markTestSkipped('Junctions require Windows.');
            }
            $command = implode(' ', array_map(
                static fn(string $argument): string => CommandLine::quoteFor($argument, true),
                ['cmd', '/c', 'mklink', '/J', str_replace('/', '\\', $link), str_replace('/', '\\', $target)],
            ));
            exec($command, $output, $code);
            if ($code !== 0) {
                self::markTestSkipped('Cannot create a junction here.');
            }
        } elseif (!@symlink($target, $link)) {
            self::markTestSkipped('Cannot create a directory symlink here.');
        }
        $this->links[] = $link;
    }
}
