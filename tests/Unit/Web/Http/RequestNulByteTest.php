<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Core\Http\InputNulByteRefusals;
use App\Web\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * A text from a request that holds a NUL byte reads as not sent, because PHP 8.6's stat calls
 * throw a ValueError for such a path where PHP 8.5 returns false, and no field of a form, a
 * query, or a route holds one honestly. A route or a task that reads a path therefore refuses
 * it as a missing path on both versions, before it reaches `is_file()` or `is_dir()`.
 *
 * A request from outside, in its query, its form, its JSON body, or its route, has such a text
 * left out where it is taken in, so the raw readers read it as not sent too, and its refusal is
 * held for the kernel to log.
 *
 * Mirrors: src/Web/Http/Request.php
 */
final class RequestNulByteTest extends TestCase
{
    protected function setUp(): void
    {
        InputNulByteRefusals::take();
    }

    protected function tearDown(): void
    {
        InputNulByteRefusals::take();
    }

    public function testAStringWithANulByteReadsAsNotSentFromEveryPlace(): void
    {
        $path = "/media/tv\0/../secret";
        $request = new Request('POST', '/x', ['folder' => $path], [], ['target' => $path], ['name' => $path]);

        self::assertSame('', $request->getStringQuery('folder'));
        self::assertSame('fallback', $request->getStringQuery('folder', 'fallback'));
        self::assertNull($request->getStringQueryOrNull('folder'));
        self::assertSame('', $request->getStringInput('target'));
        self::assertNull($request->getStringInputOrNull('target'));
        self::assertNull($request->getStringInputIfSent('target'));
        self::assertSame('', $request->getStringRoute('name'));
        self::assertSame('', $request->getStringInput('folder'));
    }

    public function testAStringWithoutANulByteReadsAsSent(): void
    {
        $request = new Request('POST', '/x', ['folder' => '/media/tv'], [], ['target' => 'Show (2020) '], ['name' => 'a']);

        self::assertSame('/media/tv', $request->getStringQuery('folder'));
        self::assertSame('Show (2020) ', $request->getStringInput('target'));
        self::assertSame('a', $request->getStringRoute('name'));
    }

    public function testAQueryParameterWithTheByteIsNotSent(): void
    {
        $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/ui/folder?folder_path=%2Fm%00&page=2'];
        $request = Request::fromInputs($server, ['folder_path' => "/m\0", 'page' => '2', 'ids' => ['1', "2\0"]], [], [], static fn(): string => '');

        self::assertSame(['page' => '2', 'ids' => ['1']], $request->getQueryParams());
        self::assertNull($request->getQueryParam('folder_path'));
        $taken = InputNulByteRefusals::take();
        self::assertCount(2, $taken);
        self::assertStringStartsWith('A query parameter of the request GET /ui/folder at `folder_path`, /m\0,', $taken[0]->getMessage());
    }

    /**
     * A path the page encodes once more passes the request's sweep as the text `%00` and turns
     * into a NUL byte only when it is decoded again, so that decode is swept too and logged.
     */
    public function testAQueryParameterDecodedOnceMoreWithTheByteIsNotSentAndIsLogged(): void
    {
        $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/partials/folder-events?path=%2Fm%2500'];
        $request = Request::fromInputs($server, ['path' => '/m%00'], [], [], static fn(): string => '');
        $firstDecode = InputNulByteRefusals::take();
        self::assertSame([], $firstDecode, 'The first decode holds no NUL byte.');

        self::assertSame('', $request->getDecodedStringQuery('path'));
        $taken = InputNulByteRefusals::take();
        self::assertCount(1, $taken);
        self::assertStringStartsWith('The query parameter path of the request GET /partials/folder-events, decoded once more, /m\0,', $taken[0]->getMessage());
    }

    public function testAQueryParameterDecodedOnceMoreWithoutTheByteReadsDecoded(): void
    {
        $request = new Request('GET', '/x', ['path' => '/media/Caf%C3%A9 %26 Co']);

        self::assertSame('/media/Café & Co', $request->getDecodedStringQuery('path'));
        self::assertSame('', (new Request('GET', '/x'))->getDecodedStringQuery('path'));
        self::assertSame([], InputNulByteRefusals::take());
    }

    public function testAFormFieldWithTheByteIsNotSentToARawReader(): void
    {
        $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/ui/upload/start'];
        $request = Request::fromInputs($server, [], ['names' => ['a.srt', "b\0.srt", 'c.srt'], 'destination_dir' => '/m'], [], static fn(): string => '');

        self::assertSame(['a.srt', 'c.srt'], $request->getInputParam('names'));
        self::assertSame(['names' => ['a.srt', 'c.srt'], 'destination_dir' => '/m'], $request->getBodyParams());
        $taken = InputNulByteRefusals::take();
        self::assertCount(1, $taken);
        self::assertStringStartsWith('A field of the request POST /ui/upload/start at `names[1]`, b\0.srt,', $taken[0]->getMessage());
    }

    public function testATextInAJsonBodyWithTheEscapedByteIsNotSent(): void
    {
        $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/api/v1/files', 'CONTENT_TYPE' => 'application/json'];
        $request = Request::fromInputs($server, [], [], [], static fn(): string => '{"paths":["/m/a.mkv","/m/b\u0000.mkv"],"note":"x"}');

        self::assertSame(['paths' => ['/m/a.mkv'], 'note' => 'x'], $request->getBodyParams());
        self::assertSame(['/m/a.mkv'], $request->getBodyParam('paths'));
        $taken = InputNulByteRefusals::take();
        self::assertCount(1, $taken);
        self::assertStringStartsWith('A field of the request POST /api/v1/files at `paths[1]`, /m/b\0.mkv,', $taken[0]->getMessage());
    }

    public function testAFormBodyReadByHandWithTheByteIsNotSent(): void
    {
        $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/ui/save'];
        $request = Request::fromInputs($server, [], [], [], static fn(): string => 'folder=%2Fm%00x&kind=movie');

        self::assertSame(['kind' => 'movie'], $request->getBodyParams());
        self::assertCount(1, InputNulByteRefusals::take());
    }

    public function testARouteParameterWithTheByteIsNotSent(): void
    {
        $request = Request::fromInputs(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/ui/x'], [], [], [], static fn(): string => '')
            ->withRouteParams(['name' => "a\0", 'id' => '4']);

        self::assertNull($request->getRouteParam('name'));
        self::assertSame(['id' => '4'], $request->getRouteParams());
        self::assertCount(1, InputNulByteRefusals::take());
    }

    public function testARequestWithNoByteHoldsNoRefusal(): void
    {
        $request = Request::fromInputs(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/ui/x', 'CONTENT_TYPE' => 'application/json'], ['a' => 'b'], [], [], static fn(): string => '{"ids":[1,2,3]}');

        self::assertSame(['ids' => [1, 2, 3]], $request->getBodyParams());
        self::assertSame([], InputNulByteRefusals::take());
    }
}
