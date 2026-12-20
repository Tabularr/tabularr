<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Connections\Servarr\Clients\ServarrCommandClient;
use App\Connections\Servarr\Clients\ServarrCommandWaiter;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLanguageClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrValidationError;
use App\Connections\Servarr\Resolution\ServarrTitleHolder;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrTitleEdits;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Models\MediaManagerTitleEditOutcome;
use App\MediaManager\Models\MediaManagerTitleField;
use App\MediaManager\Models\MediaManagerTitleFieldKind;
use App\MediaManager\Models\MediaManagerTitleFieldOption;
use App\MediaManager\Models\MediaManagerTitleForm;
use App\MediaManager\Models\MediaManagerTitlePatch;
use App\MediaManager\Models\MediaManagerTitleRef;
use App\MediaManager\Models\MediaManagerTitleState;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use Closure;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Connections\Servarr\NoOwedPathSender;
use Tests\Support\Logging\SpyLogger;

/**
 * Drives {@see ServarrTitleEdits} through the real Servarr clients against a scripted app.
 *
 * The fake app holds one item, answers `GET` for it and the option lists, and stores a `PUT`
 * after running {@see $rules}, which stand in for Sonarr's and Radarr's own auto tagging and
 * validation. Its commands answer from {@see $commands}, and the waiter's clock advances by
 * each sleep, so a wait costs no time.
 */
final class ServarrTitleEditsTest extends TestCase
{
    use AssertsResults;

    private const int ITEM_ID = 5;

    /** @var array<string, mixed> */
    private array $item = [];

    /** @var (Closure(array<mixed>): array{int, mixed})|null the status and the record or body a PUT answers */
    private ?Closure $rules = null;

    /** @var list<array<string, mixed>> */
    private array $commands = [];

    /** @var (Closure(): void)|null runs when a command finishes, as a refresh saving its own copy */
    private ?Closure $onCommandFinished = null;

    private bool $unreachable = false;

    /** @var list<array{string, string, mixed}> method, path, body */
    private array $requests = [];

    /** @var list<int> */
    private array $sleeps = [];

    private float $clock = 0.0;

    public function testTypesLeaveLidarrOut(): void
    {
        self::assertSame(['radarr', 'sonarr'], $this->editor('sonarr')->types());
    }

    public function testSonarrFiveFormShowsEveryRowWithTheAppsValues(): void
    {
        $this->item = $this->sonarrFiveSeries();

        $form = $this->form('sonarr');

        self::assertSame('Sonarr Main', $form->connectionName);
        self::assertSame(
            ['monitored', 'monitorNewItems', 'seasonFolder', 'qualityProfileId', 'seriesType', 'language', 'seasonType', 'path', 'tags'],
            array_map(static fn(MediaManagerTitleField $field): string => $field->key, $form->fields),
        );
        self::assertTrue($this->field($form, 'monitored')->value);
        self::assertSame(MediaManagerTitleFieldKind::Toggle, $this->field($form, 'monitored')->kind);
        self::assertSame('Sonarr searches for this series while it is monitored.', $this->field($form, 'monitored')->description);
        self::assertSame('2', $this->field($form, 'qualityProfileId')->value);
        self::assertSame(['1' => 'Any', '2' => 'HD-1080p'], self::options($this->field($form, 'qualityProfileId')));
        self::assertSame(['all' => 'All seasons', 'none' => 'None'], self::options($this->field($form, 'monitorNewItems')));
        self::assertSame('anime', $this->field($form, 'seriesType')->value);
        self::assertSame('8', $this->field($form, 'language')->value);
        self::assertSame(['official' => 'Aired Order', 'dvd' => 'DVD Order'], self::options($this->field($form, 'seasonType')));
        self::assertSame('Sonarr keeps the episode order of a series that has episode files.', $this->field($form, 'seasonType')->disabledReason);
        self::assertFalse($this->field($form, 'seasonType')->isEditable());
        self::assertSame(['1' => 'anime', '3' => 'hd'], self::options($this->field($form, 'tags')));
        self::assertSame(['1', '3'], $this->field($form, 'tags')->value);
        self::assertSame('/tv/Show', $this->field($form, 'path')->value);
        self::assertSame('/media/Series/Show', $this->field($form, 'path')->detail);
    }

    public function testLanguageOptionsLeaveOutOriginalAndUnknown(): void
    {
        $this->item = $this->sonarrFiveSeries();

        $options = self::options($this->field($this->form('sonarr'), 'language'));

        self::assertSame(['1' => 'English', '8' => 'Japanese'], $options);
    }

    public function testALanguageTheDialogHidesStillShowsAsTheCurrentValue(): void
    {
        $this->item = $this->sonarrFiveSeries(['language' => ['id' => 0, 'name' => 'Unknown']]);

        $field = $this->field($this->form('sonarr'), 'language');

        self::assertSame('0', $field->value);
        self::assertSame(['1' => 'English', '8' => 'Japanese', '0' => 'Unknown'], self::options($field));
    }

    public function testEpisodeOrderOfASeriesWithNoFilesIsEditable(): void
    {
        $this->item = $this->sonarrFiveSeries(['statistics' => ['episodeFileCount' => 0]]);

        $field = $this->field($this->form('sonarr'), 'seasonType');

        self::assertNull($field->disabledReason);
        self::assertTrue($field->isEditable());
    }

    public function testEpisodeOrderWithNoOfferedOrdersStaysLocked(): void
    {
        $this->item = $this->sonarrFiveSeries(['seasonTypes' => [], 'statistics' => ['episodeFileCount' => 0]]);

        $field = $this->field($this->form('sonarr'), 'seasonType');

        self::assertSame('Sonarr lists no episode orders for this series.', $field->disabledReason);
        self::assertFalse($field->isEditable());
    }

    public function testSonarrFourFormHasNoLanguageOrEpisodeOrder(): void
    {
        $this->item = $this->sonarrFourSeries();

        $form = $this->form('sonarr');

        self::assertNull($form->field('language'));
        self::assertNull($form->field('seasonType'));
        self::assertNotNull($form->field('monitorNewItems'));
        self::assertNotContains('/api/v3/language', array_column($this->requests, 1));
    }

    public function testRadarrFormHasTheMovieRows(): void
    {
        $this->item = $this->radarrMovie();

        $form = $this->form('radarr');

        self::assertSame(
            ['monitored', 'qualityProfileId', 'minimumAvailability', 'path', 'tags'],
            array_map(static fn(MediaManagerTitleField $field): string => $field->key, $form->fields),
        );
        self::assertSame('released', $this->field($form, 'minimumAvailability')->value);
        self::assertSame('Radarr searches for this movie while it is monitored.', $this->field($form, 'monitored')->description);
        self::assertNull($this->field($form, 'path')->detail);
    }

    public function testAnUnreachableAppFailsTheFormAndTheSaveAndWritesNothing(): void
    {
        $this->item = $this->radarrMovie();
        $this->unreachable = true;

        self::assertTrue($this->editor('radarr')->form($this->ref('radarr'))->isFailure());
        $saved = $this->editor('radarr')->save($this->ref('radarr'), new MediaManagerTitlePatch(['monitored' => false]));

        self::assertTrue($saved->isFailure());
        self::assertStringContainsString('Radarr Main did not answer at radarr', $saved->getMessage());
        self::assertNotContains('PUT', array_column($this->requests, 0));
    }

    public function testAPlainChangeIsKeptAndSentOverTheFreshRecord(): void
    {
        $this->item = $this->radarrMovie();

        $outcome = $this->save('radarr', ['minimumAvailability' => 'announced', 'monitored' => false]);

        self::assertTrue($outcome->keptEverything());
        self::assertSame(['minimumAvailability', 'monitored'], $outcome->kept);
        $put = $this->lastPut();
        self::assertSame('/api/v3/movie/5?moveFiles=false', $put[1]);
        self::assertSame('announced', $put[2]['minimumAvailability']);
        self::assertFalse($put[2]['monitored']);
        self::assertSame('Naruto', $put[2]['title']);
        self::assertFalse($this->state($outcome)->monitored);
        self::assertSame('HD-1080p', $this->state($outcome)->qualityProfile);
    }

    public function testAChangeMadeInTheAppAfterTheFormWasReadSurvivesTheSave(): void
    {
        $this->item = $this->radarrMovie();
        $this->form('radarr');
        $this->item['tags'] = [1, 3, 4];
        $this->item['monitored'] = false;

        $outcome = $this->save('radarr', ['minimumAvailability' => 'announced']);

        $put = $this->lastPut();
        self::assertSame([1, 3, 4], $put[2]['tags']);
        self::assertFalse($put[2]['monitored']);
        self::assertSame([], $outcome->addedTags);
        self::assertSame(['1', '3', '4'], $this->state($outcome)->tagIds);
    }

    public function testAFieldTheAppRevertsIsRefusedWithTheValueItKept(): void
    {
        $this->item = $this->sonarrFourSeries();
        $this->rules = static function (array $record): array {
            $record['seasonFolder'] = true;

            return [202, $record];
        };

        $outcome = $this->save('sonarr', ['seasonFolder' => false]);

        self::assertTrue($outcome->isAccepted());
        self::assertSame([], $outcome->kept);
        self::assertCount(1, $outcome->refused);
        self::assertSame('seasonFolder', $outcome->refused[0]->key);
        self::assertSame('Use Season Folders', $outcome->refused[0]->label);
        self::assertSame('true', $outcome->refused[0]->keptValue);
        self::assertSame('on', $outcome->refused[0]->keptLabel);
    }

    public function testATagARuleAddsIsReportedWithItsLabel(): void
    {
        $this->item = $this->radarrMovie(['qualityProfileId' => 1, 'tags' => [1]]);
        $this->rules = static function (array $record): array {
            if ($record['qualityProfileId'] === 2) {
                $record['tags'] = [1, 3];
            }

            return [202, $record];
        };

        $outcome = $this->save('radarr', ['qualityProfileId' => '2']);

        self::assertSame(['qualityProfileId'], $outcome->kept);
        self::assertEquals([new MediaManagerTitleFieldOption('3', 'hd')], $outcome->addedTags);
        self::assertSame([], $outcome->removedTags);
        self::assertFalse($outcome->keptEverything());
        self::assertSame([1], $this->lastPut()[2]['tags']);
    }

    public function testATagARuleRemovesIsReported(): void
    {
        $this->item = $this->sonarrFourSeries(['seriesType' => 'standard', 'tags' => [1, 3]]);
        $this->rules = static function (array $record): array {
            if ($record['qualityProfileId'] === 1) {
                $record['tags'] = [1];
            }

            return [202, $record];
        };

        $outcome = $this->save('sonarr', ['qualityProfileId' => '1']);

        self::assertEquals([new MediaManagerTitleFieldOption('3', 'hd')], $outcome->removedTags);
        self::assertSame(['1'], $this->state($outcome)->tagIds);
    }

    public function testARuleFailureBecomesAFieldErrorAndStoresNothing(): void
    {
        $this->item = $this->radarrMovie();
        $this->rules = static fn(array $record): array => [400, json_encode([[
            'propertyName' => 'QualityProfileId',
            'errorMessage' => 'Quality Profile does not exist',
            'attemptedValue' => 99999,
            'severity' => 'error',
            'errorCode' => 'QualityProfileExistsValidator',
        ]], JSON_THROW_ON_ERROR)];

        $saved = $this->editor('radarr')->save($this->ref('radarr'), new MediaManagerTitlePatch(['qualityProfileId' => '99999']));

        $outcome = self::assertSucceeded($saved);
        self::assertInstanceOf(MediaManagerTitleEditOutcome::class, $outcome);
        self::assertFalse($outcome->isAccepted());
        self::assertSame(['qualityProfileId' => ['Quality Profile does not exist']], $outcome->fieldErrors);
        self::assertSame(2, $this->item['qualityProfileId']);
    }

    public function testAValueThatDoesNotConvertBecomesAFieldError(): void
    {
        $this->item = $this->sonarrFourSeries();
        $this->rules = static fn(array $record): array => [400, json_encode([
            'type' => 'https://tools.ietf.org/html/rfc7231#section-6.5.1',
            'title' => 'One or more validation errors occurred.',
            'status' => 400,
            'errors' => ['$.seriesType' => ['The JSON value could not be converted to NzbDrone.Core.Tv.SeriesTypes.']],
        ], JSON_THROW_ON_ERROR)];

        $outcome = $this->save('sonarr', ['seriesType' => 'weekly']);

        self::assertFalse($outcome->isAccepted());
        self::assertSame(['seriesType' => [ServarrValidationError::UNCONVERTIBLE_MESSAGE]], $outcome->fieldErrors);
        self::assertSame([], $this->commandReads());
    }

    public function testASeriesTypeChangeWaitsForTheRefreshAndReportsTheReadAfterIt(): void
    {
        $this->item = $this->sonarrFourSeries(['seriesType' => 'standard']);
        $this->rules = function (array $record): array {
            $this->commands = [['id' => 9, 'name' => 'RefreshSeries', 'status' => 'queued', 'body' => ['seriesIds' => [self::ITEM_ID]]]];

            return [202, $record];
        };
        // The refresh saves the copy it loaded before the Save, which reverts the type.
        $this->onCommandFinished = function (): void {
            $this->item['seriesType'] = 'standard';
        };

        $outcome = $this->save('sonarr', ['seriesType' => 'daily']);

        self::assertNotSame([], $this->sleeps);
        self::assertTrue($outcome->refreshSettled);
        self::assertSame([], $outcome->kept);
        self::assertSame('seriesType', $outcome->refused[0]->key);
        self::assertSame('Standard', $outcome->refused[0]->keptLabel);
        self::assertSame('standard', $this->state($outcome)->seriesType, 'The library stores the type Sonarr kept.');
        self::assertContains('/api/v3/command/9', array_column($this->requests, 1));
    }

    public function testARefreshStillRunningAtTheDeadlineLeavesTheStateUnsettled(): void
    {
        $this->item = $this->sonarrFiveSeries(['language' => ['id' => 1, 'name' => 'English']]);
        $this->rules = function (array $record): array {
            $this->commands = [['id' => 9, 'name' => 'RefreshSeries', 'status' => 'started', 'body' => ['seriesIds' => [self::ITEM_ID]], 'stuck' => true]];

            return [202, $record];
        };

        $outcome = $this->save('sonarr', ['language' => '8']);

        self::assertFalse($outcome->refreshSettled);
        self::assertSame(['language'], $outcome->kept);
        self::assertSame(['id' => 8, 'name' => 'Japanese'], $this->lastPut()[2]['language']);
        self::assertSame('Japanese', $this->state($outcome)->metadataLanguage);
    }

    public function testARefreshOfAnotherSeriesIsNotWaitedFor(): void
    {
        $this->item = $this->sonarrFourSeries(['seriesType' => 'standard']);
        $this->rules = function (array $record): array {
            $this->commands = [['id' => 9, 'name' => 'RefreshSeries', 'status' => 'started', 'body' => ['seriesIds' => [77]], 'stuck' => true]];

            return [202, $record];
        };

        $outcome = $this->save('sonarr', ['seriesType' => 'daily']);

        self::assertSame([], $this->sleeps);
        self::assertTrue($outcome->refreshSettled);
        self::assertSame(['seriesType'], $outcome->kept);
    }

    public function testAFieldThatQueuesNoRefreshReadsNoCommands(): void
    {
        $this->item = $this->sonarrFourSeries();

        $this->save('sonarr', ['monitorNewItems' => 'none']);

        self::assertSame([], $this->commandReads());
    }

    public function testASaveRefusesAFieldTheFormDoesNotOfferAsEditable(): void
    {
        $this->item = $this->sonarrFiveSeries(['statistics' => ['episodeFileCount' => 0]]);

        foreach ([['path' => '/tv/Other'], ['minimumAvailability' => 'announced'], ['monitored' => 'yes']] as $values) {
            $saved = $this->editor('sonarr')->save($this->ref('sonarr'), new MediaManagerTitlePatch($values));
            self::assertTrue($saved->isInvalidArgumentFailure(), (string) array_key_first($values));
        }
        self::assertSame([], $this->requests);
    }

    public function testEpisodeOrderUsesV5AndPreservesTheFreshRecord(): void
    {
        $this->item = $this->sonarrFiveSeries(['statistics' => ['episodeFileCount' => 0]]);
        $this->form('sonarr');
        $this->item['monitored'] = false;
        $this->item['tags'] = [1, 4];
        $fresh = $this->item;

        $outcome = $this->save('sonarr', ['seasonType' => 'dvd']);

        self::assertSame('/api/v5/series/5?moveFiles=false', $this->lastPut()[1]);
        self::assertSame(array_replace($fresh, ['seasonType' => 'dvd']), $this->lastPut()[2]);
        self::assertSame(['seasonType'], $outcome->kept);
        self::assertSame('dvd', $this->state($outcome)->episodeOrder);
        self::assertSame('DVD Order', $this->state($outcome)->episodeOrderName);
        self::assertSame('Japanese', $this->state($outcome)->metadataLanguage);
        self::assertSame([], $outcome->addedTags);
        self::assertContains('/api/v3/command', $this->commandReads());
        self::assertTrue($outcome->refreshSettled);
    }

    public function testEpisodeOrderAndOtherFieldsShareOneV5Write(): void
    {
        $this->item = $this->sonarrFiveSeries(['statistics' => ['episodeFileCount' => 0]]);

        $outcome = $this->save('sonarr', ['seasonType' => 'dvd', 'monitored' => false, 'language' => '1']);

        self::assertSame(['seasonType', 'monitored', 'language'], $outcome->kept);
        self::assertCount(1, array_filter($this->requests, static fn(array $request): bool => $request[0] === 'PUT'));
        self::assertSame('/api/v5/series/5?moveFiles=false', $this->lastPut()[1]);
        self::assertFalse($this->lastPut()[2]['monitored']);
        self::assertSame(['id' => 1, 'name' => 'English'], $this->lastPut()[2]['language']);
    }

    public function testEpisodeOrderWaitsForTheRefreshAndReportsTheReadAfterIt(): void
    {
        $this->item = $this->sonarrFiveSeries(['statistics' => ['episodeFileCount' => 0]]);
        $this->rules = function (array $record): array {
            $this->commands = [['id' => 9, 'name' => 'RefreshSeries', 'status' => 'queued', 'body' => ['seriesIds' => [self::ITEM_ID]]]];

            return [202, $record];
        };
        $this->onCommandFinished = function (): void {
            $this->item['seasonType'] = 'official';
        };

        $outcome = $this->save('sonarr', ['seasonType' => 'dvd']);

        self::assertNotSame([], $this->sleeps);
        self::assertSame([], $outcome->kept);
        self::assertSame('seasonType', $outcome->refused[0]->key);
        self::assertSame('Aired Order', $outcome->refused[0]->keptLabel);
        self::assertSame('official', $this->state($outcome)->episodeOrder);
        self::assertTrue($outcome->refreshSettled);
    }

    public function testAnUnchangedEpisodeOrderQueuesNoRefresh(): void
    {
        $this->item = $this->sonarrFiveSeries(['statistics' => ['episodeFileCount' => 0]]);

        $outcome = $this->save('sonarr', ['seasonType' => 'official']);

        self::assertSame(['seasonType'], $outcome->kept);
        self::assertSame([], $this->commandReads());
        self::assertSame('/api/v3/series/5?moveFiles=false', $this->lastPut()[1]);
    }

    public function testAnEpisodeOrderTheSeriesDoesNotListIsRefusedBeforeAnyWrite(): void
    {
        $this->item = $this->sonarrFiveSeries(['statistics' => ['episodeFileCount' => 0]]);

        $outcome = $this->save('sonarr', ['seasonType' => 'absolute']);

        self::assertFalse($outcome->isAccepted());
        self::assertSame(['seasonType' => ['Choose one of the episode order options.']], $outcome->fieldErrors);
        self::assertNotContains('PUT', array_column($this->requests, 0));
    }

    public function testASeriesListingNoOrdersRefusesAnOrderChangeBeforeAnyWrite(): void
    {
        $this->item = $this->sonarrFiveSeries(['seasonTypes' => [], 'statistics' => ['episodeFileCount' => 0]]);

        $outcome = $this->save('sonarr', ['seasonType' => 'dvd']);

        self::assertSame(['seasonType' => ['Choose one of the episode order options.']], $outcome->fieldErrors);
        self::assertNotContains('PUT', array_column($this->requests, 0));
    }

    public function testEpisodeOrderRefusalAfterFilesArriveIsAFieldError(): void
    {
        $this->item = $this->sonarrFiveSeries(['statistics' => ['episodeFileCount' => 0]]);
        self::assertTrue($this->field($this->form('sonarr'), 'seasonType')->isEditable());
        $this->item['statistics'] = ['episodeFileCount' => 1];
        $this->rules = static fn(array $record): array => [400, json_encode([[
            'propertyName' => 'SeasonType',
            'errorMessage' => 'Unable to change Season Type for a series with episode files',
            'attemptedValue' => 'dvd',
            'errorCode' => 'SeriesSeasonTypeValidator',
        ]], JSON_THROW_ON_ERROR)];

        $outcome = $this->save('sonarr', ['seasonType' => 'dvd']);

        self::assertFalse($outcome->isAccepted());
        self::assertSame(['seasonType' => ['Unable to change Season Type for a series with episode files']], $outcome->fieldErrors);
        self::assertSame('official', $this->item['seasonType']);
        self::assertSame([], $this->commandReads());
    }

    public function testEpisodeOrderOnSonarrFourIsRefusedBeforeAnyWrite(): void
    {
        $this->item = $this->sonarrFourSeries();

        $saved = $this->editor('sonarr')->save($this->ref('sonarr'), new MediaManagerTitlePatch(['seasonType' => 'dvd']));

        self::assertTrue($saved->isInvalidArgumentFailure());
        self::assertNotContains('PUT', array_column($this->requests, 0));
    }

    public function testASonarrFiveSaveWithoutEpisodeOrderKeepsV3(): void
    {
        $this->item = $this->sonarrFiveSeries();

        $this->save('sonarr', ['monitored' => false]);

        self::assertSame('/api/v3/series/5?moveFiles=false', $this->lastPut()[1]);
        self::assertSame('official', $this->lastPut()[2]['seasonType']);
    }

    public function testASaveOfALanguageOnSonarrFourIsRefusedBeforeAnyWrite(): void
    {
        $this->item = $this->sonarrFourSeries();

        $saved = $this->editor('sonarr')->save($this->ref('sonarr'), new MediaManagerTitlePatch(['language' => '8']));

        self::assertTrue($saved->isInvalidArgumentFailure());
        self::assertNotContains('PUT', array_column($this->requests, 0));
    }

    public function testAnUnknownLanguageIsAFieldErrorWithoutAWrite(): void
    {
        $this->item = $this->sonarrFiveSeries();

        $outcome = $this->save('sonarr', ['language' => '404']);

        self::assertSame(['language' => ['Choose one of the metadata language options.']], $outcome->fieldErrors);
        self::assertNotContains('PUT', array_column($this->requests, 0));
    }

    public function testALanguageTheDialogHidesIsRefusedAsAChangeBeforeAnyWrite(): void
    {
        $this->item = $this->sonarrFiveSeries(['language' => ['id' => 1, 'name' => 'English']]);

        $outcome = $this->save('sonarr', ['language' => '0']);

        self::assertSame(['language' => ['Choose one of the metadata language options.']], $outcome->fieldErrors);
        self::assertNotContains('PUT', array_column($this->requests, 0));
    }

    public function testAHiddenLanguageTheSeriesHoldsPassesUnchanged(): void
    {
        $this->item = $this->sonarrFiveSeries(['language' => ['id' => 0, 'name' => 'Unknown']]);

        $outcome = $this->save('sonarr', ['language' => '0', 'monitored' => false]);

        self::assertSame(['language', 'monitored'], $outcome->kept);
        self::assertSame(['id' => 0, 'name' => 'Unknown'], $this->lastPut()[2]['language']);
    }

    public function testAnAcceptedSaveCarriesTheValueTheAppHoldsForEveryWritableField(): void
    {
        $this->item = $this->radarrMovie(['monitored' => true]);
        $this->form('radarr');
        $this->item['monitored'] = false;

        $outcome = $this->save('radarr', ['minimumAvailability' => 'announced']);

        self::assertSame(
            ['monitored' => false, 'qualityProfileId' => '2', 'minimumAvailability' => 'announced'],
            $outcome->values,
        );
    }

    public function testARejectedSaveCarriesNoValues(): void
    {
        $this->item = $this->sonarrFiveSeries();

        self::assertSame([], $this->save('sonarr', ['language' => '404'])->values);
    }

    public function testALidarrOrAMismatchedConnectionIsRefused(): void
    {
        $this->item = $this->radarrMovie();

        self::assertTrue($this->editor('lidarr')->form(new MediaManagerTitleRef(1, 'lidarr', '5', '/media/Music/Album'))->isInvalidArgumentFailure());
        self::assertTrue($this->editor('sonarr')->form(new MediaManagerTitleRef(1, 'radarr', '5', '/media/Videos/Naruto'))->isInvalidArgumentFailure());
        self::assertTrue($this->editor('radarr')->form(new MediaManagerTitleRef(1, 'radarr', 'abc', '/media/Videos/Naruto'))->isInvalidArgumentFailure());
        self::assertSame([], $this->requests);
    }

    /**
     * A copy of a series in a second root folder keeps the series id, and Edit Title from it
     * would change the series Sonarr keeps at the other folder. The form and the Save refuse it
     * after one read, and nothing is written.
     */
    public function testATitleTheAppHoldsAtAnotherFolderIsRefusedBeforeAnyWrite(): void
    {
        $this->item = $this->sonarrFiveSeries();
        $editor = $this->editor('sonarr');
        $copy = $this->ref('sonarr', '/media/Series-DUAL/Show');

        $form = $editor->form($copy);
        $save = $editor->save($copy, new MediaManagerTitlePatch(['monitored' => false]));

        $message = 'Sonarr holds series 5 at "/tv/Show", which is another folder than "/media/Series-DUAL/Show".'
            . NameMark::fromStars(' Open *Edit Title* from the title in that folder.');
        self::assertTrue($form->isInvalidArgumentFailure());
        self::assertSame($message, $form->getMessage());
        self::assertTrue($save->isInvalidArgumentFailure());
        self::assertSame($message, $save->getMessage());
        self::assertSame(['GET', 'GET'], array_column($this->requests, 0));
        self::assertTrue($this->item['monitored']);
    }

    public function testAnEmptyPatchIsRefused(): void
    {
        self::assertTrue($this->editor('radarr')->save($this->ref('radarr'), new MediaManagerTitlePatch([]))->isInvalidArgumentFailure());
    }

    // The fake app.

    private function form(string $type): MediaManagerTitleForm
    {
        $form = self::assertSucceeded($this->editor($type)->form($this->ref($type)));
        self::assertInstanceOf(MediaManagerTitleForm::class, $form);

        return $form;
    }

    /** @param array<string, bool|string> $values */
    private function save(string $type, array $values): MediaManagerTitleEditOutcome
    {
        $outcome = self::assertSucceeded($this->editor($type)->save($this->ref($type), new MediaManagerTitlePatch($values)));
        self::assertInstanceOf(MediaManagerTitleEditOutcome::class, $outcome);

        return $outcome;
    }

    private function state(MediaManagerTitleEditOutcome $outcome): MediaManagerTitleState
    {
        self::assertNotNull($outcome->state);

        return $outcome->state;
    }

    private function field(MediaManagerTitleForm $form, string $key): MediaManagerTitleField
    {
        $field = $form->field($key);
        self::assertNotNull($field, $key);

        return $field;
    }

    /** @return array<string, string> */
    private static function options(MediaManagerTitleField $field): array
    {
        $options = [];
        foreach ($field->options as $option) {
            self::assertInstanceOf(MediaManagerTitleFieldOption::class, $option);
            $options[$option->value] = $option->label;
        }

        return $options;
    }

    /** @return array{string, string, array<string, mixed>} */
    private function lastPut(): array
    {
        foreach (array_reverse($this->requests) as $request) {
            if ($request[0] === 'PUT' && is_array($request[2])) {
                /** @var array<string, mixed> $body */
                $body = $request[2];

                return [$request[0], $request[1], $body];
            }
        }
        self::fail('No PUT was sent.');
    }

    /** @return list<string> */
    private function commandReads(): array
    {
        return array_values(array_filter(
            array_column($this->requests, 1),
            static fn(string $path): bool => str_starts_with($path, '/api/v3/command'),
        ));
    }

    private function ref(string $type, ?string $titlePath = null): MediaManagerTitleRef
    {
        $titlePath ??= $type === 'radarr' ? '/media/Videos/Naruto' : '/media/Series/Show';

        return new MediaManagerTitleRef(1, $type, (string) self::ITEM_ID, $titlePath);
    }

    private function editor(string $type): ServarrTitleEdits
    {
        $logger = new SpyLogger();
        $http = $this->http();
        $tracker = new ServarrFetchFailureTracker();

        return new ServarrTitleEdits(
            $this->connections($type),
            $this->registry($type),
            new ServarrConnectionContextFactory($this->registry($type)),
            new ServarrItemClient($logger, $http, $tracker),
            new ServarrQualityProfileClient($logger, $http, $tracker),
            new ServarrLanguageClient($logger, $http, $tracker),
            new ServarrTagClient($logger, $http, $tracker),
            new ServarrCommandClient($logger, $http, $tracker),
            new ServarrCommandWaiter(
                $logger,
                new ResultHandler($logger),
                new ServarrCommandClient($logger, $http, $tracker),
                fn(): float => $this->clock,
                function (int $seconds): void {
                    $this->sleeps[] = $seconds;
                    $this->clock += $seconds;
                },
            ),
            new ResultHandler($logger),
            new ServarrTitleHolder(
                new ServarrItemClient($logger, $http, $tracker),
                self::createStub(ServarrContextProcessor::class),
                self::createStub(MediaManagerSatelliteRepository::class),
                new ResultHandler($logger),
                new NoOwedPathSender(),
            ),
        );
    }

    private function http(): HttpClient
    {
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(fn(string $url): array => $this->answerGet(self::path($url)));
        $http->method('put')->willReturnCallback(function (string $url, array $headers, array $body): array {
            $this->requests[] = ['PUT', self::path($url), $body];
            if ($this->unreachable) {
                return self::response('', 0, 'Connection refused');
            }
            [$status, $answer] = $this->rules === null ? [202, $body] : ($this->rules)($body);
            if ($status !== 202) {
                return self::response(is_string($answer) ? $answer : '', $status);
            }
            if (!is_array($answer)) {
                return self::response('', 500);
            }
            /** @var array<string, mixed> $answer */
            $this->item = $answer;

            return self::response(json_encode($answer, JSON_THROW_ON_ERROR), 202);
        });

        return $http;
    }

    /** @return array{ok: bool, status: int, body: string, error: ?string, errno: int, content_type: string} */
    private function answerGet(string $path): array
    {
        $this->requests[] = ['GET', $path, null];
        if ($this->unreachable) {
            return self::response('', 0, 'Connection refused');
        }

        return match (true) {
            $path === '/api/v3/series/' . self::ITEM_ID, $path === '/api/v3/movie/' . self::ITEM_ID => self::json($this->item),
            $path === '/api/v3/qualityprofile' => self::json([['id' => 1, 'name' => 'Any'], ['id' => 2, 'name' => 'HD-1080p']]),
            $path === '/api/v3/language' => self::json([
                ['id' => -2, 'name' => 'Original'], ['id' => 0, 'name' => 'Unknown'],
                ['id' => 1, 'name' => 'English'], ['id' => 8, 'name' => 'Japanese'],
            ]),
            $path === '/api/v3/tag' => self::json([['id' => 1, 'label' => 'anime'], ['id' => 3, 'label' => 'HD'], ['id' => 4, 'label' => 'kids']]),
            $path === '/api/v3/command' => self::json($this->commands),
            str_starts_with($path, '/api/v3/command/') => self::json($this->advanceCommand((int) substr($path, strlen('/api/v3/command/')))),
            default => self::response('{"message":"NotFound"}', 404),
        };
    }

    /**
     * A command moves one step toward completed on each read, unless it is stuck.
     *
     * @return array<string, mixed>
     */
    private function advanceCommand(int $id): array
    {
        foreach ($this->commands as $index => $command) {
            if ($command['id'] !== $id) {
                continue;
            }
            if (!($command['stuck'] ?? false)) {
                $command['status'] = $command['status'] === 'queued' ? 'started' : 'completed';
                $this->commands[$index] = $command;
                if ($command['status'] === 'completed' && $this->onCommandFinished !== null) {
                    ($this->onCommandFinished)();
                }
            }

            return $command;
        }

        return [];
    }

    private static function path(string $url): string
    {
        $parts = parse_url($url);

        return ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /** @return array{ok: bool, status: int, body: string, error: ?string, errno: int, content_type: string} */
    private static function json(mixed $value): array
    {
        return self::response(json_encode($value, JSON_THROW_ON_ERROR));
    }

    /** @return array{ok: bool, status: int, body: string, error: ?string, errno: int, content_type: string} */
    private static function response(string $body, int $status = 200, ?string $error = null): array
    {
        return [
            'ok' => $error === null && $status >= 200 && $status < 300,
            'status' => $status,
            'body' => $body,
            'error' => $error,
            'errno' => $error === null ? 0 : 7,
            'content_type' => 'application/json',
        ];
    }

    private function connections(string $type): ConnectionRepository
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT, type TEXT, name TEXT, deleted_at TEXT)');
        $db->exec(sprintf("INSERT INTO connections VALUES (1, 'main', '%s', 'Main', NULL)", $type));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);

        return new ConnectionRepository(
            $main,
            new SqliteRunnerFactory(),
            $logger,
            self::createStub(ConnectionTypeChangePurge::class),
            new \App\Connections\Registry\ConnectionDataClearRepository($main, $logger, new SqliteRunnerFactory()),
        );
    }

    private function registry(string $type): ConnectionRegistry
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturn(new Connection(
            'main',
            ucfirst($type) . ' Main',
            $type,
            true,
            $type,
            8989,
            false,
            '',
            'test-key',
            '',
            [['remote' => '/tv', 'local' => '/media/Series']],
        ));
        $registry->method('buildConnectionBaseUrl')->willReturn('http://' . $type);

        return $registry;
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function sonarrFourSeries(array $overrides = []): array
    {
        return array_replace([
            'id' => self::ITEM_ID,
            'title' => 'Show',
            'path' => '/tv/Show',
            'monitored' => true,
            'monitorNewItems' => 'all',
            'seasonFolder' => true,
            'qualityProfileId' => 2,
            'seriesType' => 'anime',
            'languageProfileId' => 1,
            'tags' => [1, 3],
            'statistics' => ['episodeFileCount' => 18],
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function sonarrFiveSeries(array $overrides = []): array
    {
        $series = $this->sonarrFourSeries();
        unset($series['languageProfileId']);

        return array_replace($series, [
            'language' => ['id' => 8, 'name' => 'Japanese'],
            'seasonType' => 'official',
            'seasonTypes' => [['type' => 'official', 'name' => 'Aired Order'], ['type' => 'dvd', 'name' => 'DVD Order']],
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function radarrMovie(array $overrides = []): array
    {
        return array_replace([
            'id' => self::ITEM_ID,
            'title' => 'Naruto',
            'path' => '/media/Videos/Naruto',
            'monitored' => true,
            'qualityProfileId' => 2,
            'minimumAvailability' => 'released',
            'tags' => [1, 3],
            'statistics' => ['movieFileCount' => 1],
        ], $overrides);
    }
}
