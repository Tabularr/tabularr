<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Config\AppSettingsRepository;
use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MetadataSourcePrecedence;
use PHPUnit\Framework\TestCase;

/**
 * The single authority for `metadata.source_precedence`, and the fences that keep the
 * source vocabulary from drifting again.
 *
 * The bug these were written for: the Settings UI kept its own copy of the source list
 * (`servarr` and `plex`) and never learned about Lidarr, Jellyfin or Emby. It therefore
 * displayed "Servarr. Plex" for a five-source ordering, and a click on "Prefer Jellyfin
 * metadata" hit no branch and did nothing at all. No error, no request, no change.
 */
final class MetadataSourcePrecedenceTest extends TestCase
{
    /**
     * Every value the declared default names is a source, so the stored seed of a fresh
     * database ranks nothing the control cannot offer.
     */
    public function testTheDeclaredDefaultNamesOnlySources(): void
    {
        $decoded = json_decode(SettingsRegistry::defaultFor(MetadataSourcePrecedence::SETTING_KEY), true);
        self::assertIsArray($decoded);

        self::assertSame($decoded, MetadataSource::toValues(MetadataSource::fromValues($decoded)));
    }

    /**
     * A field's order waits on an unlisted source only where that source ranks against a listed
     * one otherwise than in the main order.
     */
    public function testAFieldOrderWaitsOnTheUnlistedSourcesItRanksDifferently(): void
    {
        $main = MetadataSource::fromValues(['servarr', 'plex', 'jellyfin', 'emby', 'mediainfo', 'themoviedb', 'thetvdb']);
        $listed = MetadataSource::fromValues(['servarr', 'plex', 'mediainfo']);
        $providersFirst = MetadataSource::fromValues(['themoviedb', 'thetvdb', 'servarr', 'plex', 'jellyfin', 'emby', 'mediainfo']);
        $plexFirst = MetadataSource::fromValues(['plex', 'servarr', 'jellyfin', 'emby', 'mediainfo', 'themoviedb', 'thetvdb']);

        self::assertSame(MetadataSource::fromValues(['themoviedb', 'thetvdb']), MetadataSourcePrecedence::fieldOrderWaitsOn($providersFirst, $main, $listed));
        self::assertSame([], MetadataSourcePrecedence::fieldOrderWaitsOn($plexFirst, $main, $listed), 'a difference among listed sources waits on nothing');
        self::assertSame([], MetadataSourcePrecedence::fieldOrderWaitsOn($main, $main, $listed));
    }

    /** A field's order is the shipped one while it equals its shipped override, or while a field that ships with none has none. */
    public function testAFieldOrderIsTheShippedOneOnlyWhileItIsUnchanged(): void
    {
        $shipped = MetadataSourcePrecedence::fieldDefaults($problem);
        $collection = $shipped['collection'];

        self::assertTrue(MetadataSourcePrecedence::isShippedFieldOrder('original_language', $shipped['original_language'], []));
        self::assertTrue(MetadataSourcePrecedence::isShippedFieldOrder('collection', $collection, MetadataSource::fromValues(['plex'])));
        self::assertFalse(MetadataSourcePrecedence::isShippedFieldOrder('collection', $collection, []), 'Plex ships unused');
        self::assertFalse(MetadataSourcePrecedence::isShippedFieldOrder('original_language', array_reverse($shipped['original_language']), []));
        self::assertFalse(MetadataSourcePrecedence::isShippedFieldOrder('original_language', null, []), 'following Metadata Priority after a reset');
        self::assertTrue(MetadataSourcePrecedence::isShippedFieldOrder('summary_id', null, []));
        self::assertFalse(MetadataSourcePrecedence::isShippedFieldOrder('summary_id', MetadataSource::cases(), []));
    }

    /** Every field that ships with an order of its own says why, and no other field does. */
    public function testEveryShippedFieldOrderHasAReason(): void
    {
        $shipped = array_keys(MetadataSourcePrecedence::fieldDefaults($problem));
        self::assertNull($problem);

        foreach (MetadataSourcePrecedence::fields() as $field) {
            $reason = MetadataSourcePrecedence::fieldReason($field);
            if (in_array($field, $shipped, true)) {
                self::assertStringEndsWith('.', $reason, $field . ' ships with an order and says why');
            } else {
                self::assertSame('', $reason, $field . ' ships with no order of its own');
            }
        }
    }

    /** The shipped order covers every source, so a source the declared default omits still ranks. */
    public function testTheShippedOrderCoversEverySource(): void
    {
        $values = MetadataSource::toValues(MetadataSource::cases());
        $defaults = MetadataSource::toValues(MetadataSourcePrecedence::defaults($jsonProblem));
        sort($values);
        sort($defaults);

        self::assertSame($values, $defaults);
    }

    /** Today's types keep the effective order they shipped with. */
    public function testTheShippedOrderOfTodaysSources(): void
    {
        self::assertSame(
            ['servarr', 'nfo', 'plex', 'jellyfin', 'emby', 'thetvdb', 'themoviedb', 'mediainfo'],
            MetadataSource::toValues(MetadataSourcePrecedence::defaults($jsonProblem)),
        );
    }

    /** The value the real library copy stores resolves to the order it resolved to before. */
    public function testAStoredTwoSourceListResolvesToTodaysOrder(): void
    {
        self::assertSame(
            ['servarr', 'nfo', 'plex', 'jellyfin', 'emby', 'thetvdb', 'themoviedb', 'mediainfo'],
            $this->precedenceReading(['servarr', 'plex'])->resolveValues(),
        );
    }

    /** A source that ranks nothing is a source the user cannot reach. */
    public function testEveryCaseHasALabelAndDescription(): void
    {
        foreach (MetadataSource::cases() as $source) {
            self::assertNotSame('', $source->label(), $source->value . ' has no label');
            self::assertNotSame('', $source->description(), $source->value . ' has no description');
            self::assertNotSame('', $source->iconClasses(), $source->value . ' has no icon');
        }
    }

    /**
     * Every connection type the app can create must map to a metadata source or be
     * deliberately absent. Tdarr is the deliberate absence. It transcodes, it does not
     * describe. Lidarr is the one that was *accidentally* absent from the JS copy, so a
     * Lidarr-only install showed no metadata rank anywhere.
     */
    public function testConnectionTypesMapToSources(): void
    {
        self::assertSame(MetadataSource::from('servarr'), MetadataSource::forConnectionType('sonarr'));
        self::assertSame(MetadataSource::from('servarr'), MetadataSource::forConnectionType('radarr'));
        self::assertSame(MetadataSource::from('servarr'), MetadataSource::forConnectionType('lidarr'));
        self::assertSame(MetadataSource::from('plex'), MetadataSource::forConnectionType('plex'));
        self::assertSame(MetadataSource::from('jellyfin'), MetadataSource::forConnectionType('jellyfin'));
        self::assertSame(MetadataSource::from('emby'), MetadataSource::forConnectionType('emby'));
        self::assertNull(MetadataSource::forConnectionType('tdarr'));
        self::assertNull(MetadataSource::forConnectionType(''));
    }

    /** A source that is no connection type keeps a name no connection type can take. */
    public function testTheSourcesThatAreNoConnectionTypeAreReservedTypes(): void
    {
        foreach (MetadataSource::cases() as $source) {
            if (ConnectionTypes::find($source->value) === null) {
                self::assertContains($source->value, ConnectionTypes::RESERVED_TYPES, $source->value);
            }
        }
    }

    /** NFO files and mediainfo are read from the files rather than an API, so they need no connection. */
    public function testOnlyNfoFilesAndMediaInfoNeedNoConnection(): void
    {
        foreach (MetadataSource::cases() as $source) {
            self::assertSame(
                !in_array($source->value, [MetadataSource::NFO, MetadataSource::MEDIAINFO], true),
                $source->needsConnection(),
                $source->value,
            );
        }
    }

    /** NFO files rank after the media managers, and after the media servers for an id, in an order saved before they were a source too. */
    public function testNfoFilesFollowTheMediaServersForTheIds(): void
    {
        $orders = array_map(MetadataSource::toValues(...), MetadataSourcePrecedence::fieldDefaults($problem));

        foreach (['tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id'] as $field) {
            self::assertSame(['servarr', 'plex', 'jellyfin', 'emby', 'nfo'], array_slice($orders[$field], 0, 5), $field);
        }
        self::assertSame(['servarr', 'nfo', 'themoviedb'], array_slice($orders['release_date'], 0, 3));

        $saved = $this->precedenceReading(['tmdb_id' => ['servarr', 'plex', 'jellyfin', 'emby', 'mediainfo', 'themoviedb', 'thetvdb'], 'tvmaze_id' => [], 'studio' => ['plex', 'servarr']]);
        $fields = $saved->resolveFieldValues();
        self::assertSame(['servarr', 'plex', 'jellyfin', 'emby', 'nfo', 'mediainfo', 'themoviedb', 'thetvdb'], $fields['tmdb_id']);
        self::assertSame('nfo', $fields['tvmaze_id'][4]);
        self::assertSame(['plex', 'jellyfin', 'emby', 'thetvdb', 'themoviedb', 'mediainfo', 'servarr', 'nfo'], array_values(array_unique([...array_diff($fields['studio'], ['servarr', 'nfo']), 'servarr', 'nfo'])));
        self::assertSame(array_search('servarr', $fields['studio'], true) + 1, array_search('nfo', $fields['studio'], true));
    }

    /** A saved list that names every source resolves as saved. */
    public function testResolveReturnsTheSavedOrder(): void
    {
        $saved = ['jellyfin', 'mediainfo', 'emby', 'plex', 'servarr', 'thetvdb', 'nfo', 'themoviedb'];

        self::assertSame($saved, $this->precedenceReading($saved)->resolveValues());
    }

    /**
     * A list saved before a source existed must still yield a total order. A source with no
     * listed source ahead of it in the shipped order ranks last rather than disappearing from
     * the merge, so a new source needs no migration.
     */
    public function testResolveAppendsSourcesTheSavedListOmits(): void
    {
        $precedence = $this->precedenceReading(['plex']);
        $resolved = $precedence->resolveValues();

        self::assertSame('plex', $resolved[0]);
        self::assertCount(count(MetadataSource::cases()), $resolved);
        self::assertSame(array_unique($resolved), $resolved);
    }

    /** Junk in the stored list is dropped, not ranked. */
    public function testResolveIgnoresUnknownAndDuplicateEntries(): void
    {
        $precedence = $this->precedenceReading(['emby', 'not_a_source', 'emby', 42, null]);
        $resolved = $precedence->resolveValues();

        self::assertSame('emby', $resolved[0]);
        self::assertNotContains('not_a_source', $resolved);
        self::assertCount(count(MetadataSource::cases()), $resolved);
    }

    public function testResolveFallsBackToTheShippedDefaultWhenUnset(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));

        $precedence = new MetadataSourcePrecedence($settings, new ResultHandler($logger));

        self::assertSame(
            MetadataSource::toValues(MetadataSourcePrecedence::defaults($problem)),
            $precedence->resolveValues(),
        );
    }

    /**
     * A partial order must be completed BEFORE it is stored, not on the way out. Storing a
     * one-element list would leave the omitted sources ranked by a fallback the user never
     * chose and cannot see in the UI.
     */
    public function testSaveCompletesAPartialOrderBeforeStoringIt(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $settings = $this->createMock(AppSettingsRepository::class);

        $stored = null;
        $settings->expects(self::once())
            ->method('upsertJson')
            ->willReturnCallback(static function (string $key, array $value) use (&$stored): Result {
                $stored = $value;
                return Result::successWithBool(true);
            });

        $precedence = new MetadataSourcePrecedence($settings, new ResultHandler($logger));
        $saveResult = $precedence->save([MetadataSource::from('emby'), MetadataSource::from('jellyfin')]);

        self::assertTrue($saveResult->isSuccess());
        self::assertIsArray($stored);
        self::assertSame(['emby', 'jellyfin'], array_slice($stored, 0, 2));
        self::assertCount(count(MetadataSource::cases()), $stored);
    }

    /** Collection ships with the media servers left out, and a type that follows one is left out with it. */
    public function testTheSourcesAfterTheMarkAreNotUsedForTheField(): void
    {
        $shipped = $this->precedenceReading([]);
        self::assertSame(['servarr', 'themoviedb', 'nfo', 'mediainfo'], $this->fieldsReading(null)->resolveFieldValues()['collection']);
        self::assertSame(['plex'], MetadataSource::toValues($this->fieldsReading(null)->resolveUnused()['collection']));
        self::assertSame(MetadataSource::toValues(MetadataSource::cases()), $shipped->resolveValues());

        $partial = $this->fieldsReading(['collection' => ['servarr', 'themoviedb', '-', 'plex'], 'title' => ['plex']]);
        self::assertSame(['servarr', 'themoviedb', 'nfo'], $partial->resolveFieldValues()['collection']);
        self::assertSame(['plex', 'mediainfo'], MetadataSource::toValues($partial->resolveUnused()['collection']));
        self::assertSame(['collection'], array_keys($partial->resolveUnused()));
        self::assertCount(count(MetadataSource::cases()), $partial->resolveFieldValues()['title']);
    }

    /** An order stored before NFO files were a source takes them after TMDB, as the shipped one has them. */
    public function testAStoredCollectionOrderTakesNfoFilesAfterTmdb(): void
    {
        $stored = $this->fieldsReading(['collection' => ['servarr', 'themoviedb', 'thetvdb', 'mediainfo', '-', 'plex', 'jellyfin', 'emby']]);

        self::assertSame($this->fieldsReading(null)->resolveFieldValues()['collection'], $stored->resolveFieldValues()['collection']);
        self::assertSame(['plex'], MetadataSource::toValues($stored->resolveUnused()['collection']));
    }

    /** Jellyfin and Emby give no collection, so a stored order that holds them reads as one without them, whichever side of the mark they stand on. */
    public function testASourceThatNeverGivesAFieldLeavesItsStoredOrders(): void
    {
        $used = $this->fieldsReading(['collection' => ['jellyfin', 'plex', 'emby', 'servarr', '-', 'themoviedb']]);
        self::assertSame(['plex', 'servarr'], array_slice($used->resolveFieldValues()['collection'], 0, 2));
        $unused = $this->fieldsReading(['collection' => ['servarr', 'themoviedb', 'nfo', 'mediainfo', '-', 'jellyfin', 'emby', 'plex']]);
        self::assertSame(['servarr', 'themoviedb', 'nfo', 'mediainfo'], $unused->resolveFieldValues()['collection']);
        self::assertSame(['plex'], MetadataSource::toValues($unused->resolveUnused()['collection']));
        $alone = $this->fieldsReading(['collection' => ['servarr', '-', 'jellyfin', 'emby']]);
        self::assertSame([], $alone->resolveUnused()['collection'] ?? [], 'Nothing is left to leave out.');
        foreach (['jellyfin', 'emby'] as $server) {
            self::assertNotContains($server, \App\Library\Merge\MetadataMergeService::sourcesOf('collection'));
            self::assertContains($server, \App\Library\Merge\MetadataMergeService::sourcesOf('studio'));
        }
    }

    /** TheTVDB gives no collection, so no order of it holds TheTVDB, a stored one included, and the rest of a stored one stands. */
    public function testASourceThatNeverGivesAFieldIsInNoOrderOfIt(): void
    {
        $stored = $this->fieldsReading(['collection' => ['thetvdb', 'plex', 'servarr', '-', 'themoviedb'], 'studio' => ['thetvdb', 'plex']]);
        self::assertSame(['plex', 'servarr'], array_slice($stored->resolveFieldValues()['collection'], 0, 2));
        self::assertNotContains('thetvdb', [...$stored->resolveFieldValues()['collection'], ...MetadataSource::toValues($stored->resolveUnused()['collection'])]);
        self::assertContains('themoviedb', MetadataSource::toValues($stored->resolveUnused()['collection']));
        self::assertSame('thetvdb', $stored->resolveFieldValues()['studio'][0] ?? '');
        self::assertNotContains('thetvdb', \App\Library\Merge\MetadataMergeService::sourcesOf('collection'));

        $saved = ['collection' => []];
        $precedence = $this->fieldsReading(['collection' => ['plex', 'servarr']], static function (array $value) use (&$saved): void {
            $saved = $value;
        });
        self::assertTrue($precedence->saveField('collection', MetadataSource::cases(), [])->isSuccess());
        self::assertArrayNotHasKey('collection', $saved, 'The main order without TheTVDB is the main order.');
    }

    /** A saved field keeps the side of every source the page does not list, and the other fields as they are. */
    public function testASavedFieldKeepsTheSideOfASourceThePageDoesNotList(): void
    {
        $saved = [];
        $precedence = $this->fieldsReading(null, static function (array $value) use (&$saved): void {
            $saved = $value;
        });

        self::assertTrue($precedence->saveField('collection', MetadataSource::fromValues(['plex', 'servarr']), [])->isSuccess());
        self::assertSame(['plex', 'servarr', 'themoviedb', 'nfo', 'mediainfo'], $saved['collection'], 'Jellyfin and Emby give none, and are in no order of it.');
        self::assertSame(['release_date', 'original_language', 'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id', 'collection'], array_keys($saved));

        self::assertTrue($precedence->saveField('title', MetadataSource::cases(), [])->isSuccess());
        self::assertArrayNotHasKey('title', $saved, 'An order equal to the main one is not kept.');

        self::assertTrue($precedence->saveField('title', MetadataSource::fromValues(['servarr']), MetadataSource::fromValues(['plex']))->isSuccess());
        self::assertSame(['servarr', 'nfo', 'jellyfin', 'emby', 'thetvdb', 'themoviedb', 'mediainfo', '-', 'plex'], $saved['title']);

        self::assertTrue($precedence->resetField('collection')->isSuccess());
        self::assertArrayNotHasKey('collection', $saved);
    }

    /**
     * @param array<string, list<string>>|null $fields The stored field orders, or null for none.
     * @param (\Closure(array<mixed>): void)|null $onSave
     */
    private function fieldsReading(?array $fields, ?\Closure $onSave = null): MetadataSourcePrecedence
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(static fn(string $key): Result => Result::successWithArray(
            $key === MetadataSourcePrecedence::FIELD_SETTING_KEY && $fields !== null ? ['value' => $fields] : [],
        ));
        $settings->method('upsertJson')->willReturnCallback(static function (string $key, array $value) use ($onSave): Result {
            $onSave?->__invoke($value);

            return Result::successWithBool(true);
        });

        return new MetadataSourcePrecedence($settings, new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    /** @param array<mixed> $saved */
    private function precedenceReading(array $saved): MetadataSourcePrecedence
    {
        $logger = self::createStub(LoggerInterface::class);
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray(['value' => $saved]));

        return new MetadataSourcePrecedence($settings, new ResultHandler($logger));
    }
}
