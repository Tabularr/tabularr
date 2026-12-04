<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Tvdb;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Tvdb\TvdbClient;
use App\Connections\Tvdb\TvdbEpisodes;
use App\Connections\Tvdb\TvdbLocale;
use App\Connections\Tvdb\TvdbModule;
use App\Connections\Tvdb\TvdbTitleMapper;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\MetadataProviderRequests;
use App\MetadataProvider\Models\MetadataProviderEpisodeList;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderSeason;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\InMemoryMetadataProviderTokens;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingSleeper;
use Tests\Unit\Connections\Tmdb\ScriptedHttpClient;

/** TheTVDB's season plots, one request for each listed season that has one in the language asked. */
final class TvdbEpisodesTest extends TestCase
{
    private const string BASE = 'https://api4.thetvdb.com/v4';

    public function testOnlyAListedSeasonWithAPlotInTheLanguageIsAsked(): void
    {
        $http = new ScriptedHttpClient([
            TvdbAnswers::login(),
            self::page([[1, 1, 'A plot.'], [2, 1, ''], [3, 1, '']]),
            TvdbAnswers::ok(['name' => 'One', 'overview' => ' The first season. ', 'language' => 'eng']),
        ]);

        $answers = $this->ask($http, [['en-US', [1 => 'spa,eng', 2 => 'spa,fra', 3 => '', 4 => 'eng']]]);

        $list = $answers[0]->getValue();
        self::assertSame([self::BASE . '/series/9/episodes/official/eng?page=0', self::BASE . '/seasons/101/translations/eng'], $this->urls($http), 'Season 2 has no English plot, season 3 none, and season 4 no episode.');
        self::assertSame(['The first season.', '', ''], self::plots($list));
        self::assertSame(['A plot.', '', ''], array_map(static fn($episode): string => $episode->overview, $list->episodes));
    }

    /** A season's name rides the answer its plot is asked by, so a season with no plot in the language keeps no name. */
    public function testASeasonKeepsTheNameItsTranslationAnswers(): void
    {
        $http = new ScriptedHttpClient([
            TvdbAnswers::login(),
            self::page([[1, 1, ''], [2, 1, ''], [3, 1, '']]),
            TvdbAnswers::ok(['name' => ' Winter is Coming ', 'overview' => 'The first season.', 'language' => 'eng']),
            TvdbAnswers::ok(['overview' => 'The third season.', 'language' => 'eng']),
        ]);

        $answer = $this->ask($http, [['en-US', [1 => 'eng', 2 => 'spa', 3 => 'eng']]])[0];

        self::assertTrue($answer->isSuccess(), $answer->getMessage());
        self::assertSame(['Winter is Coming', '', ''], array_map(static fn(MetadataProviderSeason $season): string => $season->name, $answer->getValue()->seasons));
    }

    public function testAListAskedForItsPlacesAloneAsksNoSeason(): void
    {
        $http = new ScriptedHttpClient([TvdbAnswers::login(), self::page([[1, 1, '']])]);

        $answer = $this->ask($http, [['en-US', [1 => 'eng']]], placesOnly: true)[0];

        self::assertTrue($answer->isSuccess(), $answer->getMessage());
        self::assertSame([self::BASE . '/series/9/episodes/official/eng?page=0'], $this->urls($http));
    }

    /** One call asks one series in two languages, each with its own episode list and season plots. */
    public function testOneSeriesIsAskedInTwoLanguagesInOneCall(): void
    {
        $http = new ScriptedHttpClient([
            TvdbAnswers::login(),
            self::page([[1, 1, 'A plot.']]),
            self::page([[1, 1, 'Una trama.']]),
            TvdbAnswers::ok(['overview' => 'A season.']),
            TvdbAnswers::ok(['overview' => 'Una temporada.']),
        ]);

        $answers = $this->ask($http, [['en-US', [1 => 'spa,eng']], ['es-ES', [1 => 'spa,eng']]]);

        self::assertSame(
            [self::BASE . '/series/9/episodes/official/eng?page=0', self::BASE . '/series/9/episodes/official/spa?page=0', self::BASE . '/seasons/101/translations/eng', self::BASE . '/seasons/101/translations/spa'],
            $this->urls($http),
        );
        self::assertTrue($answers[0]->isSuccess() && $answers[1]->isSuccess());
        self::assertSame([['A season.'], ['Una temporada.']], [self::plots($answers[0]->getValue()), self::plots($answers[1]->getValue())]);
    }

    /** TheTVDB answers 400 for a translation it does not hold, whatever the season's list said. */
    public function testASeasonTheTvdbAnswersWithAnErrorKeepsNoPlotAndTheListStands(): void
    {
        $http = new ScriptedHttpClient([
            TvdbAnswers::login(),
            self::page([[1, 1, ''], [2, 1, '']]),
            TvdbAnswers::json(400, ['status' => 'failure', 'message' => 'Invalid season id, language not found.']),
            TvdbAnswers::ok(['overview' => 'The second.']),
        ]);

        $answer = $this->ask($http, [['en-US', [1 => 'eng', 2 => 'eng']]])[0];

        self::assertTrue($answer->isSuccess(), $answer->getMessage());
        self::assertSame(['', 'The second.'], self::plots($answer->getValue()));
    }

    /** A first page that announces more pages than any series has is not believed, so the pass asks for none of them. */
    public function testAFirstPageThatAnnouncesFarTooManyPagesFailsItsSeriesAndAsksForNoMore(): void
    {
        $first = TvdbAnswers::ok(['episodes' => [['id' => 11, 'seasonNumber' => 1, 'number' => 1, 'name' => 'Episode']]], ['total_items' => 40_000_000, 'page_size' => 500]);
        $http = new ScriptedHttpClient([TvdbAnswers::login(), $first]);

        $answer = $this->ask($http, [['en-US', [1 => 'eng']]])[0];

        self::assertTrue($answer->isFailure());
        self::assertSame(MetadataProviderFailure::BadAnswer, $answer->getFailureReason());
        self::assertCount(1, $this->urls($http), 'Only the first page was asked for.');
    }

    /** A season TheTVDB did not answer fails its series, so the stored list stays for the next fetch. */
    public function testASeasonTheTvdbDidNotAnswerFailsItsSeries(): void
    {
        $http = new ScriptedHttpClient([TvdbAnswers::login(), self::page([[1, 1, '']]), TvdbAnswers::timeout()]);

        $answer = $this->ask($http, [['en-US', [1 => 'eng']]])[0];

        self::assertTrue($answer->isFailure());
        self::assertSame(MetadataProviderFailure::Unreachable, $answer->getFailureReason());
    }

    /** A plot has no other language to fall back to, where a name has the original. */
    public function testATitleTakesItsPlotAndTaglineInTheLanguageAskedAlone(): void
    {
        $record = [
            'id' => 5, 'name' => 'Ang Probinsyano', 'overview' => 'Isang pulis.', 'originalLanguage' => 'tgl',
            'translations' => ['overviewTranslations' => [
                ['language' => 'eng', 'overview' => ' A police officer. ', 'tagline' => 'Justice.'],
                ['language' => 'spa', 'overview' => ''],
            ]],
        ];
        $read = static function (string $language) use ($record): array {
            $title = TvdbTitleMapper::title($record, MediaKind::Series, $language, 'usa');

            return [$title->title, $title->overview, $title->tagline];
        };

        self::assertSame(['Ang Probinsyano', 'A police officer.', 'Justice.'], $read('eng'));
        self::assertSame(['Ang Probinsyano', '', ''], $read('spa'));
        self::assertSame(['Ang Probinsyano', 'Isang pulis.', ''], $read('tgl'), 'The record is in its original language.');
    }

    /**
     * @param list<array{string, array<int, string>}> $asks Each language tag, and the languages of each season's plot.
     * @return array<int, Result<MetadataProviderEpisodeList>>
     */
    private function ask(ScriptedHttpClient $http, array $asks, bool $placesOnly = false): array
    {
        $requests = [];
        foreach ($asks as [$tag, $seasons]) {
            $record = ['id' => 9, 'seasons' => []];
            foreach ($seasons as $number => $languages) {
                $record['seasons'][] = ['id' => 100 + $number, 'number' => $number, 'type' => ['type' => 'official'], 'overviewTranslations' => $languages === '' ? [] : [$languages]];
                $record['seasons'][] = ['id' => 200 + $number, 'number' => $number, 'type' => ['type' => 'dvd'], 'overviewTranslations' => ['eng']];
            }
            $order = TvdbTitleMapper::title($record, MediaKind::Series, 'eng', 'usa')->episodeOrders[0];
            $requests[] = ['id' => '9', 'order' => $order, 'seasons' => [], 'locale' => new MetadataProviderLocale($tag, 'US'), 'placesOnly' => $placesOnly];
        }
        $clock = new RecordingSleeper();
        $logger = new SpyLogger();
        $client = new TvdbClient($http, new MetadataProviderRequests(new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)), $logger), new InMemoryMetadataProviderTokens(), new ResultHandler($logger), $logger);
        $connection = new Connection('tvdb', 'TheTVDB', TvdbModule::TYPE, true, '', 443, true, '', 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', '');

        return (new TvdbEpisodes($client, new TvdbLocale(new LanguageUtils())))->episodes($connection, $requests, new MetadataProviderPass());
    }

    /**
     * @param list<array{int, int, string}> $episodes Season, number, and plot.
     * @return array{ok: bool, status: int, body: string, error: ?string, errno: int, content_type: string, headers?: array<string, string>}
     */
    private static function page(array $episodes): array
    {
        return TvdbAnswers::ok(
            ['episodes' => array_map(static fn(array $episode): array => ['id' => $episode[0] * 10 + $episode[1], 'seasonNumber' => $episode[0], 'number' => $episode[1], 'name' => 'Episode', 'overview' => $episode[2] === '' ? null : $episode[2]], $episodes)],
            ['total_items' => count($episodes), 'page_size' => 500],
        );
    }

    /** @return list<string> The URLs sent after the login. */
    private function urls(ScriptedHttpClient $http): array
    {
        return array_slice(array_column($http->sent, 'url'), 1);
    }

    /** @return list<string> */
    private static function plots(MetadataProviderEpisodeList $list): array
    {
        return array_map(static fn(MetadataProviderSeason $season): string => $season->overview, $list->seasons);
    }
}
