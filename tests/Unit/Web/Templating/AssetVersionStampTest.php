<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Templating;

use App\Web\Templating\AssetVersionStamp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins asset versions and web-root selection independently of the host server. */
final class AssetVersionStampTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The stamp of `export {};`, the first 16 digits of its XXH128 hash. */
    private const string EXAMPLE_STAMP = 'e7d000b03d217d92';

    private mixed $documentRoot = null;

    protected function setUp(): void
    {
        $this->documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->documentRoot === null) {
            unset($_SERVER['DOCUMENT_ROOT']);
        } else {
            $_SERVER['DOCUMENT_ROOT'] = $this->documentRoot;
        }
    }

    /** An existing asset keeps its exact path and carries the hash of its bytes. */
    public function testExistingFileHasTheHashOfItsBytes(): void
    {
        $root = $this->assetRoot();
        $stamp = new AssetVersionStamp($root);

        self::assertSame($root, $stamp->webRoot);
        self::assertSame(substr((string) hash('xxh128', 'export {};'), 0, 16), self::EXAMPLE_STAMP);
        self::assertSame('/assets/example.js?v=' . self::EXAMPLE_STAMP, $stamp->url('/assets/example.js'));
    }

    /**
     * An update writes every file anew, so each has another modification time, and a file whose
     * bytes are the same keeps its URL, which a browser then reads from its cache rather than
     * fetch again. Two files of the same bytes in two roots, as two versions of the app, carry
     * the same stamp.
     */
    public function testAFileWrittenAgainWithTheSameBytesKeepsItsUrl(): void
    {
        $root = $this->assetRoot();
        $stamp = new AssetVersionStamp($root);
        $before = $stamp->url('/assets/example.js');
        file_put_contents($root . '/assets/example.js', 'export {};');
        touch($root . '/assets/example.js', 1700009999);
        $updated = $this->assetRoot();
        touch($updated . '/assets/example.js', 1800000000);

        self::assertSame($before, $stamp->url('/assets/example.js'));
        self::assertSame($before, (new AssetVersionStamp($updated))->url('/assets/example.js'));
    }

    /** Missing assets retain a stable URL without a fabricated version. */
    public function testMissingFileKeepsAnUnstampedUrl(): void
    {
        $stamp = new AssetVersionStamp($this->assetRoot());

        self::assertSame('/assets/missing.js', $stamp->url('/assets/missing.js'));
        self::assertSame('/assets/missing.js', $stamp->url('/assets/missing.js'));
    }

    /** A directory cannot supply an asset version. */
    public function testDirectoryIsNotStamped(): void
    {
        $stamp = new AssetVersionStamp($this->assetRoot());

        self::assertSame('/assets/css/app', $stamp->url('/assets/css/app'));
    }

    /** Each pool keeps its key and order, and a missing file stays unstamped inside its pool. */
    public function testUrlPoolsStampsEveryUrlInEachPool(): void
    {
        $root = $this->assetRoot();
        file_put_contents($root . '/assets/second.js', 'export const second = 2;');
        $second = substr((string) hash('xxh128', 'export const second = 2;'), 0, 16);

        self::assertSame(
            [
                'first' => ['/assets/second.js?v=' . $second, '/assets/missing.js', '/assets/example.js?v=' . self::EXAMPLE_STAMP],
                'empty' => [],
            ],
            (new AssetVersionStamp($root))->urlPools([
                'first' => ['/assets/second.js', '/assets/missing.js', '/assets/example.js'],
                'empty' => [],
            ]),
        );
    }

    /** A worker sees a changed file through the same root value, even at the same size and modification time. */
    public function testChangedFileGetsANewStamp(): void
    {
        $root = $this->assetRoot();
        $stamp = new AssetVersionStamp($root);
        self::assertSame('/assets/example.js?v=' . self::EXAMPLE_STAMP, $stamp->url('/assets/example.js'));
        file_put_contents($root . '/assets/example.js', 'export {1};');
        touch($root . '/assets/example.js', 1700000001);

        self::assertSame('/assets/example.js?v=' . substr((string) hash('xxh128', 'export {1};'), 0, 16), $stamp->url('/assets/example.js'));
    }

    /** An empty file is a valid asset and carries the hash of no bytes. */
    public function testEmptyFileIsStamped(): void
    {
        $root = $this->assetRoot();
        file_put_contents($root . '/assets/example.js', '');

        self::assertSame('/assets/example.js?v=' . substr((string) hash('xxh128', ''), 0, 16), (new AssetVersionStamp($root))->url('/assets/example.js'));
    }

    /** A missing or unrelated server root uses the assets beside the source. */
    #[DataProvider('invalidDocumentRoots')]
    public function testInvalidDocumentRootFallsBackToTheSourceTree(string $kind): void
    {
        unset($_SERVER['DOCUMENT_ROOT']);
        if ($kind === 'empty') {
            $_SERVER['DOCUMENT_ROOT'] = '';
        } elseif ($kind === 'elsewhere') {
            $_SERVER['DOCUMENT_ROOT'] = $this->createTemporaryDirectory('asset-unrelated-root');
        }
        $stamp = AssetVersionStamp::fromServer();
        $root = dirname(__DIR__, 4) . '/web';

        self::assertSame($root, $stamp->webRoot);
        self::assertSame('/assets/css/app/tokens.css?v=' . substr((string) hash_file('xxh128', $root . '/assets/css/app/tokens.css'), 0, 16), $stamp->url('/assets/css/app/tokens.css'));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidDocumentRoots(): iterable
    {
        yield 'unset' => ['unset'];
        yield 'empty' => ['empty'];
        yield 'elsewhere' => ['elsewhere'];
    }

    /** A valid server root takes precedence over the source tree. */
    public function testFromServerUsesTheConfiguredDocumentRoot(): void
    {
        $root = $this->assetRoot();
        $_SERVER['DOCUMENT_ROOT'] = $root;
        $stamp = AssetVersionStamp::fromServer();

        self::assertSame($root, $stamp->webRoot);
        self::assertSame('/assets/example.js?v=' . self::EXAMPLE_STAMP, $stamp->url('/assets/example.js'));
    }

    /** Root selection belongs to each render rather than a worker singleton. */
    public function testEachRenderResolvesItsOwnRoot(): void
    {
        $_SERVER['DOCUMENT_ROOT'] = $this->assetRoot();
        $first = AssetVersionStamp::fromServer();
        $secondRoot = $this->assetRoot();
        file_put_contents($secondRoot . '/assets/example.js', 'export {2};');
        $_SERVER['DOCUMENT_ROOT'] = $secondRoot;
        $second = AssetVersionStamp::fromServer();

        self::assertSame('/assets/example.js?v=' . self::EXAMPLE_STAMP, $first->url('/assets/example.js'));
        self::assertSame('/assets/example.js?v=' . substr((string) hash('xxh128', 'export {2};'), 0, 16), $second->url('/assets/example.js'));
    }

    /** Creates a server root with a known asset version. */
    private function assetRoot(): string
    {
        $root = $this->createTemporaryDirectory('asset-stamp');
        mkdir($root . '/assets/css/app', 0777, true);
        file_put_contents($root . '/assets/example.js', 'export {};');
        touch($root . '/assets/example.js', 1700000000);

        return $root;
    }
}
