<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\OnlinePresets;

use App\Config\SettingsRegistry;
use App\Core\Http\HttpClient;
use App\Core\Http\InputNulByteRefusals;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaTable\OnlinePresets\OnlinePreset;
use App\MediaTable\OnlinePresets\OnlinePresetClient;
use App\MediaTable\OnlinePresets\OnlinePresetEntry;
use App\MediaTable\OnlinePresets\OnlinePresetList;
use App\MediaTable\OnlinePresets\OnlinePresetProblem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\AnswersByUrlHttpClient;
use Tests\Support\Http\BuildsDestinationPolicy;
use Tests\Support\Http\FakeCurlHttpClient;
use Tests\Support\Http\ScriptedTlsPolicy;
use Tests\Support\Logging\SpyLogger;
use Tests\Unit\Connections\Tmdb\ScriptedHttpClient;

/**
 * Holds what Online Presets asks of the website, and what it makes of an answer.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class OnlinePresetClientTest extends TestCase
{
    use BuildsDestinationPolicy;

    private const string ID = 'a1b2c3d4';

    private const string HOST = 'https://presets.tabularr.com';

    private const string MARK = '0123456789abcdef';

    /** @var array<string, mixed> */
    private const array ENTRY = ['id' => self::ID, 'kind' => 'filter', 'name' => 'Only Remuxes', 'category' => 'Video', 'description' => 'Finds remuxes.', 'words' => 'quality', 'author' => 'marlowe-example', 'license' => 'CC BY 4.0', 'number' => 2];

    private FakeCurlHttpClient $http;

    private OnlinePresetClient $client;

    protected function setUp(): void
    {
        $this->http = new FakeCurlHttpClient(new SpyLogger(), new ScriptedTlsPolicy(false), self::destinationPolicy());
        $this->client = new OnlinePresetClient($this->http);
        $this->answer(['version' => 1, 'presets' => [self::ENTRY]]);
    }

    public function testARequestSaysTheAppAndItsReleaseAndNothingElse(): void
    {
        self::assertTrue($this->client->presets()->isSuccess());

        self::assertSame([['Accept: application/json', 'Accept-Encoding: gzip', 'User-Agent: Tabularr/dev']], $this->http->headersSent);
        foreach ([CURLOPT_COOKIE, CURLOPT_COOKIEFILE, CURLOPT_COOKIEJAR, CURLOPT_REFERER, CURLOPT_AUTOREFERER, CURLOPT_USERPWD, CURLOPT_POSTFIELDS, CURLOPT_ENCODING] as $option) {
            self::assertArrayNotHasKey($option, $this->http->options);
        }
        self::assertMatchesRegularExpression('~^Tabularr/(?:dev|\d+\.\d+\.\d+(?:-[a-z]+)?)$~D', OnlinePresetClient::userAgent(), 'A request names more than the release.');
    }

    public function testARequestGoesOverHttpsAloneWithAChosenCertificateCheckAndNoRedirect(): void
    {
        self::assertTrue($this->client->presets()->isSuccess());

        // The policy of this test relaxes certificates, which must not reach this host.
        self::assertSame([true, 2], [$this->http->options[CURLOPT_SSL_VERIFYPEER], $this->http->options[CURLOPT_SSL_VERIFYHOST]]);
        self::assertSame('https', $this->http->options[CURLOPT_PROTOCOLS_STR]);
        self::assertSame('https', $this->http->options[CURLOPT_REDIR_PROTOCOLS_STR]);
        self::assertFalse((bool) ($this->http->options[CURLOPT_FOLLOWLOCATION] ?? false));
        self::assertSame(SettingsRegistry::ONLINE_PRESETS_TIMEOUT_SECONDS, $this->http->options[CURLOPT_TIMEOUT]);
        self::assertSame(SettingsRegistry::ONLINE_PRESETS_CONNECT_TIMEOUT_SECONDS, $this->http->options[CURLOPT_CONNECTTIMEOUT]);
    }

    public function testOnePresetIsAskedForByItsIdAlone(): void
    {
        $this->answer(['version' => 2, 'preset' => self::ENTRY + ['file' => '{"name": "Only Remuxes"}']]);
        $preset = $this->client->preset(self::ID);

        self::assertTrue($preset->isSuccess());
        self::assertSame('{"name": "Only Remuxes"}', $preset->getValue()->file);
        self::assertSame(['Only Remuxes', 'marlowe-example', 2], [$preset->getValue()->entry->name, $preset->getValue()->entry->author, $preset->getValue()->entry->number]);
    }

    public function testTheTwoAddressesAreTheWebsitesOwn(): void
    {
        $answer = ['ok' => true, 'status' => 200, 'body' => '{}', 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
        $http = new ScriptedHttpClient([$answer, $answer, $answer, $answer]);
        $client = new OnlinePresetClient($http);
        self::assertTrue($client->presets()->isFailure());
        self::assertTrue($client->preset(self::ID)->isFailure());
        self::assertTrue($client->collection(self::ID)->isFailure());
        self::assertTrue($client->saved(self::ID)->isFailure());

        self::assertSame(['https://presets.tabularr.com/api/2/index.json', 'https://presets.tabularr.com/api/2/presets/a1b2c3d4.json', 'https://presets.tabularr.com/api/2/collections/a1b2c3d4.json', 'https://presets.tabularr.com/api/2/presets/a1b2c3d4/saved'], array_column($http->sent, 'url'));
        self::assertSame(2, OnlinePresetClient::VERSION, 'The app reads the list of version 2.');
        self::assertSame('https://presets.tabularr.com/p/a1b2c3d4', OnlinePresetClient::pageUrl(self::ID));
    }

    public function testATextThatIsNoIdAsksNothing(): void
    {
        foreach (['', 'A1B2C3D4', 'a1b2c3d', 'a1b2c3d4e', "a1b2c3d4\n", '../index', 'a1b2c3d4/../..', 'a1b2%2e%2e', '@evil.ex'] as $id) {
            self::assertSame(OnlinePresetProblem::Gone, $this->problem($this->client->preset($id)), $id);
        }
        self::assertSame([], $this->http->options, 'A request was made.');
    }

    public function testThatAPresetWasSavedIsPostedWithNothingInIt(): void
    {
        $this->http->status = 204;
        $this->http->body = '';

        self::assertTrue($this->client->saved(self::ID)->isSuccess());
        self::assertSame(['POST', ''], [$this->http->options[CURLOPT_CUSTOMREQUEST], $this->http->options[CURLOPT_POSTFIELDS]]);
        self::assertSame([['Accept: application/json', 'User-Agent: Tabularr/dev', 'Content-Type: application/json']], $this->http->headersSent);
        self::assertSame([true, 'https', SettingsRegistry::ONLINE_PRESETS_SAVED_TIMEOUT_SECONDS], [$this->http->options[CURLOPT_SSL_VERIFYPEER], $this->http->options[CURLOPT_PROTOCOLS_STR], $this->http->options[CURLOPT_TIMEOUT]]);

        $this->http->status = 200;
        self::assertSame(OnlinePresetProblem::Unreadable, $this->client->saved(self::ID)->getFailureReason());
        self::assertSame(OnlinePresetProblem::Gone, $this->client->saved('../x')->getFailureReason());
    }

    /** @return iterable<string, array{int, int, OnlinePresetProblem}> */
    public static function failures(): iterable
    {
        yield 'a name that does not resolve' => [0, CURLE_COULDNT_RESOLVE_HOST, OnlinePresetProblem::Unreached];
        yield 'a refused connection' => [0, CURLE_COULDNT_CONNECT, OnlinePresetProblem::Unreached];
        yield 'a proxy that does not resolve' => [0, CURLE_COULDNT_RESOLVE_PROXY, OnlinePresetProblem::Unreached];
        yield 'a handshake that failed' => [0, CURLE_SSL_CONNECT_ERROR, OnlinePresetProblem::Unreached];
        yield 'a request the app did not send' => [0, CURLE_OK, OnlinePresetProblem::Unreached];
        yield 'a host that never connects' => [0, CURLE_OPERATION_TIMEDOUT, OnlinePresetProblem::Slow];
        yield 'a body that stops' => [200, CURLE_OPERATION_TIMEDOUT, OnlinePresetProblem::Slow];
        yield 'a certificate of another' => [0, CURLE_SSL_CACERT, OnlinePresetProblem::Unproved];
        yield 'a connection that breaks' => [200, CURLE_RECV_ERROR, OnlinePresetProblem::Unavailable];
        yield 'a permanent redirect' => [301, CURLE_OK, OnlinePresetProblem::Elsewhere];
        yield 'a temporary redirect' => [307, CURLE_OK, OnlinePresetProblem::Elsewhere];
        yield 'too many requests' => [429, CURLE_OK, OnlinePresetProblem::TooMany];
        yield 'a fault of the website' => [500, CURLE_OK, OnlinePresetProblem::Unavailable];
        yield 'a database that does not answer' => [503, CURLE_OK, OnlinePresetProblem::Unavailable];
        yield 'a refusal' => [403, CURLE_OK, OnlinePresetProblem::Unavailable];
        yield 'another success' => [204, CURLE_OK, OnlinePresetProblem::Unavailable];
    }

    #[DataProvider('failures')]
    public function testEachFailureHasItsReason(int $status, int $errno, OnlinePresetProblem $problem): void
    {
        $this->http->status = $status;
        $this->http->errno = $errno;
        $this->http->body = $errno === CURLE_OK && $status !== 0 ? '{"version":1,"presets":[]}' : false;
        $this->http->error = $errno === CURLE_OK ? '' : 'curl said so';

        self::assertSame($problem, $this->problem($this->client->presets()));
        self::assertSame($problem, $this->problem($this->client->preset(self::ID)));
    }

    public function testAPresetThatIsGoneIsNotAListThatIsGone(): void
    {
        $this->http->status = 404;

        self::assertSame(OnlinePresetProblem::Gone, $this->problem($this->client->preset(self::ID)));
        self::assertSame(OnlinePresetProblem::Unavailable, $this->problem($this->client->presets()));
    }

    public function testAnAnswerIsCutOffAtItsSize(): void
    {
        $this->http->progressTicks = [[0, SettingsRegistry::ONLINE_PRESETS_LIST_MAX_BYTES], [0, SettingsRegistry::ONLINE_PRESETS_LIST_MAX_BYTES + 1]];
        self::assertSame(OnlinePresetProblem::TooLarge, $this->problem($this->client->presets()));

        $this->http->progressTicks = [[0, SettingsRegistry::ONLINE_PRESETS_PRESET_MAX_BYTES + 1]];
        self::assertSame(OnlinePresetProblem::TooLarge, $this->problem($this->client->preset(self::ID)));
    }

    /**
     * The website's answer is text another program chose, so a text with a NUL byte in it, which
     * JSON writes as `\u0000`, is left out of what is read, and the rest of the answer is kept.
     */
    public function testATextWithANulByteInAnAnswerIsLeftOut(): void
    {
        InputNulByteRefusals::take();
        $this->answer(['version' => 1, 'presets' => [self::ENTRY + ['folder' => "/media/a\0"]]]);

        $presets = $this->client->presets();

        self::assertTrue($presets->isSuccess(), $presets->getMessage());
        self::assertSame(['Only Remuxes'], array_map(static fn(OnlinePresetEntry $entry): string => $entry->name, $presets->getValue()->presets));
        $taken = InputNulByteRefusals::take();
        self::assertCount(1, $taken);
        self::assertStringStartsWith('A value in the answer of presets.tabularr.com at `presets[0][folder]`, /media/a\0, holds a NUL byte', $taken[0]->getMessage());
    }

    /** The website packs an answer when it is asked to, and Tabularr unpacks it itself, so that its limit is on what it reads. */
    public function testAPackedAnswerIsUnpackedBeforeItIsRead(): void
    {
        $this->packed((string) json_encode(['version' => 1, 'presets' => [self::ENTRY]]));

        $presets = $this->client->presets();

        self::assertTrue($presets->isSuccess(), $presets->getMessage());
        self::assertSame(['Only Remuxes'], array_map(static fn(OnlinePresetEntry $entry): string => $entry->name, $presets->getValue()->presets));
        self::assertArrayNotHasKey(CURLOPT_ENCODING, $this->http->options, 'cURL unpacked the answer, past the limit of what is read.');
    }

    /** A packed answer of a few kilobytes can unpack to gigabytes, so the limit of each part is on the unpacked answer. */
    public function testAPackedAnswerIsRefusedWhenItUnpacksPastItsLimit(): void
    {
        $this->http->responseHeaderLines = ["HTTP/1.1 200 OK
", "Content-Encoding: gzip
", "
"];
        $this->http->body = self::bomb('{"version":1,"presets":[]', 8 * SettingsRegistry::ONLINE_PRESETS_LIST_MAX_BYTES, '}');
        self::assertLessThan(200_000, strlen(Cast::toString($this->http->body)));
        memory_reset_peak_usage();
        $before = memory_get_usage();

        self::assertSame(OnlinePresetProblem::TooLarge, $this->problem($this->client->presets()));
        self::assertLessThan(4 * SettingsRegistry::ONLINE_PRESETS_LIST_MAX_BYTES, memory_get_peak_usage() - $before, 'The answer was unpacked whole before its size was checked.');

        $this->packed('{"version":1,"preset":{}' . str_repeat(' ', SettingsRegistry::ONLINE_PRESETS_PRESET_MAX_BYTES) . '}');
        self::assertSame(OnlinePresetProblem::TooLarge, $this->problem($this->client->preset(self::ID)));
    }

    /** Where PHP packs the website's own packed answer again under one Content-Encoding, the unpacked answer is no JSON. */
    public function testADoublyPackedAnswerIsRefused(): void
    {
        $this->packed((string) gzencode((string) json_encode(['version' => 1, 'presets' => [self::ENTRY]])));

        self::assertSame(OnlinePresetProblem::Unreadable, $this->problem($this->client->presets()));
    }

    /** @return iterable<string, array{string, string}> */
    public static function packingsNotRead(): iterable
    {
        $json = (string) json_encode(['version' => 1, 'presets' => [self::ENTRY]]);
        $packed = (string) gzencode($json);
        yield 'cut short' => ['gzip', substr($packed, 0, -6)];
        yield 'with bytes after its end' => ['gzip', $packed . 'more'];
        yield 'two packed answers in one' => ['gzip', $packed . $packed];
        yield 'said to be packed and not packed' => ['gzip', $json];
        yield 'packed twice, said in one header' => ['gzip, gzip', (string) gzencode($packed)];
        yield 'packed another way' => ['br', $json];
        yield 'deflated' => ['deflate', (string) gzcompress($json)];
    }

    #[DataProvider('packingsNotRead')]
    public function testAnAnswerPackedOtherwiseOrBrokenIsRefused(string $encoding, string $body): void
    {
        $this->http->responseHeaderLines = ["HTTP/1.1 200 OK\r\n", "Content-Encoding: {$encoding}\r\n", "\r\n"];
        $this->http->body = $body;

        self::assertSame(OnlinePresetProblem::Unreadable, $this->problem($this->client->presets()));
    }

    public function testAnAnswerSaidToBeUnpackedIsRead(): void
    {
        $this->http->responseHeaderLines = ["HTTP/1.1 200 OK\r\n", "Content-Encoding: identity\r\n", "\r\n"];

        self::assertTrue($this->client->presets()->isSuccess());
    }

    public function testEachPartIsUnpackedAndLimitedOnItsOwn(): void
    {
        $packed = static fn(array $data): array => ['ok' => true, 'status' => 200, 'body' => (string) gzencode((string) json_encode($data)), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json', 'headers' => ['content-encoding' => 'gzip']];
        $read = $this->website(static fn(string $path): array => $path === '/api/2/index.json'
            ? $packed(['version' => 2, 'presets' => [self::entry(1)], 'parts' => [self::part(2)]])
            : $packed(['version' => 2, 'presets' => [self::entry(2)]]));
        $presets = (new OnlinePresetClient($read))->presets();
        self::assertTrue($presets->isSuccess(), $presets->getMessage());
        self::assertSame(['00000001', '00000002'], array_map(static fn(OnlinePresetEntry $entry): string => $entry->id, $presets->getValue()->presets));

        $bomb = $this->website(static fn(string $path): array => $path === '/api/2/index.json'
            ? $packed(['version' => 2, 'presets' => [self::entry(1)], 'parts' => [self::part(2)]])
            : ['body' => (string) gzencode('{"version":2,"presets":[]' . str_repeat(' ', SettingsRegistry::ONLINE_PRESETS_LIST_MAX_BYTES) . '}')] + $packed([]));
        self::assertSame(OnlinePresetProblem::TooLarge, $this->problem((new OnlinePresetClient($bomb))->presets()));
    }

    /** A list of this size that decodes to a million small parts takes more memory than a worker has. */
    public function testAnAnswerOfManySmallPartsIsNotDecoded(): void
    {
        foreach (['[1]', '{"a":1}', '[[1]]', '{}'] as $part) {
            $count = intdiv(SettingsRegistry::ONLINE_PRESETS_LIST_MAX_BYTES - 40, strlen($part) + 1);
            $this->http->body = '{"version":1,"presets":[' . implode(',', array_fill(0, $count, $part)) . ']}';
            memory_reset_peak_usage();
            $before = memory_get_usage();

            self::assertSame(OnlinePresetProblem::TooLarge, $this->problem($this->client->presets()), $part);
            self::assertLessThan(SettingsRegistry::ONLINE_PRESETS_LIST_MAX_BYTES, memory_get_peak_usage() - $before, $part);
        }
    }

    public function testTheWebsitesLongestListIsBelowTheMostParts(): void
    {
        $entry = ['description' => str_repeat('[ {', 130), 'words' => str_repeat('[', 10)] + self::ENTRY;
        $this->answer(['version' => 1, 'presets' => [...array_map(static fn(int $i): array => ['id' => sprintf('%08x', $i)] + self::ENTRY, range(1, SettingsRegistry::ONLINE_PRESETS_MOST)), ...array_fill(0, 50, $entry)]]);

        self::assertCount(SettingsRegistry::ONLINE_PRESETS_MOST, $this->client->presets()->getValue()->presets);
    }

    /** @return iterable<string, array{string, OnlinePresetProblem}> */
    public static function strangeLists(): iterable
    {
        yield 'nothing' => ['', OnlinePresetProblem::Unreadable];
        yield 'a page' => ['<!doctype html><title>Too many pages</title>', OnlinePresetProblem::Unreadable];
        yield 'half an answer' => ['{"version":1,"presets":[', OnlinePresetProblem::Unreadable];
        yield 'a list without a version' => ['{"presets":[]}', OnlinePresetProblem::Unreadable];
        yield 'a version as text' => ['{"version":"1","presets":[]}', OnlinePresetProblem::Unreadable];
        yield 'a version below the first' => ['{"version":0,"presets":[]}', OnlinePresetProblem::Unreadable];
        yield 'no presets' => ['{"version":1}', OnlinePresetProblem::Unreadable];
        yield 'presets that are no list' => ['{"version":1,"presets":{"a":1}}', OnlinePresetProblem::Unreadable];
        yield 'a later version' => ['{"version":3,"presets":{"a":1}}', OnlinePresetProblem::Later];
        yield 'parts that are no list' => ['{"version":2,"presets":[],"parts":"/api/2/index/2.json"}', OnlinePresetProblem::Unreadable];
        yield 'nesting without end' => ['{"version":1,"presets":' . str_repeat('[', 40_000) . str_repeat(']', 40_000) . '}', OnlinePresetProblem::Unreadable];
    }

    #[DataProvider('strangeLists')]
    public function testAListThatIsNotTheWebsitesIsNotRead(string $body, OnlinePresetProblem $problem): void
    {
        $this->http->body = $body;

        self::assertSame($problem, $this->problem($this->client->presets()));
    }

    public function testAnAnswerThatDoesNotSayItIsJsonIsNotRead(): void
    {
        $this->http->contentType = 'text/html; charset=utf-8';

        self::assertSame(OnlinePresetProblem::Unreadable, $this->problem($this->client->presets()));
    }

    public function testAPresetOfAnotherIdOrWithoutItsFileIsNotRead(): void
    {
        foreach ([['preset' => ['id' => 'ffffffff', 'file' => '{}'] + self::ENTRY], ['preset' => self::ENTRY], ['preset' => self::ENTRY + ['file' => ['name' => 'x']]], ['preset' => self::ENTRY + ['file' => '']], ['preset' => self::ENTRY, 'file' => '{}'], ['file' => '{}']] as $data) {
            $this->answer(['version' => 2] + $data);
            self::assertSame(OnlinePresetProblem::Unreadable, $this->problem($this->client->preset(self::ID)));
        }
    }

    public function testAListKeepsWhatItCanUse(): void
    {
        $this->answer(['version' => 1, 'presets' => [
            self::ENTRY,
            ['id' => 'not-an-id'] + self::ENTRY,
            ['id' => '00000002', 'kind' => 'tracks'] + self::ENTRY,
            ['id' => '00000003', 'name' => "\u{202E} \u{200B}"] + self::ENTRY,
            'text',
            null,
            ['id' => '00000004'] + self::ENTRY + ['later_key' => ['a' => 1]],
            ['name' => 'The Same Again'] + self::ENTRY,
        ]]);
        $presets = $this->client->presets();

        self::assertTrue($presets->isSuccess());
        self::assertSame([self::ID, '00000004'], array_map(static fn(OnlinePresetEntry $entry): string => $entry->id, $presets->getValue()->presets));
    }

    public function testAListStopsAtItsLongest(): void
    {
        $this->answer(['version' => 1, 'presets' => array_map(static fn(int $i): array => ['id' => sprintf('%08x', $i)] + self::ENTRY, range(1, SettingsRegistry::ONLINE_PRESETS_MOST + 5))]);

        self::assertCount(SettingsRegistry::ONLINE_PRESETS_MOST, $this->client->presets()->getValue()->presets);
    }

    public function testAStrangersTextsAreCutAndLoseWhatDoesNotShow(): void
    {
        $entry = OnlinePresetEntry::fromList(['name' => "A\u{202E}B\u{200B}\nC", 'description' => str_repeat('x', 5_000), 'author' => "\xff\xfeevil" . str_repeat('a', 200), 'license' => ['CC'], 'words' => 7, 'number' => -4] + self::ENTRY);

        self::assertNotNull($entry);
        self::assertSame('AB C', $entry->name);
        self::assertSame(400, mb_strlen($entry->description));
        self::assertLessThanOrEqual(60, mb_strlen($entry->author));
        self::assertTrue(mb_check_encoding($entry->author, 'UTF-8'));
        self::assertSame(['', '', 1], [$entry->license, $entry->words, $entry->number]);
        self::assertEquals($entry, OnlinePresetEntry::fromList($entry->toArray()), 'A kept entry reads back as another.');
        $marks = OnlinePresetEntry::fromList(['name' => 'z' . str_repeat("\u{0301}", 90), 'author' => "a\u{0301}" . str_repeat("\u{0489}", 50)] + self::ENTRY);
        self::assertSame(["z\u{0301}\u{0301}\u{0301}", "a\u{0301}\u{0489}\u{0489}"], [$marks?->name, $marks?->author], 'Marks draw over the rows of the list.');
    }

    public function testEachProblemIsOneSentenceForAReader(): void
    {
        foreach (OnlinePresetProblem::cases() as $problem) {
            self::assertStringEndsWith('.', $problem->sentence());
            self::assertStringNotContainsString('cURL', $problem->sentence());
        }
        self::assertSame([OnlinePresetProblem::Off, OnlinePresetProblem::Later, OnlinePresetProblem::Gone], array_values(array_filter(OnlinePresetProblem::cases(), static fn(OnlinePresetProblem $problem): bool => !$problem->isPassing())));
    }

    public function testTheListIsReadFromEveryPartTheFirstNamesAskedForTogether(): void
    {
        $http = $this->website(static fn(string $path): array => match ($path) {
            '/api/2/index.json' => AnswersByUrlHttpClient::json(200, ['version' => 2, 'presets' => [self::entry(1), self::entry(2)], 'parts' => [self::part(2), self::part(3)], 'collections' => []]),
            self::part(2) => AnswersByUrlHttpClient::json(200, ['version' => 2, 'presets' => [self::entry(3), self::entry(1)]]),
            self::part(3) => AnswersByUrlHttpClient::json(200, ['version' => 2, 'presets' => [self::entry(4)]]),
            default => self::notFound(),
        });
        $presets = (new OnlinePresetClient($http))->presets();

        self::assertTrue($presets->isSuccess());
        self::assertSame(['00000001', '00000002', '00000003', '00000004'], self::ids($presets->getValue()->presets), 'The list is the parts in order, each preset once.');
        self::assertSame([[self::HOST . '/api/2/index.json'], [self::HOST . self::part(2), self::HOST . self::part(3)]], $http->batches, 'The later parts were not asked for together.');
    }

    public function testAListThatChangedBetweenItsPartsIsReadAgainFromItsFirst(): void
    {
        $http = $this->website(static fn(string $path, int $before): array => match ($path) {
            '/api/2/index.json' => AnswersByUrlHttpClient::json(200, ['version' => 2, 'presets' => [self::entry($before + 1)], 'parts' => [self::part(2, $before === 0 ? self::MARK : 'fedcba9876543210')]]),
            self::part(2) => AnswersByUrlHttpClient::json(409, ['version' => 2, 'error' => 'changed']),
            self::part(2, 'fedcba9876543210') => AnswersByUrlHttpClient::json(200, ['version' => 2, 'presets' => [self::entry(9)]]),
            default => self::notFound(),
        });
        $presets = (new OnlinePresetClient($http))->presets();

        self::assertTrue($presets->isSuccess());
        self::assertSame(['00000002', '00000009'], self::ids($presets->getValue()->presets), 'A part of the list before it changed was kept.');
        self::assertSame(4, count($http->asked));
    }

    public function testALaterPartThatIsGoneBelongsToAListThatChanged(): void
    {
        $http = $this->website(static fn(string $path, int $before): array => match ($path) {
            '/api/2/index.json' => AnswersByUrlHttpClient::json(200, ['version' => 2, 'presets' => [self::entry(1)], 'parts' => $before === 0 ? [self::part(2)] : []]),
            default => self::notFound(),
        });

        $presets = (new OnlinePresetClient($http))->presets();

        self::assertTrue($presets->isSuccess());
        self::assertSame(['00000001'], self::ids($presets->getValue()->presets));
    }

    public function testAListThatKeepsChangingSaysSoAfterThreeReads(): void
    {
        $http = $this->website(static fn(string $path): array => $path === '/api/2/index.json'
            ? AnswersByUrlHttpClient::json(200, ['version' => 2, 'presets' => [self::entry(1)], 'parts' => [self::part(2)]])
            : AnswersByUrlHttpClient::json(409, ['version' => 2, 'error' => 'changed']));
        $presets = (new OnlinePresetClient($http))->presets();

        self::assertSame(OnlinePresetProblem::Changed, $this->problem($presets));
        self::assertTrue(OnlinePresetProblem::Changed->isPassing(), 'Trying again can help.');
        self::assertSame(6, count($http->asked));
    }

    public function testAPartThatFailsLeavesNoHalfList(): void
    {
        foreach ([[503, OnlinePresetProblem::Unavailable], [429, OnlinePresetProblem::TooMany], [200, OnlinePresetProblem::Later]] as [$status, $problem]) {
            $http = $this->website(static fn(string $path): array => $path === '/api/2/index.json'
                ? AnswersByUrlHttpClient::json(200, ['version' => 2, 'presets' => [self::entry(1)], 'parts' => [self::part(2)]])
                : AnswersByUrlHttpClient::json($status, ['version' => $status === 200 ? 3 : 2, 'presets' => []]));

            self::assertSame($problem, $this->problem((new OnlinePresetClient($http))->presets()), (string) $status);
            self::assertSame(2, count($http->asked), 'A list that failed was asked for again.');
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function strangeParts(): iterable
    {
        yield 'another host' => [['https://elsewhere.example/api/2/index/2.json?list=' . self::MARK]];
        yield 'a host without a scheme' => [['//elsewhere.example/api/2/index/2.json?list=' . self::MARK]];
        yield 'a preset' => [['/api/2/presets/' . self::ID . '.json']];
        yield 'a part without its mark' => [['/api/2/index/2.json']];
        yield 'a part with more after it' => [['/api/2/index/2.json?list=' . self::MARK . '&x=1']];
        yield 'a part of a line more' => [["/api/2/index/2.json?list=" . self::MARK . "\n"]];
        yield 'a path that climbs' => [['/api/2/index/../../admin?list=' . self::MARK]];
        yield 'the first part again' => [['/api/2/index/1.json?list=' . self::MARK . '/../../index.json']];
        yield 'a number' => [[2]];
        yield 'an object' => [['a' => self::part(2)]];
    }

    #[DataProvider('strangeParts')]
    public function testAPartThatIsNoAddressOfTheListIsNotAskedFor(mixed $parts): void
    {
        $http = $this->website(static fn(): array => AnswersByUrlHttpClient::json(200, ['version' => 2, 'presets' => [self::entry(1)], 'parts' => $parts]));

        self::assertSame(OnlinePresetProblem::Unreadable, $this->problem((new OnlinePresetClient($http))->presets()));
        self::assertSame([self::HOST . '/api/2/index.json'], $http->asked);
    }

    public function testAListOfTwentyPartsIsReadWhole(): void
    {
        $http = $this->partsWebsite(20);
        $list = (new OnlinePresetClient($http))->presets();

        self::assertTrue($list->isSuccess());
        self::assertCount(20, $http->asked);
        self::assertCount(20, $list->getValue()->presets);
        self::assertFalse($list->getValue()->isCut, 'A whole list was said to be cut.');
    }

    public function testAListOfMorePartsKeepsTheFirstTwentyAndSaysItWasCut(): void
    {
        $http = $this->partsWebsite(999);
        $list = (new OnlinePresetClient($http))->presets();

        self::assertTrue($list->isSuccess());
        self::assertCount(20, $http->asked, 'More parts were asked for than are read.');
        self::assertSame(array_map(static fn(int $part): string => sprintf('%08x', $part), range(1, 20)), self::ids($list->getValue()->presets), 'The newest presets, in the first parts, were not the ones kept.');
        self::assertTrue($list->getValue()->isCut, 'A list that was cut said nothing of it.');
    }

    public function testTheLaterPartsAreAskedForSevenAtATime(): void
    {
        $http = $this->partsWebsite(20);
        self::assertTrue((new OnlinePresetClient($http))->presets()->isSuccess());

        self::assertSame([1, 7, 7, 5], array_map(count(...), $http->batches));
    }

    public function testAListThatKeepsChangingIsReadAgainAfterEightRequests(): void
    {
        $http = $this->website(static fn(string $path): array => $path === '/api/2/index.json'
            ? AnswersByUrlHttpClient::json(200, ['version' => 2, 'presets' => [self::entry(1)], 'parts' => array_map(static fn(int $part): string => self::part($part), range(2, 20))])
            : AnswersByUrlHttpClient::json(409, ['version' => 2, 'error' => 'changed']));

        self::assertSame(OnlinePresetProblem::Changed, $this->problem((new OnlinePresetClient($http))->presets()));
        self::assertCount(24, $http->asked, 'A part that changed did not end the read before the next round.');
    }

    public function testAListReadsNoMoreBytesThanAWorkerHolds(): void
    {
        $full = SettingsRegistry::ONLINE_PRESETS_LIST_MAX_BYTES - 200;
        $part = static fn(int $number): array => ['ok' => true, 'status' => 200, 'body' => str_pad('{"version":2,"presets":[' . json_encode(self::entry($number), JSON_THROW_ON_ERROR) . ']', $full) . '}', 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
        $http = $this->website(static fn(string $path): array => $path === '/api/2/index.json'
            ? AnswersByUrlHttpClient::json(200, ['version' => 2, 'presets' => [self::entry(1)], 'parts' => array_map(static fn(int $number): string => self::part($number), range(2, 20))])
            : $part((int) substr($path, 13)));
        $list = (new OnlinePresetClient($http))->presets();

        self::assertTrue($list->isSuccess());
        // The first part and seven full ones leave room for one more full part in the 64 MiB, and none after it.
        self::assertCount(9, $http->asked, 'More of the list was asked for than the most bytes read in all.');
        self::assertTrue($list->getValue()->isCut, 'A list that the bytes cut said nothing of it.');
    }

    public function testAListLongerThanTheMostPresetsSaysItWasCut(): void
    {
        $this->answer(['version' => 1, 'presets' => array_map(static fn(int $i): array => ['id' => sprintf('%08x', $i)] + self::ENTRY, range(1, SettingsRegistry::ONLINE_PRESETS_MOST))]);
        self::assertFalse($this->client->presets()->getValue()->isCut);

        $this->answer(['version' => 1, 'presets' => array_map(static fn(int $i): array => ['id' => sprintf('%08x', $i)] + self::ENTRY, range(1, SettingsRegistry::ONLINE_PRESETS_MOST + 1))]);
        self::assertTrue($this->client->presets()->getValue()->isCut);
    }

    public function testEachPartStopsAtTheListsSize(): void
    {
        $http = $this->website(static fn(string $path): array => $path === '/api/2/index.json'
            ? AnswersByUrlHttpClient::json(200, ['version' => 2, 'presets' => [self::entry(1)], 'parts' => [self::part(2)]])
            : ['ok' => true, 'status' => 200, 'body' => str_repeat(' ', SettingsRegistry::ONLINE_PRESETS_LIST_MAX_BYTES + 1), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json']);

        self::assertSame(OnlinePresetProblem::TooLarge, $this->problem((new OnlinePresetClient($http))->presets()));
    }

    /** A preset's file is text in the list, and its own brackets make no part of what is decoded. */
    public function testTheBracketsOfThePresetsFilesAreNotCountedAsParts(): void
    {
        $file = json_encode(['version' => 1, 'preset_type' => 'style', 'name' => 'Busy', 'config' => ['styles' => array_fill(0, 12, ['when' => [['a' => '[{"\\'], ['b' => 1]], 'look' => []])]], JSON_THROW_ON_ERROR);
        $this->answer(['version' => 2, 'presets' => array_map(static fn(int $i): array => ['id' => sprintf('%08x', $i), 'file' => $file] + self::ENTRY, range(1, 2_500)), 'parts' => [], 'collections' => []]);

        self::assertGreaterThan(SettingsRegistry::ONLINE_PRESETS_MOST_PARTS, substr_count((string) $this->http->body, '{'), 'The files hold fewer brackets than the most parts.');
        self::assertCount(2_500, $this->client->presets()->getValue()->presets);
    }

    /** A slow, simple count beside the quick one: decoding counts each list and object. */
    public function testTheCountOfPartsIsWhatDecodingMakes(): void
    {
        $count = new \ReflectionMethod(OnlinePresetClient::class, 'structures');
        mt_srand(11);
        for ($round = 0; $round < 300; $round++) {
            $value = self::anyValue(4);
            $json = json_encode(['version' => 2, 'presets' => [$value]], JSON_THROW_ON_ERROR | ($round % 2 === 0 ? JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES : 0));
            self::assertSame(self::slowCount(json_decode($json, true, 64, JSON_THROW_ON_ERROR)), $count->invoke(null, $json, 1_000_000), $json);
        }
        self::assertSame(3, $count->invoke(null, '[[[[[[', 2), 'The count goes on past the most.');
    }

    public function testACollectionIsReadFromItsVersionTwoAnswer(): void
    {
        $this->answer(['version' => 2, 'collection' => ['id' => self::ID, 'name' => 'Night Watch', 'description' => 'For late films.', 'author' => 'okapi-example on GitHub', 'login' => 'okapi-example', 'presets' => ['00000001', '00000002'], 'url' => '/c/' . self::ID . '/night-watch'], 'presets' => [
            ['id' => '00000001', 'file' => '{"name": "One"}'] + self::ENTRY,
            ['id' => '00000002', 'kind' => 'style', 'own' => true, 'file' => '{"name": "Two"}'] + self::ENTRY,
            ['id' => '00000003', 'file' => ''] + self::ENTRY,
        ]]);
        $collection = $this->client->collection(self::ID);

        self::assertTrue($collection->isSuccess());
        self::assertSame(['id' => self::ID, 'name' => 'Night Watch', 'author' => 'okapi-example on GitHub', 'description' => 'For late films.', 'number' => 0, 'updated' => ''], $collection->getValue()->head(), 'A collection has no version on the website.');
        self::assertSame([['00000001', '{"name": "One"}'], ['00000002', '{"name": "Two"}']], array_map(static fn(OnlinePreset $preset): array => [$preset->entry->id, $preset->file], $collection->getValue()->presets), 'A preset without its file was kept.');
    }

    /** @param \Closure(string, int): HttpResponse $answer */
    private function website(\Closure $answer): AnswersByUrlHttpClient
    {
        return new AnswersByUrlHttpClient(static fn(string $url, int $before): array => $answer(substr($url, strlen(self::HOST)), $before));
    }

    /** A website whose list has the parts given, each with one preset numbered as its part. */
    private function partsWebsite(int $parts): AnswersByUrlHttpClient
    {
        return $this->website(static fn(string $path): array => $path === '/api/2/index.json'
            ? AnswersByUrlHttpClient::json(200, ['version' => 2, 'presets' => [self::entry(1)], 'parts' => array_map(static fn(int $part): string => self::part($part), range(2, $parts))])
            : AnswersByUrlHttpClient::json(200, ['version' => 2, 'presets' => [self::entry((int) substr($path, 13))]]));
    }

    /** @return HttpResponse */
    private static function notFound(): array
    {
        return AnswersByUrlHttpClient::json(404, ['version' => 2, 'error' => 'not-found']);
    }

    private static function part(int $number, string $mark = self::MARK): string
    {
        return '/api/2/index/' . $number . '.json?list=' . $mark;
    }

    /** @return array<string, mixed> */
    private static function entry(int $number): array
    {
        return ['id' => sprintf('%08x', $number), 'file' => '{"name": "' . $number . '"}'] + self::ENTRY;
    }

    /**
     * @param list<OnlinePresetEntry> $entries
     * @return list<string>
     */
    private static function ids(array $entries): array
    {
        return array_map(static fn(OnlinePresetEntry $entry): string => $entry->id, $entries);
    }

    private static function anyValue(int $depth): mixed
    {
        $texts = ['', 'a', '"', '\\', '[', '{', ']}', '\\"[', "\u{00e9}{", '/', "\n[", '\\\\', '"\\"{'];
        $kind = $depth === 0 ? mt_rand(0, 2) : mt_rand(0, 4);

        return match ($kind) {
            0 => $texts[mt_rand(0, count($texts) - 1)] . $texts[mt_rand(0, count($texts) - 1)],
            1 => mt_rand(-5, 5),
            2 => null,
            3 => array_map(static fn(): mixed => self::anyValue($depth - 1), array_fill(0, mt_rand(0, 3), null)),
            default => array_combine(array_map(static fn(int $i): string => $texts[mt_rand(0, count($texts) - 1)] . $i, $keys = range(1, mt_rand(1, 3))), array_map(static fn(): mixed => self::anyValue($depth - 1), $keys)),
        };
    }

    private static function slowCount(mixed $value): int
    {
        return is_array($value) ? 1 + array_sum(array_map(self::slowCount(...), $value)) : 0;
    }

    /** @param Result<OnlinePresetList>|Result<OnlinePreset> $result */
    private function problem(Result $result): ?\UnitEnum
    {
        self::assertTrue($result->isFailure());

        return $result->getFailureReason();
    }

    /** A gzip text of a few kilobytes that unpacks to the spaces given between a head and a tail, packed a megabyte at a time. */
    private static function bomb(string $head, int $spaces, string $tail): string
    {
        $context = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 9]);
        self::assertNotFalse($context);
        $packed = (string) deflate_add($context, $head, ZLIB_NO_FLUSH);
        $megabyte = str_repeat(' ', 1_048_576);
        for ($left = $spaces; $left > 0; $left -= 1_048_576) {
            $packed .= (string) deflate_add($context, $left >= 1_048_576 ? $megabyte : str_repeat(' ', $left), ZLIB_NO_FLUSH);
        }

        return $packed . deflate_add($context, $tail, ZLIB_FINISH);
    }

    /** Answers a body packed with gzip, as the website does when it is asked to. */
    private function packed(string $json): void
    {
        $this->http->responseHeaderLines = ["HTTP/1.1 200 OK\r\n", "Content-Encoding: gzip\r\n", "\r\n"];
        $this->http->body = (string) gzencode($json, 9);
    }

    /** @param array<string, mixed> $data */
    private function answer(array $data): void
    {
        $this->http->body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
