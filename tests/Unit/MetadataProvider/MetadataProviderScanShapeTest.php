<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Config\AppSettingsRepository;
use App\Config\Model\MetadataSource;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\MetadataProvider\Models\MetadataProviderPassKind;
use PHPUnit\Framework\TestCase;

/**
 * Where a metadata provider sits in a scan's gates, presets and plan, the field orders that
 * rank it, and the language names its codes read as.
 */
final class MetadataProviderScanShapeTest extends TestCase
{
    public function testEachScanRunsThePassItsPresetNames(): void
    {
        self::assertSame(MetadataProviderPassKind::Changed, ScanGates::scan()->metadataProviderPass('themoviedb'));
        self::assertSame(MetadataProviderPassKind::Missing, ScanGates::scanAndUpdate()->metadataProviderPass('themoviedb'));
        self::assertSame(MetadataProviderPassKind::Every, ScanGates::deepScanAndUpdate()->metadataProviderPass('themoviedb'), 'Deep Scan & Update rechecks every title, which the daily refresh cannot prove current.');
        self::assertSame(MetadataProviderPassKind::Refresh, ScanGates::refreshMetadataProviders()->metadataProviderPass('themoviedb'));
        self::assertNull(ScanGates::forcePopulateServarr()->metadataProviderPass('themoviedb'));
    }

    public function testTheProviderPresetsRoundTripThroughTheirNames(): void
    {
        foreach (['force-populate-themoviedb', 'refresh-metadata-providers'] as $name) {
            self::assertSame($name, ScanGates::fromString($name)->presetName());
        }
        self::assertSame(MetadataProviderPassKind::Every, ScanGates::fromString('force-populate-themoviedb')->metadataProviderPass('themoviedb'));
        self::assertTrue(ScanGates::refreshMetadataProviders()->hasAnyGateEnabled());
    }

    public function testAWiderPassCoversANarrowerOne(): void
    {
        self::assertTrue(ScanGates::deepScanAndUpdate()->covers(ScanGates::scanAndUpdate()));
        self::assertTrue(ScanGates::scanAndUpdate()->covers(ScanGates::scan()));
        self::assertFalse(
            ScanGates::forcePopulateMetadataProvider('themoviedb')->covers(ScanGates::refreshMetadataProviders()),
            'A refresh also reads the TheTVDB feed, which an Get Latest from TMDB never reads.',
        );
        self::assertTrue(ScanGates::forcePopulateMetadataProvider('themoviedb')->covers(new ScanGates(metadataProviderPasses: ['themoviedb' => MetadataProviderPassKind::Refresh])));
        self::assertFalse(ScanGates::refreshMetadataProviders()->covers(ScanGates::forcePopulateMetadataProvider('themoviedb')));
        self::assertFalse(ScanGates::scanAndUpdate()->covers(ScanGates::deepScanAndUpdate()));
    }

    public function testThePlanHoldsTheProviderPhaseOnlyWithAUsableConnectionAndAPass(): void
    {
        $phase = ScanPhase::forType('themoviedb');
        self::assertNotNull($phase);

        self::assertTrue(ScanPlan::fromGates(ScanGates::scan(), ['themoviedb'])->includes($phase));
        self::assertFalse(ScanPlan::fromGates(ScanGates::scan(), [])->includes($phase));
        self::assertFalse(ScanPlan::fromGates(ScanGates::forcePopulateServarr(), ['themoviedb'])->includes($phase));
        $plan = ScanPlan::fromGates(ScanGates::scan(), ['sonarr', 'plex', 'themoviedb']);
        self::assertSame([$phase, ScanPhase::merge()], array_slice($plan->phases, -2), 'The provider runs after every other phase but the merge, which reads what it wrote.');
    }

    public function testTheShippedFieldOrdersLeadWithTheProvidersForLanguageAndEndWithThemForIds(): void
    {
        $fields = MetadataSourcePrecedence::fieldDefaults($problem);

        self::assertNull($problem);
        self::assertSame(['themoviedb', 'thetvdb'], array_slice(MetadataSource::toValues($fields['original_language']), 0, 2), 'TMDB leads, because TheTVDB answers English for more Filipino series.');
        foreach (['tvdb_id', 'tmdb_id', 'imdb_id'] as $field) {
            $order = MetadataSource::toValues($fields[$field]);
            self::assertSame(['themoviedb', 'thetvdb'], array_slice($order, -2), $field);
        }
        self::assertSame(['servarr', 'nfo', 'themoviedb', 'plex'], array_slice(MetadataSource::toValues($fields['release_date']), 0, 4), 'A movie Radarr gives no premiere takes TMDB\'s date before a media server\'s.');
    }

    public function testSavingAFieldOrderDropsOneEqualToTheMainOrderAndAnUnknownField(): void
    {
        $saved = [];
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $settings->method('upsertJson')->willReturnCallback(static function (string $key, array $value) use (&$saved): Result {
            $saved[$key] = $value;

            return Result::successWithBool(true);
        });
        $precedence = new MetadataSourcePrecedence($settings, new ResultHandler(self::createStub(LoggerInterface::class)));

        self::assertTrue($precedence->saveField('not_a_field', [MetadataSource::from('plex')], [])->isFailure());
        self::assertTrue($precedence->saveField('studio', $precedence->resolve(), [])->isSuccess());
        self::assertTrue($precedence->saveField('original_language', [MetadataSource::from('themoviedb')], [])->isSuccess());

        $fields = $saved[MetadataSourcePrecedence::FIELD_SETTING_KEY] ?? null;
        self::assertIsArray($fields);
        self::assertArrayNotHasKey('studio', $fields);
        self::assertSame(['themoviedb'], array_slice(Cast::toList($fields['original_language'] ?? null), 0, 1));
    }

    public function testTmdbsOwnLanguageCodesReadAsTheirLanguages(): void
    {
        $languages = new LanguageUtils();

        self::assertSame('Tagalog', $languages->nameFromProviderCode('tl'));
        self::assertSame('Cantonese', $languages->nameFromProviderCode('cn'));
        self::assertSame('Serbo-Croatian', $languages->nameFromProviderCode('sh'));
        self::assertNull($languages->nameFromProviderCode('xx'));
        self::assertSame('Japanese', $languages->nameFromProviderCode('ja'));
        self::assertNull($languages->nameFromProviderCode(''));
    }

    public function testTheTvdbsThreeLetterCodesNameTheSameLanguagesAsTmdbs(): void
    {
        $languages = new LanguageUtils();

        self::assertSame('Tagalog', $languages->nameFromProviderCode('tgl'));
        self::assertSame('Korean', $languages->nameFromProviderCode('kor'));
        self::assertSame('Chinese', $languages->nameFromProviderCode('zhtw'));
        self::assertSame('Cantonese', $languages->nameFromProviderCode('yue'));
        self::assertSame($languages->nameFromProviderCode('cn'), $languages->nameFromProviderCode('yue'));
    }
}
