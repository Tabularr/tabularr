<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\OnlinePresets;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\MediaTable\OnlinePresets\OnlinePresetEntry;
use App\MediaTable\OnlinePresets\OnlinePresetListStore;
use App\MediaTable\OnlinePresets\OnlinePresetProblem;
use App\MediaTable\OnlinePresets\OnlinePresets;
use PHPUnit\Framework\TestCase;
use Tests\Support\Http\AnswersByUrlHttpClient;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\OnlinePresetsFactory;
use Tests\Support\OnlinePresetSwitch;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Unit\Connections\Tmdb\ScriptedHttpClient;

/**
 * Holds Online Presets to its switch and to the list it keeps for a day.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
final class OnlinePresetsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int NOW = 1_796_151_600;

    private string $root;

    private string $file;

    private OnlinePresetSwitch $switch;

    private ScriptedHttpClient $http;

    private OnlinePresets $online;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('online-presets');
        $this->file = $this->root . '/cache/online-presets.json';
        $this->switch = new OnlinePresetSwitch([true]);
        $this->http = new ScriptedHttpClient([]);
        $this->build($this->root);
    }

    public function testItIsOnUntilSomeoneTurnsItOffAndOffAsksNothing(): void
    {
        self::assertTrue(SettingsRegistry::defaultBool(OnlinePresets::SETTING));
        $this->switch->answers = [];
        self::assertTrue($this->online->isOn());
        $this->switch->answers = [false];

        self::assertFalse($this->online->isOn());
        self::assertSame(OnlinePresetProblem::Off, $this->online->list('filter', self::NOW)->getFailureReason());
        self::assertSame(OnlinePresetProblem::Off, $this->online->preset('a1b2c3d4', self::NOW)->getFailureReason());
        self::assertSame([], $this->http->sent);
    }

    public function testASwitchThatCannotBeReadIsOff(): void
    {
        $this->switch->isBroken = true;

        self::assertSame(OnlinePresetProblem::Off, $this->online->list('filter', self::NOW)->getFailureReason());
        self::assertSame([], $this->http->sent);
    }

    public function testTheListIsAskedForOnceADayForAllKinds(): void
    {
        $this->script($this->answer(), $this->answer());

        foreach (['filter', 'column', 'style', 'filter'] as $kind) {
            $listed = $this->online->list($kind, self::NOW + 60)->getValue();
            self::assertSame([$kind], array_map(static fn(OnlinePresetEntry $entry): string => $entry->kind, $listed['presets']));
            self::assertSame([self::NOW + 60, true], [$listed['read_at'], $listed['kept']]);
        }
        self::assertCount(1, $this->http->sent);

        self::assertTrue($this->online->list('filter', self::NOW + 60 + 86_399)->isSuccess());
        self::assertCount(1, $this->http->sent, 'The list was not kept for a day.');
        self::assertTrue($this->online->list('filter', self::NOW + 60 + 86_400)->isSuccess());
        self::assertCount(2, $this->http->sent, 'A list older than a day was shown.');
    }

    public function testAPresetThatIsGoneIsRememberedUntilItIsBack(): void
    {
        $gone = ['ok' => false, 'status' => 404, 'body' => '{"version":1,"error":"not-found"}', 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
        $back = ['ok' => true, 'status' => 200, 'body' => json_encode(['version' => 2, 'preset' => ['id' => '00000002', 'kind' => 'filter', 'name' => 'One', 'file' => '{}']], JSON_THROW_ON_ERROR), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
        $this->script($this->answer(), $gone, $gone, $back);
        $isGone = fn(): bool => $this->online->list('filter', self::NOW + 10)->getValue()['presets'][0]->isGone;

        self::assertFalse($isGone());
        foreach ([1, 2] as $_) {
            self::assertSame(OnlinePresetProblem::Gone, $this->online->preset('00000002', self::NOW + 10)->getFailureReason());
            self::assertTrue($isGone(), 'The list does not say that it is gone.');
        }
        self::assertSame(self::NOW + 10, $this->online->list('filter', self::NOW + 20)->getValue()['read_at'], 'Remembering it made the list newer.');
        self::assertTrue($this->online->preset('00000002', self::NOW + 10)->isSuccess());
        self::assertFalse($isGone());
        self::assertCount(4, $this->http->sent);
    }

    /** A pasted link and Send to My Tabularr are the person's own act, so they ask with Online Presets off too. */
    public function testAPresetThePersonNamedIsAskedForWhetherItIsOnOrOff(): void
    {
        $preset = ['ok' => true, 'status' => 200, 'body' => json_encode(['version' => 2, 'preset' => ['id' => '00000002', 'kind' => 'filter', 'name' => 'One', 'file' => '{}']], JSON_THROW_ON_ERROR), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
        $this->script($preset, ['ok' => true, 'status' => 204, 'body' => '', 'error' => null, 'errno' => CURLE_OK, 'content_type' => ''], $preset);
        $this->switch->answers = [false];

        self::assertSame('00000002', $this->online->named('00000002', self::NOW)->getValue()->entry->id);
        self::assertFileDoesNotExist($this->file, 'A named preset kept a list while it was off.');
        self::assertSame(OnlinePresetProblem::Off, $this->online->preset('00000002', self::NOW)->getFailureReason(), 'Browsing asks while it is off.');
        self::assertSame(OnlinePresetProblem::Off, $this->online->saved('00000002')->getFailureReason());
        self::assertTrue($this->online->saved('00000002', true)->isSuccess(), 'The save of a named preset is not counted.');
        self::assertSame(OnlinePresetProblem::Gone, $this->online->named('../x', self::NOW)->getFailureReason());
        self::assertSame(['https://presets.tabularr.com/api/2/presets/00000002.json', 'https://presets.tabularr.com/api/2/presets/00000002/saved'], array_column($this->http->sent, 'url'));
        self::assertTrue($this->online->named('00000002', self::NOW)->isSuccess());
    }

    public function testAnyOtherFailureSaysNothingOfThePreset(): void
    {
        $this->script($this->answer(), ['ok' => false, 'status' => 503, 'body' => '', 'error' => null, 'errno' => CURLE_OK, 'content_type' => ''], ['ok' => false, 'status' => 404, 'body' => '', 'error' => null, 'errno' => CURLE_OK, 'content_type' => '']);
        self::assertTrue($this->online->list('filter', self::NOW)->isSuccess());

        self::assertTrue($this->online->preset('00000002', self::NOW)->isFailure());
        self::assertTrue($this->online->preset('ffffffff', self::NOW)->isFailure());
        self::assertFalse($this->online->list('filter', self::NOW)->getValue()['presets'][0]->isGone);
    }

    public function testThatAPresetWasSavedIsToldOnceAndOnlyWhileItIsOn(): void
    {
        $this->script(['ok' => true, 'status' => 204, 'body' => '', 'error' => null, 'errno' => CURLE_OK, 'content_type' => ''], ['ok' => false, 'status' => 500, 'body' => '', 'error' => null, 'errno' => CURLE_OK, 'content_type' => '']);

        self::assertTrue($this->online->saved('00000002')->isSuccess());
        self::assertTrue($this->online->saved('00000002')->isFailure());
        self::assertSame(['https://presets.tabularr.com/api/2/presets/00000002/saved'], array_values(array_unique(array_column($this->http->sent, 'url'))));

        $this->switch->answers = [false];
        self::assertSame(OnlinePresetProblem::Off, $this->online->saved('00000002')->getFailureReason());
        self::assertCount(2, $this->http->sent);
    }

    public function testAFailureKeepsNoListAndIsAskedAgainAfterTheWait(): void
    {
        $this->script(self::down(), $this->answer());

        self::assertSame(OnlinePresetProblem::Unreached, $this->online->list('filter', self::NOW)->getFailureReason());
        self::assertFileDoesNotExist($this->file);
        self::assertTrue($this->online->list('filter', self::NOW + SettingsRegistry::ONLINE_PRESETS_RETRY_SECONDS)->isSuccess());
    }

    public function testOffRemovesTheKeptList(): void
    {
        $this->script($this->answer());
        self::assertTrue($this->online->list('filter', self::NOW)->isSuccess());
        self::assertFileExists($this->file);

        $this->switch->answers = [false];
        self::assertTrue($this->online->preset('a1b2c3d4', self::NOW)->isFailure());
        self::assertFileDoesNotExist($this->file);
        self::assertCount(1, $this->http->sent);
    }

    public function testAListThatWasAskedForWhileItWasTurnedOffIsNotKept(): void
    {
        foreach ([[true, true, false], [true, true, true, false]] as $answers) {
            $this->script($this->answer());
            $this->switch->answers = $answers;

            self::assertSame(OnlinePresetProblem::Off, $this->online->list('filter', self::NOW)->getFailureReason());
            self::assertFileDoesNotExist($this->file);
        }
    }

    /** Each request holds one of two workers for as long as the website takes. */
    public function testWhileOneRequestAsksNoOtherDoes(): void
    {
        $meanwhile = null;
        foreach ([
            fn(OnlinePresets $online): Result => $online->list('filter', self::NOW),
            fn(OnlinePresets $online): Result => $online->preset('00000002', self::NOW),
            fn(OnlinePresets $online): Result => $online->saved('00000002'),
        ] as $ask) {
            $asked = 0;
            $website = self::createStub(HttpClient::class);
            $answer = function () use (&$asked, &$meanwhile, $ask): array {
                $asked++;
                $since = hrtime(true);
                $meanwhile = $ask($this->another());
                self::assertLessThan(3.0, (hrtime(true) - $since) / 1e9, 'The other request held its worker too.');

                return $this->answer();
            };
            $website->method('get')->willReturnCallback($answer);
            $website->method('request')->willReturnCallback($answer);

            self::assertNotSame(OnlinePresetProblem::Busy, $ask($this->over($website))->getFailureReason());
            self::assertSame(1, $asked);
            self::assertSame(OnlinePresetProblem::Busy, $meanwhile?->getFailureReason());
            self::assertNotSame(OnlinePresetProblem::Busy, $ask($this->over(new ScriptedHttpClient([$this->answer()])))->getFailureReason(), 'The turn was kept.');
            @unlink($this->file);
        }
        self::assertTrue(OnlinePresetProblem::Busy->isPassing());
    }

    public function testARequestThatWaitedForItsTurnReadsTheListTheOtherKept(): void
    {
        $this->script($this->answer());
        $store = new OnlinePresetListStore($this->config(), new SpyLogger());
        // The other one keeps its list between this one's first look and its turn.
        $this->switch->onRead = function (int $reads) use ($store): void {
            if ($reads === 2) {
                $store->write([OnlinePresetEntry::fromList(['id' => '0000000a', 'kind' => 'filter', 'name' => 'Kept']) ?? self::fail('No entry.')], self::NOW, false);
            }
        };

        self::assertSame(['0000000a'], array_map(static fn(OnlinePresetEntry $entry): string => $entry->id, $this->online->list('filter', self::NOW)->getValue()['presets']));
        self::assertSame([], $this->http->sent);
    }

    public function testARequestThatIsTurnedOffWhileItWaitsAsksNothing(): void
    {
        foreach ([fn(): Result => $this->online->list('filter', self::NOW), fn(): Result => $this->online->preset('00000002', self::NOW), fn(): Result => $this->online->saved('00000002')] as $ask) {
            $this->switch->answers = [true, false];
            self::assertSame(OnlinePresetProblem::Off, $ask()->getFailureReason());
            self::assertSame([], $this->http->sent);
        }
    }

    public function testTheSweepDeletesAListNothingMayRead(): void
    {
        self::assertSame(0, $this->online->sweep(self::NOW));
        $this->script($this->answer(), $this->answer());
        self::assertTrue($this->online->list('filter', self::NOW)->isSuccess());

        self::assertSame(0, $this->online->sweep(self::NOW + 1), 'A list that is read was deleted.');
        self::assertSame(0, $this->online->sweep(self::NOW + 86_400), 'A list shown while the website is down was deleted.');
        self::assertFileExists($this->file);
        self::assertSame(1, $this->online->sweep(self::NOW + SettingsRegistry::ONLINE_PRESETS_LIST_KEPT_SECONDS));
        self::assertFileDoesNotExist($this->file);

        self::assertTrue($this->online->list('filter', self::NOW)->isSuccess());
        $this->switch->answers = [false];
        self::assertSame(1, $this->online->sweep(self::NOW + 1));
        self::assertFileDoesNotExist($this->file);
    }

    /** The cards built from a list go with it, and are never kept while no list is. */
    public function testTheCardsKeptBesideAListGoWithIt(): void
    {
        $made = 0;
        $make = static function () use (&$made): array {
            $made++;

            return ['00000002' => ['card' => null, 'refused' => '']];
        };
        $cards = $this->root . '/cache/online-presets-cards-filter.json';
        self::assertSame(['00000002' => ['card' => null, 'refused' => '']], $this->online->cards('filter', self::NOW, 'build', $make));
        self::assertFileDoesNotExist($cards, 'Cards were kept with no list.');

        $this->script($this->answer());
        self::assertTrue($this->online->list('filter', self::NOW)->isSuccess());
        $this->online->cards('filter', self::NOW, 'build', $make);
        $this->online->cards('filter', self::NOW, 'build', $make);
        self::assertSame(2, $made, 'The cards of one list were made twice.');
        self::assertFileExists($cards);
        $this->online->cards('filter', self::NOW, 'another build', $make);
        $this->online->cards('filter', self::NOW + 1, 'another build', $make);
        self::assertSame(4, $made, 'Cards of another build or another list were shown.');

        unlink($this->file);
        self::assertSame(1, $this->online->sweep(self::NOW), 'Cards left without their list were not swept.');
        self::assertSame([], glob($this->root . '/cache/online-presets*') ?: []);

        $this->script($this->answer());
        self::assertTrue($this->online->list('filter', self::NOW)->isSuccess());
        $this->online->cards('filter', self::NOW, 'build', $make);
        $this->switch->answers = [false];
        self::assertSame(OnlinePresetProblem::Off, $this->online->list('filter', self::NOW)->getFailureReason());
        self::assertSame([], glob($this->root . '/cache/online-presets*') ?: [], 'Turning Online Presets off left its cards.');
    }

    public function testAnOlderListShowsWhileTheWebsiteCannotBeReached(): void
    {
        $down = ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'x', 'errno' => CURLE_COULDNT_CONNECT, 'content_type' => ''];
        $this->script($this->answer(), $down, $down, $this->answer());
        self::assertTrue($this->online->list('filter', self::NOW)->isSuccess());

        $later = self::NOW + 3 * 86_400;
        $listed = $this->online->list('filter', $later);
        self::assertTrue($listed->isSuccess());
        $value = $listed->getValue();
        self::assertSame([self::NOW, true, true, true], [$value['read_at'], $value['kept'], $value['stale'], $value['passing']]);
        self::assertSame(OnlinePresetProblem::Unreached->sentence(), $value['problem']);
        self::assertCount(1, $value['presets']);

        self::assertSame(OnlinePresetProblem::Unreached, $this->online->list('filter', self::NOW + SettingsRegistry::ONLINE_PRESETS_LIST_KEPT_SECONDS)->getFailureReason(), 'A list older than the website promises was shown.');

        $fresh = $this->online->list('filter', $later)->getValue();
        self::assertSame([$later, false, ''], [$fresh['read_at'], $fresh['stale'], $fresh['problem']]);
    }

    public function testAFailureThatCanPassAsksNothingForAMinuteAndSaysWhen(): void
    {
        $this->script(self::down(), $this->answer());

        self::assertSame(OnlinePresetProblem::Unreached, $this->online->list('filter', self::NOW)->getFailureReason());
        self::assertSame(60, $this->online->retryIn(self::NOW));

        self::assertSame(OnlinePresetProblem::Unreached, $this->online->list('filter', self::NOW + 59)->getFailureReason(), 'The wait did not say what failed.');
        self::assertCount(1, $this->http->sent, 'The website was asked again during the wait.');
        self::assertSame(1, $this->online->retryIn(self::NOW + 59));
        self::assertSame(OnlinePresetProblem::Unreached, $this->another()->list('filter', self::NOW + 30)->getFailureReason(), 'Another worker asked during the wait.');

        self::assertTrue($this->online->list('filter', self::NOW + 60)->isSuccess());
        self::assertCount(2, $this->http->sent);
        self::assertSame(0, $this->online->retryIn(self::NOW + 60), 'A list that came still waits.');
    }

    /**
     * A website that answers slowly is the one a wait spares most, so the minute begins when the read failed and
     * not when its request began, and a request that began before the read failed finds the wait too.
     */
    public function testTheWaitBeginsWhenTheReadFailedHoweverLongItTook(): void
    {
        $slow = new AnswersByUrlHttpClient(static function (): array {
            usleep(1_100_000);

            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'x', 'errno' => CURLE_OPERATION_TIMEDOUT, 'content_type' => ''];
        });
        $next = new AnswersByUrlHttpClient(fn(): array => $this->answer());

        self::assertSame(OnlinePresetProblem::Slow, $this->over($slow)->list('filter', self::NOW)->getFailureReason());

        self::assertSame(60, $this->online->retryIn(self::NOW + 1), 'The wait was counted from when the request began, so the second the read took was taken off it.');
        self::assertSame(OnlinePresetProblem::Slow, $this->over($next)->list('filter', self::NOW)->getFailureReason(), 'A request that began before the read failed did not find the wait.');
        self::assertSame(OnlinePresetProblem::Slow, $this->over($next)->list('filter', self::NOW + 60)->getFailureReason(), 'The wait ended a minute after the request began.');
        self::assertSame([], $next->asked, 'The website was asked again during the wait.');
        self::assertTrue($this->over($next)->list('filter', self::NOW + 61)->isSuccess());
    }

    public function testAKeptListShowsDuringTheWaitWithWhenTheWebsiteIsAskedAgain(): void
    {
        $this->script($this->answer(), self::down(), $this->answer());
        self::assertSame(0, $this->online->list('filter', self::NOW)->getValue()['retry_in']);
        $later = self::NOW + 2 * 86_400;

        $waits = array_map(fn(int $after): array => $this->online->list('filter', $later + $after)->getValue(), [0, 30]);
        self::assertSame([[true, 60, OnlinePresetProblem::Unreached->sentence()], [true, 30, OnlinePresetProblem::Unreached->sentence()]], array_map(static fn(array $value): array => [$value['stale'], $value['retry_in'], $value['problem']], $waits));
        self::assertCount(2, $this->http->sent);

        $fresh = $this->online->list('filter', $later + 60)->getValue();
        self::assertSame([false, 0, $later + 60], [$fresh['stale'], $fresh['retry_in'], $fresh['read_at']]);
    }

    public function testAnAnswerThatWillNotChangeStartsNoWait(): void
    {
        $later = ['ok' => true, 'status' => 200, 'body' => '{"version":99,"presets":[]}', 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
        $this->script($later, $this->answer());

        self::assertSame(OnlinePresetProblem::Later, $this->online->list('filter', self::NOW)->getFailureReason());
        self::assertSame(0, $this->online->retryIn(self::NOW));
        self::assertTrue($this->online->list('filter', self::NOW + 1)->isSuccess());
    }

    public function testFiveOpensOfAListThatKeepsChangingAskOnlyOnce(): void
    {
        $http = new AnswersByUrlHttpClient(static fn(string $url): array => str_ends_with($url, '/api/2/index.json')
            ? AnswersByUrlHttpClient::json(200, ['version' => 2, 'presets' => [], 'parts' => array_map(static fn(int $part): string => '/api/2/index/' . $part . '.json?list=0123456789abcdef', range(2, 8)), 'collections' => []])
            : AnswersByUrlHttpClient::json(409, ['version' => 2, 'error' => 'changed']));
        $online = $this->over($http);
        $this->store()->write([OnlinePresetEntry::fromList(['id' => '00000001', 'kind' => 'filter', 'name' => 'Kept', 'number' => 1]) ?? self::fail('No entry.')], self::NOW - 2 * 86_400, false);

        $asked = [];
        foreach (range(1, 5) as $open) {
            self::assertTrue($online->list('filter', self::NOW + 10 * $open)->getValue()['stale']);
            $asked[] = count($http->asked);
        }

        self::assertSame([24, 24, 24, 24, 24], $asked, 'An open or Try Again during the wait asked the website.');
    }

    public function testACutListSaysSoAndHowManyItHolds(): void
    {
        $presets = array_map(static fn(int $i): array => ['id' => sprintf('%08x', $i), 'kind' => $i % 2 === 0 ? 'filter' : 'style', 'name' => 'One', 'number' => 1], range(1, SettingsRegistry::ONLINE_PRESETS_MOST + 1));
        $this->script(['ok' => true, 'status' => 200, 'body' => json_encode(['version' => 1, 'presets' => $presets], JSON_THROW_ON_ERROR), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json']);

        $asked = $this->online->list('filter', self::NOW)->getValue();
        $kept = $this->online->list('filter', self::NOW + 1)->getValue();

        self::assertSame([true, SettingsRegistry::ONLINE_PRESETS_MOST], [$asked['cut'], $asked['held']]);
        self::assertSame([true, SettingsRegistry::ONLINE_PRESETS_MOST], [$kept['cut'], $kept['held']], 'The kept list forgot that it was cut.');
        self::assertCount(1, $this->http->sent);
    }

    public function testAWholeListSaysItIsWhole(): void
    {
        $this->script($this->answer());

        $value = $this->online->list('filter', self::NOW)->getValue();

        self::assertSame([false, 3], [$value['cut'], $value['held']]);
    }

    public function testAnOlderListIsNotShownForAnAnswerThatWillNotChange(): void
    {
        $later = ['ok' => true, 'status' => 200, 'body' => '{"version":99,"presets":[]}', 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
        $this->script($this->answer(), $later);
        self::assertTrue($this->online->list('filter', self::NOW)->isSuccess());

        self::assertTrue($this->online->list('filter', self::NOW + 2 * 86_400)->isFailure());
    }

    public function testAKeptListThatIsDamagedOrFromTheFutureIsAskedForAgain(): void
    {
        $this->script($this->answer(), $this->answer(), $this->answer(), $this->answer(), $this->answer());
        self::assertTrue($this->online->list('filter', self::NOW)->isSuccess());
        $kept = (string) file_get_contents($this->file);

        foreach (['', '{', substr($kept, 0, 40), str_replace((string) self::NOW, (string) (self::NOW + 10), $kept)] as $i => $damaged) {
            file_put_contents($this->file, $damaged);
            self::assertTrue($this->online->list('filter', self::NOW)->isSuccess());
            self::assertCount($i + 2, $this->http->sent);
        }
    }

    public function testAKeptListIsReadWithTheSameChecks(): void
    {
        mkdir(dirname($this->file));
        file_put_contents($this->file, json_encode(['read_at' => self::NOW, 'presets' => [['id' => '../../x', 'kind' => 'filter', 'name' => 'x'], ['id' => 'a1b2c3d4', 'kind' => 'filter', 'name' => "A\u{202E}B"]]], JSON_THROW_ON_ERROR));

        $listed = $this->online->list('filter', self::NOW)->getValue();
        self::assertSame([['a1b2c3d4', 'AB']], array_map(static fn(OnlinePresetEntry $entry): array => [$entry->id, $entry->name], $listed['presets']));
    }

    public function testAnInstallThatCannotWriteShowsTheListAndSaysItWasNotKept(): void
    {
        file_put_contents($this->root . '/cache', 'A file where the folder would be.');
        $this->script($this->answer(), $this->answer());

        $listed = $this->online->list('filter', self::NOW)->getValue();
        self::assertFalse($listed['kept']);
        self::assertCount(1, $listed['presets']);
        self::assertTrue($this->online->list('filter', self::NOW)->isSuccess());
    }

    public function testAnInstallWithNoDataFolderKeepsNothing(): void
    {
        $this->root = '';
        $this->script($this->answer());

        self::assertFalse($this->online->list('filter', self::NOW)->getValue()['kept']);
        self::assertTrue($this->online->forget());
        self::assertSame(0, $this->online->sweep(self::NOW));
    }

    private function build(string $root): void
    {
        $this->online = OnlinePresetsFactory::of($this->http, $this->config($root), $this->switch);
    }

    private function config(?string $root = null): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($root ?? $this->root);
        $config->method('getDbDir')->willReturn('');

        return $config;
    }

    /** Online Presets of the same install, in another worker. */
    private function another(): OnlinePresets
    {
        return $this->over(new ScriptedHttpClient([]));
    }

    private function over(HttpClient $http): OnlinePresets
    {
        return OnlinePresetsFactory::of($http, $this->config(), $this->switch, $this->root . '/online-presets.lock');
    }

    /** @return HttpResponse */
    private static function down(): array
    {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'x', 'errno' => CURLE_COULDNT_CONNECT, 'content_type' => ''];
    }

    private function store(): OnlinePresetListStore
    {
        return new OnlinePresetListStore($this->config(), new SpyLogger());
    }

    /** @param HttpResponse ...$responses */
    private function script(array ...$responses): void
    {
        $sent = $this->http->sent;
        $this->http = new ScriptedHttpClient(array_values($responses));
        $this->http->sent = $sent;
        $this->build($this->root);
    }

    /** @return HttpResponse */
    private function answer(): array
    {
        $presets = array_map(static fn(string $kind, int $i): array => ['id' => '0000000' . $i, 'kind' => $kind, 'name' => 'One', 'category' => 'Video', 'description' => '', 'words' => '', 'author' => 'x', 'license' => 'CC0 1.0', 'number' => 1], ['column', 'filter', 'style'], [1, 2, 3]);

        return ['ok' => true, 'status' => 200, 'body' => json_encode(['version' => 1, 'presets' => $presets], JSON_THROW_ON_ERROR), 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json; charset=utf-8'];
    }
}
