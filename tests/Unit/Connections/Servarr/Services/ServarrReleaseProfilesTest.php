<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrReleaseProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrReleaseProfiles;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Models\MediaManagerReleaseProfile;
use App\MediaManager\Models\ReleaseProfileFailure;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\ConnectionHttpFixture as Fixture;

/**
 * Release profiles read from Sonarr and Radarr, and one added for the titles of a tag.
 *
 * A profile without a tag holds for every title of the app, so most cases here are about never
 * leaving one behind.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class ServarrReleaseProfilesTest extends TestCase
{
    private const string TERM = '/[-\[]MARK(?!\w)/i';
    private const string TAGS = '[{"id":4,"label":"lock-mark"}]';
    private const string TAG = '{"id":4,"label":"lock-mark"}';
    private const string KEPT = '{"id":9,"name":"Tabularr: Lock to MARK","enabled":true,"required":["/[-\\\\[]MARK(?!\\\\w)/i"],"ignored":[],"indexerId":0,"tags":[4]}';
    private const string UNTAGGED = '{"id":9,"name":"Tabularr: Lock to MARK","enabled":true,"required":["/[-\\\\[]MARK(?!\\\\w)/i"],"ignored":[],"indexerId":0,"tags":[]}';

    /** @param list<HttpResponse> $responses */
    private function fixture(array $responses): Fixture
    {
        return new Fixture(self::createStub(HttpClient::class), $responses);
    }

    private function service(Fixture $fixture, string $type = 'sonarr'): ServarrReleaseProfiles
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturn(new ServarrContext($meta, '', 'https://fixture.invalid', Fixture::SECRET, 1, 'Fixture'));

        return new ServarrReleaseProfiles(
            $contexts,
            new ServarrReleaseProfileClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker()),
            new ServarrTagClient($fixture->logger, $fixture->http, new ServarrFetchFailureTracker()),
            new ResultHandler($fixture->logger),
        );
    }

    /** @return Result<MediaManagerReleaseProfile> */
    private function add(Fixture $fixture, string $type = 'sonarr'): Result
    {
        return $this->service($fixture, $type)->addReleaseProfile('/library/Show', 'Tabularr: Lock to MARK', self::TERM, 'lock-mark');
    }

    /** @return list<string> Each request as its method and its path. */
    private static function sent(Fixture $fixture): array
    {
        $sent = [];
        foreach ($fixture->requests as $request) {
            $method = $request[0] === 'request' ? strtolower((string) (is_string($request[1]) ? $request[1] : '')) : (is_string($request[0]) ? $request[0] : '');
            $url = $request[0] === 'request' ? $request[2] : $request[1];
            $sent[] = $method . ' ' . str_replace('https://fixture.invalid/api/v3', '', is_string($url) ? $url : '');
        }

        return $sent;
    }

    public function testAProfileIsAddedForATagReadByItsIdAndReadBack(): void
    {
        $fixture = $this->fixture([Fixture::response(self::TAGS), Fixture::response(self::TAG), Fixture::response('[]'), Fixture::response(self::KEPT, 201), Fixture::response(self::KEPT)]);
        $added = $this->add($fixture);

        self::assertTrue($added->isSuccess(), $added->getMessage());
        self::assertSame([9, ['lock-mark'], [self::TERM], true], [$added->getValue()->id, $added->getValue()->tags, $added->getValue()->required, $added->getValue()->enabled]);
        self::assertSame(['get /tag', 'get /tag/4', 'get /releaseprofile', 'post /releaseprofile', 'get /releaseprofile/9'], self::sent($fixture));
        self::assertSame(['name' => 'Tabularr: Lock to MARK', 'enabled' => true, 'required' => [self::TERM], 'ignored' => [], 'indexerId' => 0, 'tags' => [4]], $fixture->requests[3][3]);
    }

    /** A tag that Sonarr does not answer by its ID now, or answers as another tag, sends no profile. */
    public function testNoProfileIsSentWithoutATagTheAppJustAnswered(): void
    {
        $answers = [
            'gone' => [Fixture::response(self::TAGS), Fixture::response('{"message":"NotFound"}', 404)],
            'another tag' => [Fixture::response(self::TAGS), Fixture::response('{"id":4,"label":"anime"}')],
            'no answer' => [Fixture::response(self::TAGS), Fixture::response('', 0, 'Operation timed out')],
            'not in the list' => [Fixture::response('[{"id":5,"label":"anime"}]')],
        ];
        foreach ($answers as $case => $responses) {
            // Every later request would be answered well, so only the check of the tag stops the add.
            $fixture = $this->fixture([...$responses, Fixture::response('[]'), Fixture::response(self::KEPT, 201), Fixture::response(self::KEPT)]);

            self::assertTrue($this->add($fixture)->isFailure(), $case);
            self::assertSame([], array_filter(self::sent($fixture), static fn(string $sent): bool => !str_starts_with($sent, 'get ')), $case);
        }
    }

    public function testAProfileKeptWithoutItsTagIsDeletedAtOnce(): void
    {
        $fixture = $this->fixture([Fixture::response(self::TAGS), Fixture::response(self::TAG), Fixture::response('[]'), Fixture::response(self::KEPT, 201), Fixture::response(self::UNTAGGED), Fixture::response('{}')]);
        $added = $this->add($fixture);

        self::assertTrue($added->isFailure());
        self::assertSame(ReleaseProfileFailure::KeptWithoutTag, $added->getFailureReason());
        self::assertStringContainsString('kept the release profile "Tabularr: Lock to MARK" without its tag, so Tabularr deleted that profile again', $added->getMessage());
        self::assertSame('delete /releaseprofile/9', array_last(self::sent($fixture)));
    }

    public function testAProfileWithoutItsTagThatCannotBeDeletedIsNamed(): void
    {
        $fixture = $this->fixture([Fixture::response(self::TAGS), Fixture::response(self::TAG), Fixture::response('[]'), Fixture::response(self::UNTAGGED, 201), Fixture::response('', 0, 'Operation timed out')]);
        $added = $this->add($fixture);

        self::assertTrue($added->isFailure());
        self::assertSame(ReleaseProfileFailure::LeftWithoutTag, $added->getFailureReason());
        self::assertSame('delete /releaseprofile/9', array_last(self::sent($fixture)));
    }

    /** Sonarr can add the profile and answer too late, so the list is read again for it. */
    public function testAnAddWhoseAnswerWasLostIsFoundAndChecked(): void
    {
        $lost = [Fixture::response(self::TAGS), Fixture::response(self::TAG), Fixture::response('[{"id":2,"name":"Mine","required":["x"],"tags":[1]}]'), Fixture::response('', 0, 'Operation timed out')];
        $listed = static fn(string $row): string => '[{"id":2,"name":"Mine","required":["x"],"tags":[1]},' . $row . ']';

        $fixture = $this->fixture([...$lost, Fixture::response($listed(self::KEPT)), Fixture::response(self::KEPT)]);
        self::assertTrue($this->add($fixture)->isSuccess());

        $fixture = $this->fixture([...$lost, Fixture::response($listed(self::UNTAGGED)), Fixture::response(self::UNTAGGED), Fixture::response('{}')]);
        self::assertSame(ReleaseProfileFailure::KeptWithoutTag, $this->add($fixture)->getFailureReason());
        self::assertSame('delete /releaseprofile/9', array_last(self::sent($fixture)));

        $fixture = $this->fixture([...$lost, Fixture::response('[{"id":2,"name":"Mine","required":["x"],"tags":[1]}]')]);
        self::assertTrue($this->add($fixture)->isFailure());
        self::assertSame('get /releaseprofile', array_last(self::sent($fixture)));
    }

    /** The answer to the add showed the tag, so a read that only failed deletes nothing. */
    public function testAGoodProfileThatCouldNotBeReadBackIsLeft(): void
    {
        $fixture = $this->fixture([Fixture::response(self::TAGS), Fixture::response(self::TAG), Fixture::response('[]'), Fixture::response(self::KEPT, 201), Fixture::response('', 500)]);
        $added = $this->add($fixture);

        self::assertTrue($added->isFailure());
        self::assertNotInstanceOf(ReleaseProfileFailure::class, $added->getFailureReason());
        self::assertSame('get /releaseprofile/9', array_last(self::sent($fixture)));
    }

    public function testAProfileAnotherRunAddedMeanwhileIsNotAddedTwice(): void
    {
        $fixture = $this->fixture([Fixture::response(self::TAGS), Fixture::response(self::TAG), Fixture::response('[' . self::KEPT . ']')]);

        self::assertTrue($this->add($fixture)->isSuccess());
        self::assertSame(['get /tag', 'get /tag/4', 'get /releaseprofile'], self::sent($fixture));
    }

    /** Radarr before version 5 keeps its terms as one text and gives a restriction no name. */
    public function testAnOldRadarrGetsARestriction(): void
    {
        $kept = '{"id":3,"required":"/[-\\\\[]MARK(?!\\\\w)/i","ignored":"","tags":[4]}';
        $fixture = $this->fixture([Fixture::response(self::TAGS), Fixture::response(self::TAG), Fixture::response('', 404), Fixture::response('[{"id":1,"required":"-MARK, dual","tags":[]}]'), Fixture::response($kept, 201), Fixture::response($kept)]);
        $added = $this->add($fixture, 'radarr');

        self::assertTrue($added->isSuccess(), $added->getMessage());
        self::assertSame(['get /tag', 'get /tag/4', 'get /releaseprofile', 'get /restriction', 'post /restriction', 'get /restriction/3'], self::sent($fixture));
        self::assertSame(['required' => self::TERM, 'ignored' => '', 'tags' => [4]], $fixture->requests[4][3]);
    }

    public function testProfilesAreReadWithTheNamesOfTheirTags(): void
    {
        $rows = '[{"id":1,"name":" Mine ","enabled":false,"required":"-MARK, dual","tags":[4,99],"excludedTags":[4],"indexerId":2},{"id":2,"required":["x"],"tags":[]},null]';
        $fixture = $this->fixture([Fixture::response($rows), Fixture::response(self::TAGS), Fixture::response(self::TAGS)]);
        $read = $this->service($fixture)->releaseProfiles('/library/Show');

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertEquals([
            new MediaManagerReleaseProfile(1, 'Mine', false, ['-MARK', 'dual'], ['lock-mark', '#99'], ['lock-mark'], true),
            new MediaManagerReleaseProfile(2, '', true, ['x'], []),
        ], $read->getValue());
    }

    /** Without the tags a lock would look like one for another tag, and the run would add a second. */
    public function testProfilesWhoseTagsCouldNotBeReadAreAFailure(): void
    {
        $fixture = $this->fixture([Fixture::response('[' . self::KEPT . ']'), Fixture::response('', 500)]);
        self::assertTrue($this->service($fixture)->releaseProfiles('/library/Show')->isFailure());

        foreach (['', '<html>', '{"id":1}'] as $body) {
            $fixture = $this->fixture([Fixture::response($body, $body === '' ? 500 : 200)]);
            self::assertTrue($this->service($fixture)->releaseProfiles('/library/Show')->isFailure());
        }
    }
}
