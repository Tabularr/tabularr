<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Core\Utils\ProcessUtils;
use App\Web\Http\FileHandoff;
use App\Web\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A whole file goes to the web server by a root and an encoded path, so no PHP thread waits on
 * the stream, and the Caddyfile reads exactly the names the code writes.
 */
final class FileHandoffTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The app looks for bash once a process, and an earlier test may have asked under a PATH of its own. */
    protected function setUp(): void
    {
        (new \ReflectionProperty(ProcessUtils::class, 'bashPath'))->setValue(null, null);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function paths(): iterable
    {
        yield 'posix' => ['/mnt/share1/Films/Big Film (2020)/a b.mkv', '/', '/mnt/share1/Films/Big%20Film%20%282020%29/a%20b.mkv'];
        yield 'names that read as a query or a fragment' => ['/media/What?/#1 100%.mkv', '/', '/media/What%3F/%231%20100%25.mkv'];
        yield 'drive' => ['C:\\Media\\Films\\a.mkv', 'C:/', '/Media/Films/a.mkv'];
        yield 'drive, forward slashes' => ['D:/Films/a.mkv', 'D:/', '/Films/a.mkv'];
        yield 'unc' => ['\\\\nas\\media share\\Films\\a.mkv', '//nas/media share', '/Films/a.mkv'];
        yield 'unc past MAX_PATH' => ['\\\\?\\UNC\\nas\\media\\Films\\a.mkv', '//nas/media', '/Films/a.mkv'];
        yield 'drive past MAX_PATH' => ['\\\\?\\C:\\Films\\a.mkv', 'C:/', '/Films/a.mkv'];
        yield 'not utf-8' => ["/media/caf\xE9.mkv", '/', '/media/caf%E9.mkv'];
        yield 'a long name with a tilde' => ['/media/Ep~1 with a long name.mkv', '/', '/media/Ep~1%20with%20a%20long%20name.mkv'];
        yield 'a tilde in a folder name' => ['/media/A~1/a.mkv', '/', '/media/A~1/a.mkv'];
    }

    #[DataProvider('paths')]
    public function testAPathSplitsIntoTheRootAndAnEncodedPath(string $path, string $root, string $encoded): void
    {
        $handoff = FileHandoff::of($path, windows: true);

        self::assertNotNull($handoff);
        self::assertSame($root, $handoff->root);
        self::assertSame($encoded, $handoff->path);
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        yield 'relative' => ['Films/a.mkv'];
        yield 'a line break, which a header cannot carry' => ["/media/a\nb.mkv"];
        yield 'a parent step' => ['/media/../etc/passwd'];
        yield 'an empty name' => ['/media//a.mkv'];
        yield 'the root alone' => ['/'];
        yield 'a share root alone' => ['//nas/media'];
        yield 'empty' => [''];
        yield 'a short name with a tilde, which Windows file_server refuses' => ['C:\\Media\\Ep~1.mkv'];
        yield 'a short name with a tilde and trailing dots' => ['/media/Ep~1.mkv. .'];
        yield 'a colon, which Windows file_server reads as a data stream' => ['/media/a:b.mkv'];
    }

    /** A path the server could not be told exactly is streamed by PHP. */
    #[DataProvider('refused')]
    public function testAPathTheServerCannotBeToldIsNotHandedOff(string $path): void
    {
        self::assertNull(FileHandoff::of($path, windows: true));
        self::assertNull(FileHandoff::of($path, windows: false));
    }

    /**
     * On Linux and macOS a backslash is part of a name, so `a\b.mkv` is one file and `a/b.mkv`
     * another. Taken for a separator, the server would stream a file PHP never checked.
     */
    public function testABackslashInAPosixNameIsNotHandedOff(): void
    {
        self::assertNull(FileHandoff::of('/media/Films/a\\b.mkv', windows: false));
        self::assertSame('/Films/a.mkv', FileHandoff::of('C:\\Films\\a.mkv', windows: true)?->path);
        self::assertSame('/media/Films/a.mkv', FileHandoff::of('/media/Films/a.mkv', windows: false)?->path);
    }

    /** Only the variable the Caddyfile sets says the server takes files. */
    public function testOnlyTheMarkerSaysTheServerTakesFiles(): void
    {
        self::assertTrue(FileHandoff::serverTakesFiles([FileHandoff::MARKER => '1']));
        self::assertFalse(FileHandoff::serverTakesFiles([]));
        self::assertFalse(FileHandoff::serverTakesFiles([FileHandoff::MARKER => '0']));
        self::assertFalse(FileHandoff::serverTakesFiles(['HTTP_' . FileHandoff::MARKER => '1']), 'A client cannot set it.');
    }

    /** The server writes the length and the range itself, and keeps every other header. */
    public function testTheServerWritesTheLengthAndTheRange(): void
    {
        $headers = FileHandoff::of('/media/a.mkv')?->headers([
            'Content-Type' => 'video/x-matroska',
            'Accept-Ranges' => 'bytes',
            'Content-Length' => '100',
            'Content-Range' => 'bytes 0-99/200',
            'Content-Disposition' => 'attachment',
        ]);

        self::assertSame([
            'Content-Type' => 'video/x-matroska',
            'Content-Disposition' => 'attachment',
            FileHandoff::ROOT_HEADER => '/',
            FileHandoff::PATH_HEADER => '/media/a.mkv',
        ], $headers);
    }

    /** A whole file is handed off, a header added later keeps it so, and a preview is not. */
    public function testAWholeFileIsHandedOffAndAPreviewIsNot(): void
    {
        $file = $this->createTemporaryDirectory('file-handoff') . '/a.mp4';
        file_put_contents($file, 'abc');

        $whole = Response::serveFile($file, 'video/mp4');
        self::assertNotNull($whole->fileHandoff());
        self::assertNotNull($whole->withHeader('Content-Disposition', 'attachment')->fileHandoff());
        self::assertNull(Response::serveFile($file, 'text/plain', 10)->fileHandoff());
    }

    /** The Caddyfile matches on, routes by and strips the headers this class writes, and sets its marker. */
    public function testTheCaddyfileReadsTheNamesTheCodeWrites(): void
    {
        $template = (string) file_get_contents(__DIR__ . '/../../../../Caddyfile.template');

        self::assertStringContainsString('@file_handoff header ' . FileHandoff::PATH_HEADER . ' *', $template);
        self::assertStringContainsString('rewrite * {resp.header.' . FileHandoff::PATH_HEADER . '}', $template);
        self::assertStringContainsString('root {resp.header.' . FileHandoff::ROOT_HEADER . '}', $template);
        self::assertStringContainsString('header -' . FileHandoff::ROOT_HEADER, $template);
        self::assertStringContainsString('header -' . FileHandoff::PATH_HEADER, $template);
        self::assertStringContainsString('env ' . FileHandoff::MARKER . ' 1', $template);
        self::assertStringContainsString("\t\tnot header_regexp Range " . Response::ONE_RANGE . "\n", $template, 'A Range PHP ignores is dropped, so the whole file answers as from PHP.');
        self::assertStringContainsString('request_header @not_one_range -Range', $template);
    }
}
