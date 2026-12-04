<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Clients;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Http\HttpClient;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Covers {@see ServarrItemClient::readItems()}, the read a tag push makes of every id before it
 * writes to it. What it believes decides which items take the write, so each answer that is not
 * the item itself has to come back as unread or gone, never as a record.
 */
final class ServarrItemClientReadItemsTest extends TestCase
{
    /** @var list<string> */
    private array $asked = [];

    /** A record is believed when it carries the id that was asked for, and it is keyed by that id. */
    public function testEachItemIsReadFromItsOwnAddress(): void
    {
        $client = $this->client([
            7 => [200, '{"id":7,"tvdbId":71,"path":"/tv/A"}'],
            9 => [200, '{"id":9,"tvdbId":91,"path":"/tv/B"}'],
        ]);

        $items = $client->readItems($this->context(), [7, 9]);

        self::assertSame([7 => ['id' => 7, 'tvdbId' => 71, 'path' => '/tv/A'], 9 => ['id' => 9, 'tvdbId' => 91, 'path' => '/tv/B']], $items);
        self::assertSame(['http://sonarr/api/v3/series/7', 'http://sonarr/api/v3/series/9'], $this->asked);
    }

    /**
     * An answer that is not the item is an unread item: a page with status 200, a list, a record
     * of another id, a record cut off partway, a server error, and no answer at all. Each one
     * counts as a failed fetch.
     */
    public function testAnAnswerThatIsNotTheItemIsUnread(): void
    {
        $answers = [
            'a sign-in page' => [200, '<html><body>Sign in</body></html>'],
            'a list' => [200, '[{"id":7}]'],
            'another id' => [200, '{"id":8,"tvdbId":71}'],
            'a record cut off' => [200, '{"id":7,"tvdbId":7'],
            'an empty body' => [200, ''],
            'a server error' => [500, '{"id":7}'],
            'no answer' => null,
        ];
        foreach ($answers as $why => $answer) {
            $tracker = new ServarrFetchFailureTracker();
            $items = $this->client([7 => $answer], $tracker)->readItems($this->context(), [7]);

            self::assertSame([7 => null], $items, $why);
            self::assertSame(1, $tracker->count(), $why);
        }
    }

    /** A 404 says the item is gone only from an address that answers its status as the same app. */
    public function testA404IsGoneOnlyFromTheApp(): void
    {
        $gone = $this->client([7 => [404, '{"message":"NotFound"}']])->readItems($this->context(), [7]);
        $tracker = new ServarrFetchFailureTracker();
        $unconfirmed = $this->client([7 => [404, 'Not Found']], $tracker, statusAnswer: '<html>Not Found</html>')->readItems($this->context(), [7]);

        self::assertSame([7 => false], $gone);
        self::assertSame([7 => null], $unconfirmed);
        self::assertSame(1, $tracker->count());
    }

    /** A read drops the cached copy, so a later reader does not get the record from before it. */
    public function testAReadDropsTheCachedCopy(): void
    {
        $client = $this->client([7 => [200, '{"id":7,"tvdbId":71}']]);
        $context = $this->context();

        $client->getItem($context, 7);
        $client->readItems($context, [7]);
        $client->getItem($context, 7);

        self::assertSame(2, count(array_keys($this->asked, 'get http://sonarr/api/v3/series/7', true)));
    }

    /** No id asks nothing. */
    public function testNoIdAsksNothing(): void
    {
        self::assertSame([], $this->client([])->readItems($this->context(), []));
        self::assertSame([], $this->asked);
    }

    /** @param array<int, array{int, string}|null> $answers by item id: status and body, or null for no answer */
    private function client(array $answers, ?ServarrFetchFailureTracker $tracker = null, string $statusAnswer = '{"appName":"Sonarr","version":"4.0.15"}'): ServarrItemClient
    {
        $http = self::createStub(HttpClient::class);
        $http->method('getConcurrent')->willReturnCallback(function (array $urls) use ($answers): array {
            $responses = [];
            foreach ($urls as $id => $url) {
                self::assertIsString($url);
                $this->asked[] = $url;
                $answer = $answers[$id] ?? null;
                if ($answer !== null) {
                    $responses[$id] = ['ok' => $answer[0] < 300, 'status' => $answer[0], 'body' => $answer[1], 'error' => null];
                }
            }

            return $responses;
        });
        $http->method('get')->willReturnCallback(function (string $url) use ($statusAnswer): array {
            if (str_ends_with($url, '/system/status')) {
                return ['ok' => true, 'status' => 200, 'body' => $statusAnswer, 'error' => null];
            }
            $this->asked[] = 'get ' . $url;

            return ['ok' => true, 'status' => 200, 'body' => '{"id":7,"tvdbId":71}', 'error' => null];
        });

        return new ServarrItemClient(new SpyLogger(), $http, $tracker ?? new ServarrFetchFailureTracker());
    }

    private function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/media', 'http://sonarr', 'api-key');
    }
}
