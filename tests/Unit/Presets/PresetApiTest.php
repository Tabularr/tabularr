<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use PHPUnit\Framework\TestCase;
use PresetSite\Api\PublicApi;
use PresetSite\Catalog\Catalog;
use PresetSite\Http\WebRequest;
use PresetSite\PresetApp;
use PresetSite\View\Pages;
use Site\Http\Request;
use Site\Http\Response;
use Site\View\SiteUrls;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds what the preset website's API answers Tabularr without a database.
 */
final class PresetApiTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ROOT = __DIR__ . '/../../..';

    private PresetApp $app;

    protected function setUp(): void
    {
        $this->app = $this->app("{
  \"name\": \"HDR\"
}
");
    }

    public function testAnAnswerIsPlainDataThatNoCacheKeeps(): void
    {
        foreach ([PublicApi::LIST, '/api/2/presets/aaaaaaaa.json', '/api/2/presets/bbbbbbbb.json'] as $path) {
            $response = $this->get($path);
            self::assertSame(['application/json; charset=utf-8', 'no-store', 'nosniff'], [$response->headers['Content-Type'], $response->headers['Cache-Control'], $response->headers['X-Content-Type-Options']], $path);
            self::assertArrayNotHasKey('Access-Control-Allow-Origin', $response->headers, 'Another website’s page reads the answer.');
            self::assertSame([], $response->cookies);
        }
    }

    public function testEveryOtherAddressIsNotFound(): void
    {
        foreach (['/api/', '/api/2/', '/api/3/index.json', '/api/2/index.json/', '/api/2/presets/aaaaaaaa', '/api/2/presets/AAAAAAAA.json', "/api/2/presets/aaaaaaaa.json\n", '/api/2/presets/../index.json', '/api/2/collections/', '/api/2/collections/AAAAAAAA.json'] as $path) {
            $response = $this->get($path);
            self::assertSame([404, "{\"version\":2,\"error\":\"not-found\"}\n"], [$response->status, $response->body], $path);
        }
    }

    /** The API answers its second version alone, so an address of the first answers not found to every method. */
    public function testTheFirstVersionIsNotFound(): void
    {
        foreach (['/api/1/', '/api/1/index.json', '/api/1/presets/aaaaaaaa.json', '/api/1/presets/aaaaaaaa/saved', '/api/1/collections/aaaaaaaa.json'] as $path) {
            foreach (['GET', 'HEAD', 'POST', 'PUT'] as $method) {
                $response = $this->app->handle(WebRequest::get($path, method: $method));
                self::assertSame([404, $method === 'HEAD' ? '' : "{\"version\":2,\"error\":\"not-found\"}\n"], [$response->status, $response->body], $method . ' ' . $path);
                self::assertArrayNotHasKey('Allow', $response->headers, $method . ' ' . $path);
            }
        }
    }

    /**
     * An address of the API in another case, or with a slash written as `%2F`, is no address of it either, so it
     * answers not found to every method too, and never as one of the website's pages.
     */
    public function testTheAPIInAnotherCaseOrWithAnEncodedSlashIsNotFound(): void
    {
        foreach (['/API/1/index.json', '/Api/2/index.json', '/API/2/presets/aaaaaaaa/saved', '/api%2F1%2Findex.json', '/api%2f2%2findex.json', '/API%2F2/index.json'] as $path) {
            foreach (['GET', 'HEAD', 'POST', 'PUT', 'OPTIONS'] as $method) {
                $response = $this->app->handle(WebRequest::get($path, method: $method));
                self::assertSame([404, $method === 'HEAD' ? '' : "{\"version\":2,\"error\":\"not-found\"}\n"], [$response->status, $response->body], $method . ' ' . $path);
                self::assertArrayNotHasKey('Allow', $response->headers, $method . ' ' . $path);
            }
        }
    }

    /**
     * An address that starts with more than one slash, as the server gives it in `REQUEST_URI`, reaches the API its
     * path names. It was read as a host name, so `//api/1/index.json` answered the website's page that is not there,
     * and 405 to every other method, and `///api/1/index.json` answered the gallery.
     */
    public function testAnAddressThatStartsWithSeveralSlashesReachesTheAPI(): void
    {
        $saved   = [$_GET, $_POST, $_SERVER['REQUEST_URI'] ?? null, $_SERVER['REQUEST_METHOD'] ?? null];
        $answers = [];
        $twins   = [];
        try {
            $_GET = $_POST = [];
            foreach (['//api/1/index.json', '///api/1/index.json', '//api/1/presets/aaaaaaaa/saved', '//api/2/index.json'] as $uri) {
                foreach (['GET', 'POST'] as $method) {
                    [$_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD']] = [$uri, $method];
                    $response                                              = $this->app->handle(WebRequest::fromGlobals(WebRequest::API_KEYS));
                    $twin                                                  = $this->app->handle(WebRequest::get('/' . ltrim($uri, '/'), method: $method));
                    $answers[$method . ' ' . $uri]                         = [$response->status, $response->headers['Content-Type'] ?? '', $response->body];
                    $twins[$method . ' ' . $uri]                           = [$twin->status, $twin->headers['Content-Type'] ?? '', $twin->body];
                }
            }
        } finally {
            [$_GET, $_POST, $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD']] = $saved;
        }

        self::assertSame($twins, $answers, 'Each answers as the address with one slash does.');
        $notFound = [404, 'application/json; charset=utf-8', "{\"version\":2,\"error\":\"not-found\"}\n"];
        self::assertSame($notFound, $answers['POST ///api/1/index.json']);
        self::assertSame([200, 'application/json; charset=utf-8'], array_slice($answers['GET //api/2/index.json'], 0, 2));
    }

    /**
     * The first part of the list has one address, so the address a later part has names no part with the number 1,
     * with a mark or without one, and answers not found to every method as any address that is none of the API's.
     */
    public function testTheFirstPartOfTheListHasOneAddress(): void
    {
        foreach ([[], ['list' => '0123456789abcdef']] as $query) {
            foreach (['GET', 'HEAD', 'POST'] as $method) {
                $response = $this->app->handle(WebRequest::get('/api/2/index/1.json', $query, $method));
                self::assertSame([404, $method === 'HEAD' ? '' : "{\"version\":2,\"error\":\"not-found\"}
"], [$response->status, $response->body], $method . ' ' . json_encode($query));
                self::assertArrayNotHasKey('Allow', $response->headers, $method);
            }
        }
    }

    /** The folder of the API without its slash is no page of the website either, in any case. */
    public function testTheAPIsFolderWithoutItsSlashIsNotFound(): void
    {
        foreach (['/api', '/API', '/Api'] as $path) {
            foreach (['GET', 'HEAD', 'POST', 'OPTIONS'] as $method) {
                $response = $this->app->handle(WebRequest::get($path, method: $method));
                self::assertSame([404, $method === 'HEAD' ? '' : "{\"version\":2,\"error\":\"not-found\"}
"], [$response->status, $response->body], $method . ' ' . $path);
                self::assertArrayNotHasKey('Allow', $response->headers, $method . ' ' . $path);
            }
        }
        foreach (['/apis', '/api-docs', '/apix/2/index.json'] as $path) {
            self::assertStringStartsWith('text/html', $this->get($path)->headers['Content-Type'] ?? '', $path . ' is a page of the website that is not there.');
        }
    }

    /** No cache keeps the answer to a method an address does not take, as it keeps no other answer of the API. */
    public function testARefusedMethodIsKeptByNoCache(): void
    {
        foreach (['POST ' . PublicApi::LIST, 'PUT /api/2/presets/aaaaaaaa.json', 'GET /api/2/presets/aaaaaaaa/saved', 'DELETE /api/2/collections/aaaaaaaa.json'] as $asked) {
            [$method, $path] = explode(' ', $asked);
            $refused         = $this->app->handle(WebRequest::get($path, method: $method));
            self::assertSame([405, 'no-store'], [$refused->status, $refused->headers['Cache-Control'] ?? ''], $asked);
        }
    }

    public function testItIsOnlyReadButForASave(): void
    {
        foreach ([PublicApi::LIST, '/api/2/presets/aaaaaaaa.json'] as $path) {
            $refused = $this->app->handle(WebRequest::get($path, method: 'POST'));
            self::assertSame([405, 'GET, HEAD'], [$refused->status, $refused->headers['Allow']], $path);
            $head = $this->app->handle(WebRequest::get($path, method: 'HEAD'));
            self::assertSame([200, ''], [$head->status, $head->body], $path);
        }
    }

    public function testThatAPresetWasSavedIsPostedAndAnswersNothing(): void
    {
        $saved = $this->app->handle(WebRequest::get('/api/2/presets/aaaaaaaa/saved', method: 'POST'));
        self::assertSame([204, '', 'no-store'], [$saved->status, $saved->body, $saved->headers['Cache-Control']]);
        self::assertSame(404, $this->app->handle(WebRequest::get('/api/2/presets/bbbbbbbb/saved', method: 'POST'))->status);
        foreach (['GET', 'HEAD', 'PUT'] as $method) {
            $refused = $this->app->handle(WebRequest::get('/api/2/presets/aaaaaaaa/saved', method: $method));
            self::assertSame([405, 'POST'], [$refused->status, $refused->headers['Allow']], $method);
        }
    }

    public function testTheListForTheAppHoldsNothingWithoutADatabase(): void
    {
        $response = $this->get(PublicApi::LIST);

        self::assertSame(200, $response->status);
        self::assertSame(['version' => 2, 'presets' => [], 'parts' => [], 'collections' => []], json_decode($response->body, true), 'Tabularr’s own are in the app already.');
        foreach (['/api/2/index/2.json', '/api/2/index/2.json?list=0123456789abcdef', '/api/2/index/0.json', '/api/2/index/1000.json', '/api/2/presets/bbbbbbbb.json', '/api/2/presets/aaaaaaaa'] as $path) {
            $missing = $this->get($path);
            self::assertSame([404, "{\"version\":2,\"error\":\"not-found\"}
"], [$missing->status, $missing->body], $path);
        }
    }

    public function testOneOfTabularrsOwnAskedForByItsIdCarriesItsFileAndNoStanding(): void
    {
        $data = json_decode($this->get('/api/2/presets/aaaaaaaa.json')->body, true);

        self::assertSame(['version' => 2, 'preset' => [
            'id' => 'aaaaaaaa', 'kind' => 'style', 'name' => 'HDR “Colors” </script>', 'category' => 'Video', 'description' => 'Colors.', 'words' => '',
            'author' => 'Tabularr', 'license' => 'AGPL-3.0-or-later', 'number' => 1, 'made_with' => 'Tabularr 0.1.0-beta', 'login' => '', 'own' => true, 'file' => "{
  \"name\": \"HDR\"
}
",
        ]], $data);
    }

    public function testAnAnswerIsCompressedWhenTheAppTakesGzip(): void
    {
        $small     = $this->app->handle(new WebRequest(new Request('GET', '/api/2/presets/aaaaaaaa.json'), headers: ['accept-encoding' => 'gzip']));
        $this->app = $this->app('{"name": "' . str_repeat('HDR ', 400) . '"}');
        self::assertArrayNotHasKey('Content-Encoding', $small->headers, 'A short answer is not worth it.');
        foreach (['gzip' => true, 'br, gzip;q=0.8' => true, 'GZIP' => true, 'gzip;q=0' => false, 'gzip; q=0.0' => false, 'deflate' => false, '' => false, 'x-gzip' => false] as $takes => $isPacked) {
            $response = $this->app->handle(new WebRequest(new Request('GET', '/api/2/presets/aaaaaaaa.json'), headers: ['accept-encoding' => $takes]));
            self::assertSame($isPacked ? 'gzip' : '', $response->headers['Content-Encoding'] ?? '', $takes);
            self::assertSame('Accept-Encoding', $response->headers['Vary'] ?? '', $takes);
            $body = $isPacked ? (string) gzdecode($response->body) : $response->body;
            self::assertStringStartsWith('{"version":2,"preset":{"id":"aaaaaaaa",', $body, $takes);
        }
    }

    /** PHP that compresses what a script prints would pack the answer a second time, which no app unpacks. */
    public function testAnAnswerIsNotCompressedWherePhpCompressesIt(): void
    {
        $script = $this->createTemporaryDirectory('presets-api-zlib') . '/answer.php';
        file_put_contents($script, '<?php
require ' . var_export(self::ROOT . '/vendor/autoload.php', true) . ';
$catalog = PresetSite\Catalog\Catalog::fromArray(sys_get_temp_dir(), ["version" => "0.1.0-beta", "files" => 1, "assets" => "/a", "sections" => [], "presets" => [
    ["id" => "aaaaaaaa", "slug" => "hdr", "kind" => "style", "name" => "HDR", "category" => "Video", "description" => "Colors.", "file" => "style-preset-hdr.json", "json" => str_repeat("HDR ", 400),
        "made_with" => "Tabularr 0.1.0-beta", "search" => "hdr", "matches" => null, "marks" => 0, "rules" => [], "columns" => [], "empty" => []],
]]);
$response = (new PresetSite\Api\PublicApi($catalog))->handle(new PresetSite\Http\WebRequest(new Site\Http\Request("GET", "/api/2/presets/aaaaaaaa.json"), headers: ["accept-encoding" => "gzip"]));
print $response->headers["Content-Encoding"] ?? "none";
');
        foreach (['Off' => 'gzip', 'On' => 'none', '4096' => 'none'] as $setting => $encoding) {
            exec('"' . PHP_BINARY . '" -d zlib.output_compression=' . $setting . ' "' . $script . '"', $lines);
            self::assertSame($encoding, implode('', $lines), 'zlib.output_compression=' . $setting);
            $lines = [];
        }
    }

    /** A site whose one preset of Tabularr's own has this file. */
    private function app(string $json): PresetApp
    {
        $tree    = $this->createTemporaryDirectory('presets-api');
        $catalog = Catalog::fromArray($tree, ['version' => '0.1.0-beta', 'files' => 40, 'assets' => '/preview-assets/0123456789', 'sections' => ['guides'], 'presets' => [
            ['id' => 'aaaaaaaa', 'slug' => 'hdr-colors', 'kind' => 'style', 'name' => 'HDR “Colors” </script>', 'category' => 'Video', 'description' => 'Colors.', 'file' => 'style-preset-hdr-colors.json', 'json' => $json,
                'made_with' => 'Tabularr 0.1.0-beta', 'search' => 'hdr', 'matches' => null, 'marks' => 0, 'rules' => [], 'columns' => [], 'empty' => []],
        ]]);
        $pages = new Pages(self::ROOT . '/site/templates', self::ROOT . '/presets/templates', $catalog, new SiteUrls(SiteUrls::PRESETS));

        return new PresetApp($pages, handlers: [new PublicApi($catalog)]);
    }

    private function get(string $path): Response
    {
        return $this->app->handle(new WebRequest(new Request('GET', $path)));
    }
}
