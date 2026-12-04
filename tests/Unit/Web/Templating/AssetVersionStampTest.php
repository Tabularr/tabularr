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

    /** An existing asset keeps the exact path and decimal file modification stamp. */
    public function testExistingFileHasItsModificationStamp(): void
    {
        $root = $this->assetRoot();
        $stamp = new AssetVersionStamp($root);

        self::assertSame($root, $stamp->webRoot);
        self::assertSame('/assets/example.js?v=1700000000', $stamp->url('/assets/example.js'));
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
        touch($root . '/assets/second.js', 1700000005);

        self::assertSame(
            [
                'first' => ['/assets/second.js?v=1700000005', '/assets/missing.js', '/assets/example.js?v=1700000000'],
                'empty' => [],
            ],
            (new AssetVersionStamp($root))->urlPools([
                'first' => ['/assets/second.js', '/assets/missing.js', '/assets/example.js'],
                'empty' => [],
            ]),
        );
    }

    /** A worker sees an updated file through the same root value. */
    public function testModifiedFileGetsANewStamp(): void
    {
        $root = $this->assetRoot();
        $stamp = new AssetVersionStamp($root);
        self::assertSame('/assets/example.js?v=1700000000', $stamp->url('/assets/example.js'));
        touch($root . '/assets/example.js', 1700000001);

        self::assertSame('/assets/example.js?v=1700000001', $stamp->url('/assets/example.js'));
    }

    /** A zero timestamp is a valid file version. */
    public function testZeroModificationTimeIsStamped(): void
    {
        $root = $this->assetRoot();
        touch($root . '/assets/example.js', 0);

        self::assertSame('/assets/example.js?v=0', (new AssetVersionStamp($root))->url('/assets/example.js'));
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
        self::assertSame('/assets/css/app/tokens.css?v=' . filemtime($root . '/assets/css/app/tokens.css'), $stamp->url('/assets/css/app/tokens.css'));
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
        self::assertSame('/assets/example.js?v=1700000000', $stamp->url('/assets/example.js'));
    }

    /** Root selection belongs to each render rather than a worker singleton. */
    public function testEachRenderResolvesItsOwnRoot(): void
    {
        $_SERVER['DOCUMENT_ROOT'] = $this->assetRoot();
        $first = AssetVersionStamp::fromServer();
        $secondRoot = $this->assetRoot();
        touch($secondRoot . '/assets/example.js', 1700000002);
        $_SERVER['DOCUMENT_ROOT'] = $secondRoot;
        $second = AssetVersionStamp::fromServer();

        self::assertSame('/assets/example.js?v=1700000000', $first->url('/assets/example.js'));
        self::assertSame('/assets/example.js?v=1700000002', $second->url('/assets/example.js'));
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
